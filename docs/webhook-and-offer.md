# Модуль приёма вебхука и работы с Offer

## Назначение

Приём входящих данных об объектах недвижимости через вебхук `POST /offer`, парсинг в DTO, валидация на дубли, сохранение в БД и запуск процесса автоматизации через event.

## Компоненты

### OfferController

**Файл:** `app/Http/Controllers/OfferController.php`

Единственный API-контроллер. Отвечает за приём вебхука.

- `offer(OfferWebhookRequest $request)` — принимает массив `offers`, передаёт в `ReceiveOfferWebhookAction`, возвращает `200 OK` или `502 Error`.
- `index()` — редирект на `/agents` (веб-панель).

Контроллер только принимает запрос и формирует ответ. Вся логика вынесена в Action.

### OfferWebhookRequest

**Файл:** `app/Http/Requests/OfferWebhookRequest.php`

У каждой записи в `offers` обязательны `id`, `code`, `url`, `agent.phone`, `location.city`, `location.address`, `deal`, `category` и `status`. Фотографии, видео, этажность, площади, залог и комиссию можно опустить.

Числовая цена `price` обязательна, кроме первого активного снимка по коду объекта. В этом случае отсутствие цены или `null` означает нулевую цену для анонса. Черновики не мешают приёму такого снимка. Нечисловой текст в цене отклоняется. Перед сохранением система повторно проверяет наличие принятого снимка под блокировкой, в том числе для двух записей одного объекта в одном запросе.

При HTTP 422 журнал мониторинга содержит имена полей и нарушенных правил в `context.validation`, например `offers.*.price.Numeric`. Значения полей и содержимое отклонённого запроса в эту запись не попадают.

### ReceiveOfferWebhookAction

**Файл:** `app/Actions/ReceiveOfferWebhookAction.php`

Оркестрирует обработку массива офферов из вебхука.

Поток:
1. Логирует количество полученных офферов (канал `job`).
2. Для каждого оффера:
   - Парсит через `OfferParser::parse()` в `OfferData`.
   - При ошибке парсинга логирует warning/error и сохраняет запись с причиной пропуска без задач.
   - Первый активный снимок без фото и видео сохраняет с `is_draft = true`. Черновик не создаёт задач. Первый запрос с материалами может запустить начальный сценарий.
   - При поиске дубликатов и предыдущей записи учитывает только принятые снимки без признака черновика. Для проверки дубликата ищет существующую запись в `offers` по `code` + `price` + `stage` + `status` + `agent_id`. При совпадении сохраняет запись с причиной «Дубликат существующего оффера» без задач.
   - Находит предыдущий оффер по `code` (последний по `id`).
   - В транзакции сохраняет снимок, фотографии, `posting_pending = true` и `posting_previous_offer_id`.
   - Диспатчит `OfferCreatedEvent` с `prevOfferId` и `newOfferId`. Если постановка в очередь не удалась, обработку подхватывает `posting:recover`.

### OfferParser

**Файл:** `app/Helpers/OfferParser.php`

Преобразует сырой массив данных вебхука в `OfferData` DTO.

- Извлекает номер телефона агента, ищет `Agent` по `phone`.
- Если агент не найден — бросает `OfferParserException`.
- Парсит фото: извлекает URL из массива `photos`.
- Преобразует строковые значения enum-полей (`city`, `deal`, `category`, `status`) через `tryFromLabel()`.
- Возвращает `OfferData` с типизированными полями.

### OfferData

**Файл:** `app/DTO/OfferData.php`

DTO — снимок данных одного объекта из вебхука.

Поля: `offerId`, `code`, `stage`, `status` (OfferStatus), `city` (City), `agentId`, `price`, `commission`, `deposit`, `area`, `kitchenArea`, `livingArea`, `rooms`, `roomsOffered`, `floor`, `floors`, `images` (array), `deal` (Deal), `category` (Category), `location` (array).

Метод `getArray()` — преобразует DTO в массив для `Offer::create()` (ключи соответствуют fillable модели Offer).

### OfferCreatedEvent

**Файл:** `app/Events/OfferCreatedEvent.php`

Событие, диспатчится после создания нового Offer.

Поля:
- `?int $prevOfferId` — ID предыдущего оффера по этому коду (null если первого).
- `int $newOfferId` — ID нового оффера.

Обработчик: `ProcessOfferListener` (см. `docs/scenarios.md`).

### OfferChangesDetector

**Файл:** `app/Helpers/OfferChangesDetector.php`

Определяет, какие поля изменились между предыдущим и новым оффером.

Отслеживаемые поля: `price`, `status`, `stage`, `agent_id`.

- Если `previous === null` — возвращает все отслеживаемые поля (считается, что все изменились).
- Иначе возвращает массив полей, значения которых различаются.

Результат используется в `OfferChanged` DTO для `ScenarioResolver`.

### OfferChanged

**Файл:** `app/DTO/OfferChanged.php`

DTO, связывающий предыдущий и новый оффер с массивом изменений.

Поля:
- `?Offer $previous` — предыдущий оффер (null если первого).
- `Offer $current` — новый оффер.
- `array $changes` — список изменённых полей.

## Модель Offer

**Файл:** `app/Models/Offer.php`

Таблица: `offers`. Timestamps: только `created_at`.

Fillable: `offer_id`, `code`, `stage`, `status`, `price`, `area`, `kitchen_area`, `living_area`, `city`, `location`, `agent_id`, `images`, `deal`, `category`, `rooms`, `rooms_offered`, `floor`, `floors_total`, `commission`, `deposit`.

Casts: `images` → array, `location` → array, площади → float, числа → integer.

Методы:
- `city()`, `deal()`, `category()`, `status()` — возвращают соответствующие enum из значения БД.
- `agent()` — BelongsTo Agent.
- `vkWallPosts()` — HasMany VkWallPost.
- `publication()` — публикация ВКонтакте с выбранным сценарием.
- `publications()` — публикации всех каналов.
- `getPrice()` — цена с коррекцией: если `deal === SALE` и цена < 1 000 000, умножает на 100 (копейки → рубли).
- `getBasePrice()` — сырая цена из БД без коррекции.
- `getAddressFromLocation()` — формирует строку адреса из `location` (город + адрес).

## Дедупликация

Если в `offers` уже есть принятая запись без признака черновика с теми же `code`, `price`, `stage`, `status` и `agent_id`, повторный снимок сохраняется с причиной пропуска «Дубликат существующего оффера». Публикации по нему не запускаются ни в одном канале.

## Уникальность объекта

Уникальность объекта недвижимости определяется полем `offers.code`. По одному объекту может быть создано несколько записей Offer (разные стадии, цены, статусы).
