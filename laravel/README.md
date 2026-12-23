# Rootline in Laravel

Start with the [main README](../README.md). You need PHP 8.4 or newer with `pdo_pgsql`, `pcntl`, `mbstring` and `curl`, plus Composer and git. Node is not needed.

```sh
composer setup              # install, create .env, migrate
./dev                       # server, workers and scheduler on port 5150
php artisan list            # commands, see project:create, project:fix and user:create
composer check              # code style and tests, needs the rootline_laravel_test database
```
