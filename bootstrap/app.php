<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use LjHoliday\Framework\Application;

define('BASE_PATH', dirname(__DIR__));

require BASE_PATH . '/vendor/autoload.php';

Dotenv::createImmutable(BASE_PATH)->safeLoad();
$config = require BASE_PATH . '/config/config.php';

$app = new Application($config);
(require BASE_PATH . '/routes/web.php')($app);

return $app;
