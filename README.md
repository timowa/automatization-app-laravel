<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## Автопубликация недвижимости

Приложение принимает данные об объектах через `POST /offer` и публикует объявления на страницах агентов во ВКонтакте и Одноклассниках. Фоновые задачи также публикуют материалы в группах, создают товары, истории ВКонтакте и Моменты Одноклассников.

- [Техническая документация](docs/README.md)
- [Подключение и настройка Одноклассников](docs/ok-posting.md)
- [Обновление приложения и перенос задач](docs/publications-and-tasks.md#обновление-установленного-приложения)

## SDK Одноклассников

Приложение использует пакет [timowae/ok-php-sdk](https://packagist.org/packages/timowae/ok-php-sdk) из Packagist. В `composer.json` задан диапазон `^1.0`, а конкретную версию и ссылку на архив [GitHub](https://github.com/timowa/ok-php-sdk) фиксирует `composer.lock`. Установите зависимости и проверьте источник пакета из корня проекта.

```bash
composer install
composer show timowae/ok-php-sdk
```

Для версии `v1.0.0` в выводе ожидаются источник `[git]` и архив `[zip]` с GitHub. Если видите `dev-master` и `[path]`, проверьте, что в развёрнутую ветку попали оба файла Composer с переходом на Packagist.

## phpMyAdmin для локальной разработки

Запустите `docker compose up -d phpmyadmin`. Docker Compose также запустит MySQL, если он ещё не запущен.

Откройте [phpMyAdmin](http://127.0.0.1:8081) и войдите под пользователем MySQL из `docker-compose.yml` (`MYSQL_USER` и `MYSQL_PASSWORD`). Если пароль в существующей базе менялся, используйте действующий пароль.

## phpMyAdmin на сервере

phpMyAdmin открывается по прямому адресу `/phpmyadmin/` на HTTPS-домене админки. Если сессия админки закончилась, сначала откроется форма входа Laravel. Затем phpMyAdmin запросит логин и пароль MySQL. Используйте отдельного пользователя MySQL с нужными правами на базу.

В серверном `.env` задайте `APP_URL` с адресом админки на HTTPS без завершающего слеша и `SESSION_SECURE_COOKIE=true`. Включите `include /etc/nginx/server-includes/*.locations.conf;` в блоке `server` Nginx, который обслуживает админку по HTTPS. В репозитории `default.conf` содержит HTTP-блок, который отклоняет доступ к phpMyAdmin. Если HTTPS завершается на другом прокси, настройте HTTPS до этого Nginx, чтобы проверка выполнялась на защищённом соединении.

После обновления конфигурации пересоздайте контейнеры командой `docker compose -f docker-compose.prod.yml up -d phpmyadmin nginx`. Для проверки откройте адрес в приватном окне. Должна появиться форма Laravel, а после входа — форма MySQL. После выхода из Laravel обновление страницы phpMyAdmin должно снова отправить на вход в админку.

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
