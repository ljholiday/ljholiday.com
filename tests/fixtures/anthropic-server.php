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

$statusFile = $fixtureDir . '/status.txt';
http_response_code(is_file($statusFile) ? (int) file_get_contents($statusFile) : 200);

header('Content-Type: application/json');
readfile($fixtureDir . '/response.json');
