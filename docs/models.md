# Модуль моделей Eloquent

## Назначение

Модели Eloquent для работы с таблицами БД. Используются для связей и casts; для выборок предпочтителен класс DB.

## Модели

### Agent

**Файл:** `app/Models/Agent.php`

Таблица: `agents`. Timestamps: только `updated_at` (нет `created_at`).

Fillable: `name`, `phone`.

Связи:
- `vkUser()` — HasOne `VkUser`.
- `okAccount()` — HasOne `OkAccount`.
- `offers()` — HasMany `Offer`.
- `setting()` — HasOne `Setting`.
- `welcomeCards()` / заявки — см. [friend-request-welcome.md](friend-request-welcome.md).

Разрешения на автопубликацию хранятся отдельно в `agent_posting_channels` (пара `agent_id`, `channel` и флаг `enabled`).

### Offer

**Файл:** `app/Models/Offer.php`

Таблица: `offers`. Timestamps: только `created_at` (нет `updated_at`).

Fillable: `offer_id`, `code`, `stage`, `status`, `price`, `area`, `kitchen_area`, `living_area`, `city`, `location`, `agent_id`, `images`, `deal`, `category`, `rooms`, `rooms_offered`, `floor`, `floors_total`, `commission`, `deposit`.

Casts: `images` → array, `location` → array, площади → float, числа → integer, `created_at` → datetime.

Enum-методы: `city()`, `deal()`, `category()`, `status()` — возвращают enum из значения БД.

Связи:
- `agent()` — BelongsTo `Agent`.
- `vkWallPosts()` — HasMany `VkWallPost`.
- `publication()` — HasOne `Publication` ВКонтакте с выбранным сценарием.
- `publications()` — HasMany `Publication` по всем каналам.

Спецметоды:
- `getPrice()` — цена с коррекцией (SALE < 1M → ×100).
- `getBasePrice()` — сырая цена.
- `getAddressFromLocation()` — строка "город, адрес" из JSON-поля location.

### Publication

**Файл:** `app/Models/Publication.php`

Таблица: `publications`.

Поля: `offer_id`, `channel`, `scenario`, `state`, `reason`, `metadata`. Пара `(offer_id, channel)` уникальна.

Casts: `scenario` → `ScenarioType`, `metadata` → array.

Связи:
- `tasks()` — HasMany `PublicationTask`.
- `offer()` — BelongsTo `Offer`.

### PublicationTask

**Файл:** `app/Models/PublicationTask.php`

Таблица: `publication_tasks`.

Fillable: `publication_id`, `type`, `status`, `error`, `external_id`, `dependent_task_id`.

Дополнительные поля действия: `action_key`, `operation`, `destination`, `idempotency_key`, `result`.

Casts: `type` → `PublicationTaskType`, `status` → `PublicationTaskStatus`, `result` → array.

Связи:
- `publication()` — BelongsTo `Publication`.
- `offer()` — HasOneThrough `Offer` через `Publication`.
- `parentTask()` — BelongsTo `PublicationTask` (через `dependent_task_id`).

### VkUser

**Файл:** `app/Models/VkUser.php`

Таблица: `vk_users`. Без timestamps.

`$hidden = ['vk_token']` — токен никогда не сериализуется.

Fillable: `agent_id`, `vk_user_id`, `vk_token`, `email`, `is_token_available`, и множество полей профиля (first_name, last_name, screen_name, domain, bdate, relation, city, и т.д.), `raw` (полный ответ API).

Casts: булевые поля, числа, `raw` → array.

Методы:
- `agent()` — BelongsTo `Agent`.
- `normalizeBdate(?string $bdate)` — нормализация формата даты (DD.MM.YYYY → YYYY-MM-DD).
- `getToken()` — возвращает `vk_token` или пустую строку.
- `getAgentId()` — int `agent_id`.

### VkWallPost

**Файл:** `app/Models/VkWallPost.php`

Таблица: `vk_posts`. Timestamp: `posted_at` (нет `updated_at`).

Fillable: `offer_id`, `post_id`, `owner_id`, `task_id`.

Связи:
- `offer()` — BelongsTo `Offer`.

Методы:
- `getFullId()` — возвращает `"{owner_id}_{post_id}"` (формат VK).

### ChannelGroup

**Файл:** `app/Models/ChannelGroup.php`

Таблица `channel_groups`. Без timestamps. Хранит внешний ID группы (`group_id`, BIGINT), город (`city`) и площадку (`channel`, enum `PostingChannel`). Индекс по `(channel, city)` используется при подборе групп. При миграции из `vk_groups` существующие записи получают канал `vk`.

### OkAccount

**Файл:** `app/Models/OkAccount.php`

Таблица `ok_accounts`. Один аккаунт на агента. Хранит `agent_id`, `profile_id`, `access_token`, `refresh_token` и `expires_at`. Оба токена шифруются при сохранении и скрыты при сериализации.

### VkProduct

**Файл:** `app/Models/VkProduct.php`

Таблица: `vk_products`. С timestamps.

Fillable: `offer_id`, `agent_id`, `group_id`, `product_id`, `task_id`, `is_archived`.

Casts: `group_id` → int, `product_id` → int, `is_archived` → bool.

Связи:
- `offer()` — BelongsTo `Offer`.
- `agent()` — BelongsTo `Agent`.
- `task()` — BelongsTo `PublicationTask`.

### VkLoopStory

**Файл:** `app/Models/VkLoopStory.php`

Таблица: `vk_loop_stories`. С timestamps.

Fillable: `offer_id`, `task_id`, `is_active`, `last_published_at`.

Casts: `is_active` → bool, `last_published_at` → datetime.

Связи:
- `offer()` — BelongsTo `Offer`.
- `task()` — BelongsTo `PublicationTask`.

### VkPostStat

**Файл:** `app/Models/VkPostStat.php`

Таблица: `vk_post_stats`. Timestamp: `datetime` (нет `updated_at`).

Fillable: `vk_post_id`, `views`.

Cast: `datetime` → datetime.

Связи:
- `vkWallPost()` — BelongsTo `VkWallPost`.

> Поле `is_active` в таблице `offers` — используется в `GetStatsCommand` для фильтрации активных постов, но не объявлено в fillable модели `Offer`. Добавляется на уровне БД.

### Setting

**Файл:** `app/Models/Setting.php`

Таблица: `settings`. Настройки агента (поздравления ДР, автоприветствие).

Доп. поля автоприветствия: `friend_request_welcome_enabled`, `friend_request_welcome_text`, `friend_request_card_id`.

Связи: `agent()`, `welcomeCard()` → `AgentWelcomeCard`.

### AgentWelcomeCard / AgentVkFriendRequest

См. [friend-request-welcome.md](friend-request-welcome.md).

## Диаграмма связей

```
Agent ──< Offer ──< VkWallPost
   │       │         
   ├─VkUser │         
   ├─Setting ──> AgentWelcomeCard
   └─AgentVkFriendRequest
           │         
       Publication ──< PublicationTask
           │                │
           │                └──> VkProduct
           │                └──> VkLoopStory
           │
       ChannelGroup (справочник групп ВК и ОК)
       
VkWallPost ──< VkPostStat
```
