<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use LjHoliday\App\Database\Connection;
use LjHoliday\Framework\Application;

define('BASE_PATH', dirname(__DIR__));

require BASE_PATH . '/vendor/autoload.php';

Dotenv::createImmutable(BASE_PATH)->safeLoad();
$config = require BASE_PATH . '/config/config.php';

$app = new Application($config);

// Lazy: routes and commands that never touch the database never open a connection.
$pdo = null;
$app->container()->bind(PDO::class, static function () use (&$pdo, $config): PDO {
    return $pdo ??= Connection::make($config['database']);
});

(require BASE_PATH . '/routes/web.php')($app);

return $app;
