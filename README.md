# ljholiday.local

A small PHP application framework with Composer PSR-4 autoloading.

## Requirements

- PHP 8.2 or newer
- Apache with `mod_rewrite`, or any web server pointed at `public/`

## Setup

```bash
cp .env.example .env
composer install
composer test
```

The web document root must be `public/`. Application routes live in `routes/web.php`.

## Structure

- `public/` is the only web entry point.
- `src/Framework/` contains reusable HTTP, routing, container, view, and application code.
- `src/App/` contains this site's controllers and future domain code.
- `config/config.php` is the only code that reads deployment environment values.
- `templates/` contains server-rendered views.
- `bin/console route:list` lists registered routes.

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
