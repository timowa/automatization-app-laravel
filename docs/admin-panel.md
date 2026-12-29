# Модуль админ-панели

## Назначение

Веб-панель управления агентами и публикациями во ВКонтакте и Одноклассниках. Авторизация по паролю, защита маршрутов middleware.

## Контроллеры

### AuthController

**Файл:** `app/Http/Controllers/AuthController.php`

Авторизация администратора.

- `loginForm(?string $error)` — форма входа (view `login`).
- `login(Request)` — проверка логина/пароля. Логин и хеш пароля из `config('app.admin_login')` и `config('app.admin_password_hash')`. При успехе — `session(['is_admin' => true])`, редирект на `/agents`.
- `logout()` — очистка сессии, редирект на `/login`.

### AgentController

**Файл:** `app/Http/Controllers/AgentController.php`

CRUD агентов и управление токенами.

- `list()` — список агентов (view `agents-list`). В таблице: поздравления ДР, автоприветствие, визитка; ColVis с сохранением в `localStorage`.
- `create()` — форма создания (view `agent-form`).
- `store(StoreAgentRequest)` — создание агента. Нормализует телефон (только цифры). Логирует.
- `edit(int $id)` — форма редактирования (view `agent-form`).
- `save(UpdateAgentRequest, int $id)` — обновление агента. После обновления синхронизирует VK-профиль через `SyncVkUserAction`.
- `delete(Request, int $id)` — удаление с проверкой пароля (config `app.rudenko_password`).
- `changeToken(int $id)` — форма обновления токена (view `agent-token`).
- `updateToken(Request, int $id)` — парсит ссылку авторизации VK (extract access_token, user_id из URL fragment), создаёт/обновляет `VkUser`.
- `friends(Request, int $id, ListAgentVkFriendsAction)` — страница друзей агента (view `agent-friends`), фильтры и ColVis.
- `updateSettings(UpdateAgentSettingsRequest, int $id)` — JSON: поздравления ДР + автоприветствие (флаг/текст).
- `uploadWelcomeCard(UploadAgentWelcomeCardRequest, int $id, StoreAgentWelcomeCardAction, VkApiService)` — загрузка визитки локально + во ВК, привязка к `settings.friend_request_card_id`.

Ответы `store`, `save`, `delete`, `updateToken` — через `viewJson()` хелпер (JSON с success/messages/redirect).

Подробнее про автоприветствие: [friend-request-welcome.md](friend-request-welcome.md).

### Аккаунты и разрешения на публикацию

В карточке агента у каждой площадки свой блок с данными профиля и флагом автопубликации. Данные агента и флаги сохраняются одной кнопкой. ID профиля можно скопировать из карточки. `AgentOkController` ведёт подключение ОК через OAuth, а `PostingChannelController` принимает изменения разрешений и повторы по конкретному каналу.

В блоке ВКонтакте кнопка «Проверить доступность групп» открывает список групп из справочника. По кнопке «Проверить» фоновая задача запрашивает через `execute` группы агента с ролями администратора или редактора. Как и при репосте, доступными считаются только группы с правом публикации (`can_post`). Результат хранится в кеше пять минут. Проверка не создаёт репостов и не меняет настройки публикации.

### Объекты и задачи

На `/offers` по умолчанию показаны активные объекты. Для поиска по всем статусам выберите «Все». В сводке каждой площадки видны её название и статус. Если все задачи завершились успешно, отображается «Выполнено». Если есть и успехи, и ошибки, отображается «Выполнено с ошибками». В остальных случаях, включая ожидание и пропуск, отображается «Не выполнено». В раскрытом списке задач видны отдельные действия, площадки и причины ошибок. Для каждой площадки можно повторить неудачные задачи или подготовку публикации.

### Группы

В «Прочее» → «Группы» (`/misc?tab=groups`) администратор добавляет, редактирует и удаляет группы. Укажите площадку, город и положительный числовой ID. Списки ВК и ОК разделены, новые записи идут первыми. В пределах площадки ID уникален. Удаление убирает группу из справочника, существующие записи в соцсети сохраняются.

Для Абакана подходят группы обоих городов выбранной площадки, для Кызыла — только кызыльские. [Группы ОК](ok-posting.md#группы-ок) лучше добавить до авторизации агентов.

### phpMyAdmin и история версий

На сервере `/phpmyadmin/` требует активной сессии администратора и отдельного входа под пользователем MySQL. Порядок настройки описан в [README проекта](../README.md#phpmyadmin-на-сервере).

История версий и меню в шапке показывают номер версии, дату и список изменений из `config/changelog.php`. Бейдж **New** сбрасывается при открытии истории или клике по версии в шапке.

## Middleware

### AdminAuthMiddleware

**Файл:** `app/Http/Middleware/AdminAuthMiddleware.php`

Проверяет `session('is_admin')`. Если нет — редирект на `/login`.

### ApiKeyMiddleware

**Файл:** `app/Http/Middleware/ApiKeyMiddleware.php`

Защита API-эндпоинта `/offer`. Проверяет Bearer-токен в заголовке `Authorization`. Токен сравнивается с `config('app.api_key')` через `hash_equals()` (защита от timing-атак).

## Form Requests

### StoreAgentRequest

**Файл:** `app/Http/Requests/StoreAgentRequest.php`

Валидация создания агента: `name` (min:5), `phone` (regex `/^7\d{10}$/`, unique).

### UpdateAgentRequest

**Файл:** `app/Http/Requests/UpdateAgentRequest.php`

Валидация обновления агента: аналогично StoreAgentRequest, но unique с ignore текущего ID.

### UpdateAgentSettingsRequest

**Файл:** `app/Http/Requests/UpdateAgentSettingsRequest.php`

Настройки агента: флаги/тексты поздравлений ДР, `friend_request_welcome_enabled`, `friend_request_welcome_text`.

### UploadAgentWelcomeCardRequest

**Файл:** `app/Http/Requests/UploadAgentWelcomeCardRequest.php`

Загрузка визитки: изображение (jpeg/png/webp), лимит размера файла.
