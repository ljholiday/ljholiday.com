<?php
/** A minimal loopback fixture standing in for Google's PageSpeed Insights API, for tests/site_presentation.php. */
declare(strict_types=1);

$fixtureDir = (string) getenv('LJHOLIDAY_FIXTURE_DIR');

if ($_SERVER['REQUEST_METHOD'] !== 'GET' || !str_starts_with($_SERVER['REQUEST_URI'], '/pagespeedonline/v5/runPagespeed')) {
    http_response_code(404);
    exit;
}

$statusFile = $fixtureDir . '/status.txt';
http_response_code(is_file($statusFile) ? (int) file_get_contents($statusFile) : 200);

header('Content-Type: application/json');
readfile($fixtureDir . '/response.json');
