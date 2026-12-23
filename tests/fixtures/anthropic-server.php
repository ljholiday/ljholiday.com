<?php
/** A minimal loopback fixture standing in for the Anthropic Messages API, for tests/agent.php. */
declare(strict_types=1);

$fixtureDir = (string) getenv('LJHOLIDAY_FIXTURE_DIR');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $_SERVER['REQUEST_URI'] !== '/v1/messages') {
    http_response_code(404);
    exit;
}

$delayFile = $fixtureDir . '/delay_ms.txt';
if (is_file($delayFile)) {
    usleep((int) file_get_contents($delayFile) * 1000);
}

// The real request body this call actually sent, for a test that needs to confirm what the
// provider was told -- never read by the fixture itself, only recorded for a test to inspect.
file_put_contents($fixtureDir . '/request.json', (string) file_get_contents('php://input'));

$statusFile = $fixtureDir . '/status.txt';
http_response_code(is_file($statusFile) ? (int) file_get_contents($statusFile) : 200);

header('Content-Type: application/json');
readfile($fixtureDir . '/response.json');
