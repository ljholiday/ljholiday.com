# ljholiday.local

A small PHP application framework with Composer PSR-4 autoloading.

## Requirements

- PHP 8.2 or newer
- Apache with `mod_rewrite`, or any web server pointed at `public/`

## Setup

```bash
cp .env.example .env
composer install
php bin/console migrate:up
composer test
composer test:business
```

The web document root must be `public/`. Application routes live in `routes/web.php`.

## Structure

- `public/` is the only web entry point.
- `src/Framework/` contains reusable HTTP, routing, container, view, and application code.
- `src/App/` contains this site's controllers and business domain code.
  - `src/App/Database/` — the PDO connection factory and SQL migration runner.
  - `src/App/Business/` — the product registry, transaction ledger, activity log and operational settings.
  - `src/App/Tasks/` — the persistent task queue and its dispatcher.
- `config/config.php` is the only code that reads deployment environment values.
- `templates/` contains server-rendered views.
- `migrations/` holds numbered, checksummed SQL files applied by `bin/console migrate:up`.
- `docs/architecture.md` is the six-phase LJHoliday business architecture and provisioning checklist.

## Business infrastructure (Phase 1)

LJHoliday operates as a registry of products/services, a transaction ledger, and a
persistent task queue, all in the `ljholiday` MariaDB database.

- `bin/console migrate:status` / `migrate:up` — inspect and apply schema migrations.
- `bin/console product:list|create|publish|retire` — manage the product registry.
  A product's slug is dynamically routed at `/{slug}` once published (see
  `ProductController`); a short list of reserved slugs can never be registered.
- `bin/console ledger:report` — revenue/expense totals, overall and by product.
- `bin/console task:enqueue|task:list` — inspect or schedule queued work.
- `bin/console queue:work` — the single cron entry point. Schedule it at the host's
  shortest allowed interval; overlapping invocations are safe and no-op.
- `bin/console suspend|resume|settings:get|settings:set` — the global suspension
  switch and other runtime-mutable operational settings.
- `bin/console activity:attention` — decisions and failures awaiting the owner.
- `bin/console preflight` — verifies PHP, the database schema and configuration
  before relying on an environment.

## Adding a page

Add a controller under `src/App/Controller`, then register it in `routes/web.php`:

```php
$app->router()->get('/about', [AboutController::class, 'index'], 'about');
```

Controller constructor dependencies are resolved through the PSR-11 container.
# Captain Lonn James Holiday


## Philosophy

- Build simple things that work.
- Design for life, not likes.
- Software should be modular, maintainable, and humane.


I live mobile—boats, vans, Airbnbs, whatever keeps me moving forward.  
Always hacking, always shipping.  

Reach me: [ljholiday.com](https://ljholiday.com) 
