# Техническая документация проекта vk19-app

Документация по модулям проекта автоматизации публикации объектов недвижимости во ВКонтакте и Одноклассниках.

## Структура документации

| Файл | Модуль |
|---|---|
| [webhook-and-offer.md](webhook-and-offer.md) | Приём вебхука, парсинг, DTO, модель Offer, дедупликация |
| [scenarios.md](scenarios.md) | Правила выбора сценариев ВК и ОК, планы задач |
| [publications-and-tasks.md](publications-and-tasks.md) | Публикации, задачи, зависимости, жизненный цикл |
| [jobs.md](jobs.md) | Фоновые задачи ВКонтакте и Одноклассников |
| [ok-posting.md](ok-posting.md) | Подключение Одноклассников, группы, посты, товары и Моменты |
| [vk-api-service.md](vk-api-service.md) | VkApiService — обёртка над VK PHP SDK |
| [vk-wallpost-templates.md](vk-wallpost-templates.md) | Шаблоны постов и генерация текста |
| [vk-stories.md](vk-stories.md) | Шаблоны и генерация историй (баннеры) |
| [models.md](models.md) | Модели Eloquent и связи |
| [enums.md](enums.md) | Перечисления (статусы, типы, категории) |
| [actions.md](actions.md) | Actions — слой бизнес-логики |
| [admin-panel.md](admin-panel.md) | Админ-панель: контроллеры, middleware, авторизация |
| [friend-request-welcome.md](friend-request-welcome.md) | Автоприветствие на заявку в друзья: настройки, визитка, sync/process |
| [console-commands.md](console-commands.md) | Artisan-команды |
| [helpers.md](helpers.md) | Вспомогательные классы, функции, трейты, исключения |
| [logging.md](logging.md) | Структурированные журналы и сборщик для разбора ошибок |
| [monitoring-agent-prompt.md](monitoring-agent-prompt.md) | Подключение `GET /metriks` и задание агенту для настройки Prometheus, Grafana и Loki |
| [monitoring-integration-prompt.md](monitoring-integration-prompt.md) | Подключение серверных Node Exporter, cAdvisor и Loki к работающему локальному сборщику |
| [Серверный мониторинг](../monitoring/README.md) | Ручное развёртывание, контроль доставки событий и откат |

## Общий поток

```
Вебхук (POST /offer) массив offers
    ↓
OfferParser → OfferData DTO → валидация дублей → Offer::create()
    ↓
OfferCreatedEvent → ProcessOfferListener (async)
    ↓
PlanOfferChannels → OfferChangesDetector → OfferChanged DTO
    ↓
ScenarioPlanner → ScenarioResolver → VkPublicationPlanner / OkPublicationPlanner
    ↓
CreatePublicationAction → Publication + PublicationTask[] для каждого канала
    ↓
TaskDispatcher → Job::dispatch() (независимые задачи)
    ↓
Job: PROCESSING → SUCCESS → DependencyResolver → PENDING зависимых
    ↓
TaskDispatcher → Job::dispatch() (зависимые задачи)
```

## Аудит мультиканальной публикации

1. [Новые функции и риски загрузки медиа](audit/01-new-functionality.md)
2. [Архитектура и общие правила каналов](audit/02-architecture.md)
3. [Аудит тестов и команды проверки](audit/03-tests.md)
