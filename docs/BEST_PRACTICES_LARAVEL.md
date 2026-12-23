# Rootline: Laravel best practices

Researched 2026-12-23. "Docs" items come from the linked page. "Our rule" items are our own choices.

## Version
Docs ([releases](https://laravel.com/docs/releases)): Laravel 13, PHP 8.3 or higher. Constrain with `^13.0`.

## Queues
- Docs ([queues](https://laravel.com/docs/queues)): jobs get one attempt by default; the worker `--timeout` must be shorter than `retry_after`; `ShouldBeUnique` and `WithoutOverlapping` need a lock-capable cache; jobs can be dispatched after commit; restart workers on deploy and run them under a process monitor.
- Our rule: database queue, explicit tries and backoff. Jobs are dispatched after the transaction, and the `sweep` command repairs what was never queued. A job's timeout stays below `retry_after`.

## Database
- Docs ([queries](https://laravel.com/docs/queries)): `upsert` needs a primary or unique index on the conflict columns.
- Docs ([database](https://laravel.com/docs/database)): bind parameters in raw SQL; `DB::transaction` can retry deadlocks.
- Our rule: create partial unique indexes and `ON CONFLICT ... WHERE` upserts with raw SQL, and test them on PostgreSQL.
- Docs ([migrations](https://laravel.com/docs/migrations)): run production migrations with `migrate --force`; `--isolated` avoids parallel runs.

## Webhooks
- Docs ([validation](https://laravel.com/docs/validation)): use Form Requests; webhook requests may allow unknown fields.
- Our rule: verify the signature on the raw body with `hash_equals` before parsing, then answer quickly and queue the work.

## Telegram
- Docs ([HTTP client](https://laravel.com/docs/http-client)): 4xx/5xx do not throw unless you call `throw()`; set timeouts and retries.
- Our rule: never log the request URL, since it contains the bot token.

## Config and errors
- Docs ([configuration](https://laravel.com/docs/configuration)): never commit `.env`; call `env()` only in config files; `APP_DEBUG=false` in production.
- Docs ([errors](https://laravel.com/docs/errors)): configure exception handling in `bootstrap/app.php`.

## Tests, style, deploy
- Docs ([testing](https://laravel.com/docs/testing)): mostly feature tests.
- Docs ([Pint](https://laravel.com/docs/pint)): `pint --test` in CI.
- Docs ([deployment](https://laravel.com/docs/deployment)): web root is `public/`; run `optimize`; health check at `/up`.

## Structure
- Docs ([structure](https://laravel.com/docs/structure)): no required class locations and no modular-monolith guidance.
- Our rule: self-contained modules under `app/Modules`, everything else in Laravel's usual folders.
