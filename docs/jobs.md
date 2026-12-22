# Модуль Jobs

## Назначение

Асинхронное выполнение задач публикации во ВКонтакте и Одноклассниках. Каждый Job отвечает за один тип задачи.

## Общая структура задач ВКонтакте

Все Jobs реализуют `ShouldQueue`, используют трейты `Dispatchable`, `InteractsWithQueue`, `Queueable`, `SerializesModels`. `$tries = 1` — без авто-повторов.

Конструктор принимает `int $taskId` (ID `PublicationTask`), а также внедрённые зависимости: `PublicationTaskDependencyResolver`, `TaskDispatcher`.

Общий паттерн `handle()`:
1. `PublicationTask::findOrFail($taskId)`.
2. `task->update(['status' => PROCESSING])`.
3. Загрузка оффера, агента, VkUser через связи.
4. Проверка наличия токена.
5. `vkApi->setToken($token)`.
6. Выполнение VK API вызова.
7. При успехе:
   - `task->update(['status' => SUCCESS, 'external_id' => ...])`.
   - Лог info (канал `job`) — без деталей ошибки.
   - `taskDependencyResolver->release($taskId)` — освобождение зависимых задач.
   - `taskDispatcher->dispatch($publicationId)` — диспатч новых PENDING задач.
8. При ошибке:
   - `task->update(['status' => FAILED, 'error' => ...])`.
   - Лог warning (канал `job`) — без текста ошибки.
   - Подробности ошибки пишутся в [журнал действия](logging.md#каналы) на соответствующей площадке.

> ВАЖНО: в Job'ах никогда не используется `finally{}` — он перезаписал бы SUCCESS/FAILED статус.

## JobResolver

**Файл:** `app/Helpers/JobResolver.php`

Маппинг `PublicationTaskType` → класс Job:

| PublicationTaskType | Job |
|---|---|
| `VK_POST` | `CreateVkPostJob` |
| `VK_STORY` | `CreateVkStoriesJob` |
| `VK_REPOST` | `CreateVkRepostJob` |
| `VK_COMMENT` | `CreateVkCommentJob` |
| `VK_LOOP_STORY` | `CreateVkLoopStoryJob` |
| `VK_END_LOOP_STORY` | `EndVkLoopStoryJob` |
| `VK_CREATE_PRODUCT` | `CreateVkProductJob` |
| `VK_EDIT_PRODUCT` | `EditVkProductJob` |
| `VK_ARCHIVE_PRODUCT` | `ArchiveVkProductJob` |

## Jobs

### UploadVkImagesJob

Один запуск обрабатывает до трёх фотографий. После успешной загрузки сохраняется `media_id`. При частичном сбое повторяются только недостающие файлы той же партии, максимум два раза. Следующая партия получает свой лимит попыток. Пост ждёт загрузки всех фотографий.

### CreateVkPostJob

**Файл:** `app/Jobs/CreateVkPostJob.php`

Создаёт пост на стене агента во ВКонтакте.

Доп. зависимость: `ScenarioVkPostTemplateResolver` — определяет шаблон поста по типу сценария.

Поток:
1. Загружает оффер через `task->publication->offer`.
2. Получает агента и VkUser.
3. Создаёт `VkPostContext` через `VkPostContextFactory`.
4. Резолвит шаблон через `ScenarioVkPostTemplateResolver::resolve()`.
5. Генерирует текст через `VkPostGenerator::generate()`.
6. Вызывает `vkApi->wallPost(ownerId, message, images)`.
7. Создаёт запись `VkWallPost` (`offer_id`, `post_id`, `owner_id`, `task_id`).
8. Сохраняет `external_id` = ID записи VkWallPost.

### CreateVkRepostJob

**Файл:** `app/Jobs/CreateVkRepostJob.php`

Делает репост созданного поста в группы.

Поток:
1. Через `task->parentTask` находит родительскую задачу (VK_POST).
2. Через `external_id` родительской задачи находит `VkWallPost`.
3. Выбирает группы ВК из `channel_groups` для городов, допустимых по `City::acceptedGroupCities()`.
4. Если для города нет групп, задача получает `skipped`. Если группы настроены, но после проверки прав список пуст и нет ранее подтверждённых репостов, задача получает `failed`. Флаг `vk_creation_claimed` означает начало попытки. Подтверждением служит номер репоста или `true` в `result.vk_reposts`. Доступные группы обрабатываются через `execute()` по 25 за вызов.
5. Сохраняет подтверждения отдельно по каждой группе в `result.vk_reposts`. Явный отказ допускает повтор. При потере подтверждения повтор для этой группы блокируется до сверки. Ошибки идут в канал `vk-reposts`.

### CreateVkStoriesJob

**Файл:** `app/Jobs/CreateVkStoriesJob.php`

Создаёт историю (story) со ссылкой на созданный пост.

Поток:
1. Через `task->parentTask` находит `VkWallPost`.
2. Создаёт `VkStoriesContext` через `VkStoriesContextFactory`.
3. Резолвит шаблон истории по типу сделки (SaleStoriesTemplate / RentStoriesTemplate).
4. Генерирует баннер через `VkStoriesGenerator::generate()` → путь к файлу.
5. Публикует через `VkStoryPoster` (`storiesPost`, до 3 попыток на код 1 и HTTP 405).
6. Проверяет `count >= 1` в ответе.
7. Удаляет временный файл баннера.

### CreateVkLoopStoryJob

**Файл:** `app/Jobs/CreateVkLoopStoryJob.php`

Создаёт loop-историю — историю, которая будет переопубликоваться раз в 3 дня.

Поток аналогичен `CreateVkStoriesJob`, но дополнительно:
- Создаёт/обновляет запись `VkLoopStory` (`offer_id`, `task_id`, `is_active = true`, `last_published_at = now()`).

Публикация истории идёт через `VkStoryPoster`: код 1 (пустой `error_msg`, который SDK иначе превращает в `TypeError`) и HTTP 405 повторяются до 3 раз с паузой. После этого задача `failed` с понятной причиной. Ответ ВКонтакте до разбора SDK нормализует `VkApiResponseGuard` и пишет код в канал `vk-api` без токена. `Captcha needed` пишется отдельной строкой, без токена и без секрета из ссылки подтверждения.

Команда `vk:publish-loop-stories` проверяет актуальность объекта и наличие поста. Подтверждённое удаление поста или недоступная ссылка на фото завершают цикл. Если ВК не ответил при проверке поста, команда отложит попытку. Подробности в [описании команд](console-commands.md).

### EndVkLoopStoryJob

**Файл:** `app/Jobs/EndVkLoopStoryJob.php`

Отключает активные циклы для всех снимков с тем же `code` до текущего снимка включительно. Более поздние циклы остаются активными. Задача не обращается к ВК и не запускает другие задачи.

При поступлении архива отложенные задачи и команда повторной публикации проверяют состояние объекта перед подготовкой истории и перед её сохранением. Если запрос уже ушёл в ВК, остановить его нельзя. При получении ответа новый цикл останется выключенным.

### CreateVkCommentJob

**Файл:** `app/Jobs/CreateVkCommentJob.php`

Создаёт комментарий под созданным постом.

Поток:
1. Через `task->parentTask` находит `VkWallPost`.
2. Вызывает `vkApi->createComment(ownerId, postId, message)` с фиксированным текстом: "Подробности по объекту уточняйте у агента в личных сообщениях 📩".
3. Сохраняет `external_id` = comment_id.

### CreateVkProductJob

**Файл:** `app/Jobs/CreateVkProductJob.php`

Создаёт товар (market item) в группах ВК.

Поток:
1. Выбирает группы ВК из `channel_groups` для городов, допустимых по `City::acceptedGroupCities()`.
2. Создаёт `VkPostContext` для формирования названия, описания, цены.
3. Для каждой группы, где товара ещё нет:
   - `uploadMarketPhoto`. Если главного фото нет, `market.add` не вызывается.
   - Иначе `createProductsBatch` и запись `VkProduct` (`offer_id`, `agent_id`, `group_id`, `product_id`, `task_id`).
   - Flood control откладывает всю задачу (`DefersVkFloodControlledTask`), не помечает её успехом.
   - Ошибка или отсутствие фото хотя бы в одной группе: задача `failed`, уже созданные товары сохраняются, повтор пропускает их. Успех и снятие зависимости — только когда неудачных групп не осталось.

Название: `"{category}, {address}"`. Описание: `"Подробности по телефону: {phone}\nАгент: {name}"`.

### EditVkProductJob

**Файл:** `app/Jobs/EditVkProductJob.php`

Редактирует существующие товары в группах.

Выбирает активные товары по коду объекта до текущего снимка включительно. Передаёт их в `editProductsBatch` партиями до 25 штук. Подтверждение сохраняется по паре из номера группы и номера товара. Повтор пропускает подтверждённые изменения. Если товаров нет, задача получает статус `skipped`.

### ArchiveVkProductJob

**Файл:** `app/Jobs/ArchiveVkProductJob.php`

Архивирует (удаляет) товары в группах.

Выбирает товары так же, как при редактировании. После `archiveProductsBatch` устанавливает `is_archived = true` только для подтверждённых товаров. При частичном отказе или сбое пакета задача получает статус `failed`. Если товаров нет, действие отмечается как `skipped`.

### Задачи Одноклассников

`JobResolver` сопоставляет типы `OK_POST`, `OK_MOMENT`, `OK_REPOST`, `OK_PRODUCT` и `OK_CLOSE_PRODUCT` с классами `CreateOkPostJob`, `CreateOkMomentJob`, `CreateOkRepostJob`, `PublishOkProductJob` и `CloseOkProductJob` соответственно. Все они наследуют `ExecuteChannelTaskJob`. Исполнитель загружает задачу, проверяет доступность канала и вызывает `OkPostingChannel::send()` с операцией, адресатом и результатами зависимостей.

В ОК каждое действие в отдельной группе имеет свой статус и результат. Момент и репосты ждут успешного поста. Задачи создания, обновления и закрытия товара выполняются независимо от поста и репостов. У новых задач `OK_PRODUCT` поле `dependent_task_id` пустое. У ранее созданных задач сохраняются записанные при планировании зависимости. Подробнее в [описании публикаций ОК](ok-posting.md).

### SyncAgentFriendRequestsJob / ProcessFriendRequestWelcomeJob

Не относятся к `PublicationTask`. Синхронизация входящих заявок в друзья и отправка автоприветствия в ЛС.

Подробнее: [friend-request-welcome.md](friend-request-welcome.md).
