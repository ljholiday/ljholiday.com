<?php

declare(strict_types=1);

use LjHoliday\Framework\Http\Request;

$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->run(Request::fromGlobals());
