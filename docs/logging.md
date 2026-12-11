# Журналы и сборщик ошибок

## Назначение

Пишет диагностические события в файлы JSONL через штатный журнал Laravel и Monolog. Отдельный сборщик группирует одинаковые ошибки и отдаёт короткую выборку агенту. Сборщик читает только локальный каталог. Журналы с прода забирает отдельная команда и кладёт снимок на диск, не меняя прежнюю сводку по FTP.

Ожидаемые отказы проверки полей и обычные HTTP-ответы в журнал ошибок не попадают: их по-прежнему отсекает обработчик исключений Laravel.

## Поток

```
Log::channel(...) / report(исключение)
    ↓
Маскирование секретов, request_id или operation_id из контекста Laravel
    ↓
Одна JSON-запись на строку в файле канала
    ↓
Локально: php artisan logs:query или MCP query_logs
С прода: scripts/collect-prod-logs.mjs скачивает суточные файлы и вызывает logs:query
    ↓
Группы, примеры и, при request_id, события этого запроса
```

## Каналы

**Файл:** `config/logging.php`

Файловые каналы приложения пишут JSONL. Имена файлов и ротация по суткам не изменились. Сбой записи в файл не прерывает исходную ошибку.

Ошибки публикации распределяются по каналам. Пути указаны относительно `storage/logs/`.

| Действие | Канал | Файл |
| --- | --- | --- |
| Пост ОК на странице агента | `ok` | `ok/posts/error-YYYY-MM-DD.log` |
| Загрузка фото в ОК | `ok-images` | `ok/images/error-YYYY-MM-DD.log` |
| Репост в ОК | `ok-reposts` | `ok/reposts/error-YYYY-MM-DD.log` |
| Создание, обновление и закрытие товара в ОК | `ok-products` | `ok/products/error-YYYY-MM-DD.log` |
| Публикация и повтор Момента в ОК | `ok-stories` | `ok/Stories/error-YYYY-MM-DD.log` |
| Подготовка и восстановление публикаций | `posting` | `posting/error-YYYY-MM-DD.log` |
| Подключение аккаунта ОК | `ok-auth` | `ok/auth/error-YYYY-MM-DD.log` |
| Создание, редактирование и архивация товара в ВК | `vk-products` | `vk/products/error-YYYY-MM-DD.log` |

Канал `vk-reposts` заменяет прежний `vkRepost`. Файл: `storage/logs/vk/reposts/error-YYYY-MM-DD.log`. Туда пишутся и частичный провал репоста в группу, и ошибка всего вызова. Пока таких записей не было, файла нет: успешный репост остаётся в канале `job`.

`slack`, `stderr`, `papertrail`, `syslog`, `errorlog` остаются в прежнем текстовом виде. Аварийный файл `storage/logs/laravel.log` тоже текстовый: он используется, только если канал не удалось открыть.

## Запись

**Файл:** `app/Logging/StructuredJsonFormatter.php`

`format(LogRecord $record): string` — одна строка JSON и перевод строки.

Обязательные поля: `timestamp` (UTC, ISO 8601), `level`, `message`, `event_name`, `service`, `environment`, `log_channel`, `context`.

`event_name` берётся из контекста вызова. Если его нет или он не похож на стабильное имя, пишется `app.log`. Меняющиеся значения остаются в `message` и `context`.

Необязательные поля добавляются только когда они есть: `request_id`, `operation_id`, `trace_id`, `span_id`, `component`, `operation`, `route`, `http_method`, `http_status`, `duration_ms`, `release`, `commit_sha`, `exception_class`, `exception_message`, `stack_trace`, `file`, `line`, `sqlstate`, `driver_code`.

`release` — текущая версия из `config/changelog.php`. `commit_sha` пишется только если задан `APP_COMMIT_SHA`. `trace_id` сам по себе не создаётся.

**Файл:** `app/Logging/SensitiveDataRedactor.php`

`redactValue(mixed $value, int $depth = 0, ?string $key = null): mixed` — маскирует ключи паролей, токенов, cookie и сессий, обрезает длинные строки и глубокие массивы.

`redactString(string $value): string` — маскирует заголовок Bearer, токен ВКонтакте и хвост сообщения с текстом SQL.

`redactTrace(string $value): string` — то же для текста стека, плюс значения в кавычках.

**Файл:** `app/Logging/ConfigureStructuredLogging.php`

`__invoke(Logger $logger, string $logChannel = ''): void` — вешает форматтер и процессор на канал. Имя канала передаётся в настройке `tap` после двоеточия.

## Корреляция

**Файл:** `app/Http/Middleware/AssignRequestId.php`

`handle(Request $request, Closure $next): Response` — берёт `X-Request-Id`, если это 8–128 символов из латиницы, цифр и `._:-`. Иначе создаёт UUID. Кладёт `request_id` в контекст Laravel и в заголовок ответа. Тело ответа не меняет.

`terminate(Request $request, Response $response): void` — очищает контекст после запроса.

**Файл:** `app/Logging/OperationContext.php`

`registerJobBoundary(): void` — до выполнения задания очереди запоминает контекст sync-соединения, после задания возвращает его. У задания другого соединения контекст после выполнения очищается.

`beforeJob(JobProcessing $event): void` — готовит идентификатор выполнения.

`onContextHydrated(Repository $context): void` — пишет в контекст задания `operation_id`, `component = queue` и имя задания. `request_id` исходного запроса, если он был передан вместе с заданием, сохраняется.

`afterJob(JobAttempted $event): void` — восстанавливает или очищает контекст.

`beforeCommand(CommandStarting $event): void` и `afterCommand(): void` — для консольной команды задают `operation_id`, `component = console` и имя команды, затем снимают их. Вложенная команда не затирает контекст внешней.

Маршрут и метод HTTP дописываются при сопоставлении маршрута: `component = http`, `route`, `http_method`.

> ВАЖНО: не хранить идентификатор запроса в своём singleton. Контекст Laravel живёт в рамках запроса, задания или команды и очищается на их границе.

## Исключения

Необработанное исключение по-прежнему пишет штатный обработчик Laravel. Повтор того же экземпляра в одном запросе второй раз не пишется.

В контекст такой записи кладётся `event_name = exception.reported`. Для ошибки запроса к базе добавляются `sqlstate` и `driver_code`. Текст SQL и подставленные значения в сообщение не входят. Кадр стека содержит файл и строку, без аргументов вызова.

## Сборщик

**Файл:** `app/Logging/LogQuery.php`

`query(iterable $records, array $options = []): array` — группирует уже прочитанные записи.

`scan(string $directory, array $options = []): array` — читает `*.log` в каталоге и вызывает `query`. Строки не в JSON пропускает и считает в `skipped_lines`.

`fingerprint(array $record): string` — короткий отпечаток группы: имя события, класс исключения, уровень и текст сообщения, в котором числа заменены на `#`.

Фильтры: `from`, `to` (ISO 8601, UTC), `level` (минимальный), `event_name`, `request_id`, `component`, `log_channel`. Без `request_id` и без уровня в группы попадают `WARNING` и выше. С `request_id` и без уровня возвращаются все уровни этого запроса, в том числе в поле `events`. Без интервала берутся последние 24 часа.

Ответ содержит `groups`: `fingerprint`, `event_name`, `exception_class`, `level`, `message`, `count`, `first_seen`, `last_seen`, `is_new`, до двух `samples`. `is_new` равен `null`, если список `known_fingerprints` не передан; `false`, если отпечаток в списке; иначе `true`.

`truncated = true` и `truncation_reason`:

| reason | Когда |
|---|---|
| `limit` | групп или событий больше `limit` |
| `max_bytes` | JSON ответа больше `max_bytes` |
| `scan_limit` | просмотрено больше `max_lines` строк, счётчики могут быть неполными |
| `group_limit` | разных отпечатков больше 300 |

`limit` от 1 до 100, по умолчанию 30. `max_bytes` от 1000 до 150000, по умолчанию 60000. `max_lines` от 1 до 50000, по умолчанию 20000.

Имя файла с датой `YYYY-MM-DD` отбирается по суткам Москвы, потому что так называются суточные файлы. Отбор строк внутри файла идёт по полю `timestamp` в UTC.

### logs:query

**Файл:** `app/Console/Commands/QueryLogsCommand.php`

`handle(LogQuery $query): int` — печатает JSON в stdout и ничего больше. Код `0` при успехе, `1` при неверных аргументах; тогда в stdout объект с полем `error`.

| Опция | Поле сборщика |
|---|---|
| `--from`, `--to` | интервал |
| `--level` | минимальный уровень |
| `--event` | `event_name` |
| `--request` | `request_id` |
| `--component` | компонент |
| `--channel` | `log_channel` |
| `--limit`, `--max-bytes`, `--max-lines` | пределы |
| `--known` | отпечатки через запятую |
| `--dir` | каталог вместо `storage/logs` |

### MCP query_logs

**Файл:** `tools/log-collector/server.mjs`

Инструмент `query_logs` вызывает `php artisan logs:query` в корне проекта. Аргументы те же, каталог снаружи не задаётся: читается `storage/logs` этого приложения. Ответ — JSON сборщика. При ошибке аргументов или запуска текст ошибки и признак ошибки инструмента.

Прежний инструмент `summarize_prod_logs` не менялся. Он по-прежнему читает четыре журнала ВКонтакте по FTP и отдаёт старую сводку: канал, уровень, текст и число. Поля `event_name`, `fingerprint`, `request_id` и класс исключения в эту сводку не входят.

### Сбор журналов с прода

**Файл:** `scripts/collect-prod-logs.mjs`

Скачивает суточные JSONL за интервал в `storage/app/prod-log-snapshot` и печатает в stdout один JSON. Предыдущий снимок в этом каталоге заменяется. Код выхода `0` — в объекте есть `collected` и `query`. Код `1` — в объекте только `error`.

`collected.files` — скачанные файлы: канал, дата, путь, размер, `json_lines`, `text_lines`. `missing_files` — файла нет. `download_errors` — скачивание сорвалось, файл может существовать. `query` — ответ `LogQuery` по снимку.

Строка не в JSON в группы не попадает. Она видна как `text_lines` у файла и в `query.skipped_lines`.

Доступ берётся из `PROD_LOG_FTP_HOST`, `PROD_LOG_FTP_USER`, `PROD_LOG_FTP_PASSWORD`. Если переменных нет, те же три поля читаются из локальной настройки сервера `prod-logs`.

| Аргумент | Интервал |
|---|---|
| без аргументов | последние 24 часа |
| `--minutes`, `--hours` | назад от текущего момента |
| `--date=YYYY-MM-DD` | сутки по Москве |
| `--from`, `--to` | явный интервал, ISO 8601 |

Повторяются фильтры сборщика: `--level`, `--event`, `--request`, `--component`, `--channel`, `--limit`, `--known`. Просмотр ограничен 50000 строками.

Пути каналов сборщика приведены выше и в `scripts/collect-prod-logs.mjs`. Канал `posting` проверяется непосредственно в журналах приложения. Остальные пути: `job` → `job-YYYY-MM-DD.log`; `vk` → `vk/posts/error-YYYY-MM-DD.log`; `vk-reposts` → `vk/reposts/error-YYYY-MM-DD.log`; `vk-sync` → `vk/sync/error-YYYY-MM-DD.log`; `vk-images` → `vk/images/error-YYYY-MM-DD.log`; `check_tokens` → `vk/tokens/error-YYYY-MM-DD.log`; `stats` → `vk/stats/error-YYYY-MM-DD.log`; `llm` → `llm/error-YYYY-MM-DD.log`.

Проверка без сети и без доступа: `node scripts/collect-prod-logs.mjs --self-test`.

## Ограничение

> ВАЖНО: в вызов журнала не передавать токен, пароль, cookie, SQL с подставленными значениями и полный запрос. Маскирование — защита на случай ошибки, а не разрешение такие данные логировать.
