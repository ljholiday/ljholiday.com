<?php

declare(strict_types=1);

use LjHoliday\Framework\Http\Request;

$app = require dirname(__DIR__) . '/bootstrap/app.php';
require __DIR__ . '/support.php';
refuseInProduction($app);
$failures = [];

$check = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        $failures[] = $message;
    }
};

$home = $app->handle(new Request('GET', '/'));
$check($home->status() === 200, 'GET / returns 200');
$check(str_contains($home->body(), 'Lonn Holiday'), 'GET / renders the configured application name');

$hello = $app->handle(new Request('GET', '/hello/Lonn'));
$check($hello->status() === 200, 'parameter route returns 200');
$check($hello->body() === '{"hello":"Lonn"}', 'parameter route injects the decoded path value');
$check($hello->headers()['Content-Type'] === 'application/json; charset=utf-8', 'JSON response sets its content type');

$missing = $app->handle(new Request('GET', '/missing'));
$check($missing->status() === 404, 'unknown route returns 404');

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Framework tests passed.\n");
