# Задание агенту локального проекта app-monitoring

Доработай существующий Docker Compose проекта `app-monitoring` на компьютере пользователя. В нём Grafana и Prometheus уже собирают данные продакшена Laravel vk19 по HTTPS с `GET /metriks`. Сохрани этот сбор, его авторизацию, действующие источники, UID дашборда, панели других проектов, переменные и постоянные тома. Добавь показатели реального Linux-сервера, его контейнеров и журнал пути объекта от вебхука до задач. Изменения делай только в локальном проекте сборщика. Не управляй сервером и не отправляй тестовые офферы. Все подписи для пользователя сделай на русском.

## Источники и доступ

Рабочий узел — `24it.biz`. На сервере развёрнут отдельный проект Docker Compose `vk19-monitoring`. Его адреса доступны через loopback сервера.

| Назначение | Удалённый адрес | Как подключить |
|---|---|---|
| Метрики Laravel | Действующая цель `/metriks` | Оставь без изменений |
| Node Exporter | `127.0.0.1:19100/metrics` | Новая цель Prometheus `vk19-node` |
| cAdvisor | `127.0.0.1:18080/metrics` | Новая цель Prometheus `vk19-cadvisor` |
| Loki | `127.0.0.1:13100` | Серверный источник Grafana типа Loki, UID `vk19-loki` |

Alloy уже читает только `storage/logs/monitoring/events-*.log` и передаёт отобранные события в Loki на сервере. Второй экземпляр Alloy, Loki или экспортёров на компьютере не нужен. Loki хранит данные 7 суток, в том числе когда локальный компьютер выключен. У локального Prometheus во время отключения останутся пропуски.

1. Изучи файлы проекта и разрешённые локальные подключения. Для трёх новых источников нужен SSH-туннель, инициируемый компьютером. SSH-секрет GitHub Actions используется только при развёртывании. У локального клиента такого доступа автоматически нет. При проверке ключ пользователя `sftpuser` не был принят. Используй подтверждённый SSH-алиас или отдельный ключ с разрешением на перенаправление этих трёх портов. Не добавляй ключи на сервер, не извлекай секреты GitHub. Если нет доступа, выполни все независимые правки и локальные тесты и укажи, какой именно доступ нужен. Не запрашивай пароль или приватный ключ в чате.
2. Проверяй ключ хоста строго. На момент настройки ED25519 для `24it.biz` имел отпечаток `SHA256:Qe9k9SnB0fU/AX/lBGOzjxVyU5ZU4UQUYXUHApYW1U4`. Сверь его с доверенным known_hosts. При расхождении останови подключение. Не отключай проверку.
3. Предпочтителен сервис `vk19-tunnel` в отдельной сети Compose с Prometheus и Grafana. Не публикуй его порты на хосте. Настрой OpenSSH с `-NT`, `BatchMode=yes`, `ExitOnForwardFailure=yes`, `StrictHostKeyChecking=yes`, `ServerAliveInterval=20`, `ServerAliveCountMax=3`, автоперезапуском и отдельным known_hosts. Привязывай локальные входы к адресу, доступному только в сети контейнеров. Внутри изолированного контейнера допустимы `-L 0.0.0.0:19100:127.0.0.1:19100`, `-L 0.0.0.0:18080:127.0.0.1:18080`, `-L 0.0.0.0:13100:127.0.0.1:13100` без публикации через ports. Не используй host network для такого варианта. Не монтируй весь ~/.ssh, личный ключ общего назначения или Docker socket. Подключай только выделенные секреты, исключённые из Git.
4. Если уже есть управляемый SSH-туннель на macOS, его входы должны слушать только 127.0.0.1. Проверь достижимость через `host.docker.internal` из обоих контейнеров. При необходимости используй сервис в сети Compose. Изнутри контейнера localhost ведёт на сам контейнер.
5. Интегрируй следующие задания в текущий список scrape_configs. Если эти имена заняты, проверь существующие цели и исключи двойной сбор. При другом способе туннелирования адаптируй имя хоста. Сохрани период текущего опроса Laravel.

```yaml
scrape_configs:
  - job_name: vk19-node
    scrape_interval: 30s
    scrape_timeout: 8s
    static_configs:
      - targets: ["vk19-tunnel:19100"]
        labels: {environment: production, host: vk19}
  - job_name: vk19-cadvisor
    scrape_interval: 30s
    scrape_timeout: 8s
    static_configs:
      - targets: ["vk19-tunnel:18080"]
        labels: {environment: production, host: vk19}
```

Добавь источник Loki в Grafana через provisioning. Укажи `access: proxy`, `url: http://vk19-tunnel:13100`, `isDefault: false`. Запросы к Loki выполняет сервер Grafana. Токен Laravel на эти три адреса передавать нельзя. Ограничь доступ к дашборду и журналам. Не включай публичную выдачу, анонимный доступ или уведомления.

## Панели

Встрой панели в существующий дашборд, вместо заглушек. Раздели состояние SSH-туннеля, цели Laravel, двух экспортёров и доступность Loki. Если обе новые цели недоступны, а прямой опрос Laravel работает, покажи возможный обрыв туннеля. Пустое значение не заменяй нулём.

**Сервер.** На первом экране покажи загрузку CPU, доступную память, процент заполнения диска, время работы, нагрузку за 1/5/15 минут, задержку очереди и число зависших задач. Для общей картины используй Node Exporter, отдельно оставь видимые Laravel данные PHP-FPM и его cgroup. Добавь дисковый ввод-вывод и сетевой трафик по физическим интерфейсам. Ниже заготовки PromQL, адаптируй фильтры к текущим переменным.

```promql
up{job=~"vk19-node|vk19-cadvisor",host="vk19"}
100 * (1 - avg by (host) (rate(node_cpu_seconds_total{job="vk19-node",mode="idle"}[5m])))
100 * (1 - node_memory_MemAvailable_bytes{job="vk19-node"} / node_memory_MemTotal_bytes{job="vk19-node"})
100 * (1 - node_filesystem_avail_bytes{job="vk19-node",mountpoint="/"} / node_filesystem_size_bytes{job="vk19-node",mountpoint="/"})
time() - node_boot_time_seconds{job="vk19-node"}
```

**Контейнеры.** Используй метку `name`. Отдельно покажи `vk19-app`, `vk19-nginx`, `vk19-mysql`, `vk19-queue`, `vk19-scheduler`. Сделай таблицу, фильтр и графики CPU в ядрах, рабочего набора памяти в MiB, приёма и передачи данных в байтах в секунду. Не показывай отсутствие метрики как остановку контейнера без проверки доступности экспортёра. Добавь дисковые операции, если они присутствуют. При наличии отдельных рядов по ядрам вместе с cpu="total" используй только суммарный ряд.

```promql
sum by (name) (rate(container_cpu_usage_seconds_total{job="vk19-cadvisor",name=~"vk19-(app|nginx|mysql|queue|scheduler)"}[5m]))
max by (name) (container_memory_working_set_bytes{job="vk19-cadvisor",name=~"vk19-(app|nginx|mysql|queue|scheduler)"})
sum by (name) (rate(container_network_receive_bytes_total{job="vk19-cadvisor",name=~"vk19-(app|nginx|mysql|queue|scheduler)",interface!="lo"}[5m]))
sum by (name) (rate(container_network_transmit_bytes_total{job="vk19-cadvisor",name=~"vk19-(app|nginx|mysql|queue|scheduler)",interface!="lo"}[5m]))
```

**Журналы.** Метки потока Loki — `job="vk19-monitoring",environment="production",host="vk19"`. Разбирай JSON на этапе запроса. Для связи используй request_id, затем context.offer_id → context.publication_id → context.task_id. Идентификаторы не входят в индексные метки. Предусмотри переход из списка запросов в хронологию с сохранением интервала, фильтры по коду объекта, площадке, типу задачи и статусу. Для отдельного повторного запуска задачи исходный request_id может отсутствовать.

| event_name | Что показать |
|---|---|
| webhook.response | Одна строка на запрос. Время, request_id, http_status, duration_ms, context.received и context.saved. При 401 тело скрыто |
| webhook.offer | context.position, code, category, city, price, status, stage, result и offer_id при наличии. Результаты accepted, duplicate, skipped, rejected и not_saved переведи на русский |
| publication.created | context.offer_id, publication_id, channel (vk, ok), state (tasks, skipped, planning_failed), scenario при наличии. У одного объекта может быть несколько площадок |
| offer.skipped | context.offer_id и result |
| publication.task | context.publication_id, task_id, type, status. Выдели success и failed, покажи их количество и долю успеха за выбранный период |
| monitoring.probe | Служебная проверка доставки. Исключи из бизнес-показателей, используй при приёмке |

Примеры LogQL для проверки. В интерфейсе экранируй пользовательские значения и ограничивай объём выборки.

```logql
{job="vk19-monitoring",environment="production",host="vk19"} | json | event_name="monitoring.probe" | __error__=""
{job="vk19-monitoring",environment="production",host="vk19"} | json | event_name="webhook.response" | __error__=""
{job="vk19-monitoring",environment="production",host="vk19"} | json | request_id="${request_id}" | __error__=""
{job="vk19-monitoring",environment="production",host="vk19"} | json | event_name="webhook.offer" | context_code="${code}" | __error__=""
sum by (kind, outcome) (count_over_time({job="vk19-monitoring",environment="production",host="vk19"} | json event="event_name", kind="context.type", outcome="context.status" | event="publication.task" | outcome=~"success|failed" | __error__="" [$__range]))
```

Покажи медиану и p95 времени ответа по duration_ms. HTTP 200 относится к приёму запроса. Итоги публикации смотри в событиях задач. Повторные попытки могут дать несколько завершений одной задачи. Массовые SQL-переходы между промежуточными статусами не всегда попадают в журнал. Для текущего состояния используй `vk19_publication_tasks` из Laravel. Если есть только служебные события, покажи «Ожидаем новые запросы» и не подменяй данные примерами.

## Приёмка

- Проверь Compose и конфигурацию Prometheus штатными валидаторами, затем запусти только изменяемые локальные сервисы без удаления томов. Проверь доступ из соответствующих контейнеров, состояние обоих новых targets на двух опросах, сохранение работоспособности прежней цели и панелей.
- Проверь `/ready` Loki, поиск `monitoring.probe` за 7 дней и отрисовку панелей без ошибок. Проверь восстановление после перезапуска туннеля. При отсутствии рабочих запросов используй изолированные локальные данные для проверки переходов, без записи в продакшен.
- Передай список изменений, команды запуска и отката, ссылки на локальный дашборд и Explore, список реально проверенных источников. Явно укажи недостающие доступы и ограничения. Не сообщай об успешном подключении без проверки из Docker.
