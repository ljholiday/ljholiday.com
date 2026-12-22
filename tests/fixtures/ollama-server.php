<?php
/** A minimal loopback fixture standing in for a self-hosted Ollama chat endpoint, for tests/model_router.php. */
declare(strict_types=1);

$fixtureDir = (string) getenv('LJHOLIDAY_FIXTURE_DIR');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $_SERVER['REQUEST_URI'] !== '/api/chat') {
    http_response_code(404);
    exit;
}

$statusFile = $fixtureDir . '/status.txt';
http_response_code(is_file($statusFile) ? (int) file_get_contents($statusFile) : 200);

header('Content-Type: application/json');
readfile($fixtureDir . '/response.json');
