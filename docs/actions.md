# Модуль Actions (слой действий)

## Назначение

Действия (Actions) — слой бизнес-логики, вынесенный из контроллеров и listener'ов. Каждый Action отвечает за одну операцию.

## Actions

### ReceiveOfferWebhookAction

**Файл:** `app/Actions/ReceiveOfferWebhookAction.php`

Обработка входящего вебхука с массивом офферов.

Зависимость: `OfferParser`.

Поток:
1. Логирует количество офферов.
2. Для каждого: парсит → проверяет дубли → находит предыдущий → создаёт Offer → диспатчит `OfferCreatedEvent`.
3. Ошибки парсинга логируются. Ошибочные и повторные снимки сохраняются с причиной пропуска без задач.

Подробнее в [описании приёма вебхука](webhook-and-offer.md).

### CreatePublicationAction

**Файл:** `app/Actions/CreatePublicationAction.php`

Сохраняет задачи плана для отдельной публикации канала. `execute()` принимает проверенный `PublicationPlan` и записывает каждую задачу сразу с её родителем. Независимые задачи получают `pending`, зависимые — `waiting`. Для планов ВКонтакте зависимости по типам определяет `PublicationTaskDependenceInspector`.

### RetryOfferFailedTasksAction

Повторяет неудавшиеся задачи объекта через `RetryPublicationTask`. Та же проверка действует для повтора из консоли. Повтор с указанием канала ограничен этой площадкой. Для публикации со статусом `planning_failed` повторно запускает подготовку плана. Уже успешные задачи сохраняют статус.

Подробнее в [описании публикаций и задач](publications-and-tasks.md).

### SyncVkUserAction

**Файл:** `app/Actions/Vk/SyncVkUserAction.php`

Синхронизирует профиль VK-пользователя через VK API.

Зависимости: `VkApiService`.

Поток:
1. Проверяет существование VkUser и наличие токена.
2. Вызывает `users.get` с расширенными полями (first_name, last_name, screen_name, bdate, relation, city, и т.д.).
3. Заполняет модель VkUser из ответа через `fillVkUserFromResponse()`.
4. Сохраняет модель.
5. Логирует результат (канал `vk-sync`).

Используется:
- Консольной командой `vk:sync-users` (массовая синхронизация).
- `AgentController::save()` (после обновления агента).

### StoreAgentWelcomeCardAction

**Файл:** `app/Actions/Vk/StoreAgentWelcomeCardAction.php`

Сохраняет визитку агента локально (оригинал + thumb) и фиксирует `media_id` после загрузки во ВК.

Поток: `writeLocalFiles()` → (контроллер грузит фото через `VkApiService::uploadMessagesPhoto`) → `persist()` (переименовывает файлы, обновляет `agent_welcome_cards` и `settings.friend_request_card_id`).

Подробнее: [friend-request-welcome.md](friend-request-welcome.md).
