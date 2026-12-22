<?php
/** Loopback Brave Web Search fixture. Never used outside this test suite. */
declare(strict_types=1);

$directory = getenv('LJHOLIDAY_FIXTURE_DIR');
if (!$directory || !is_dir($directory) || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') {
    http_response_code(403);
    exit;
}

header('Content-Type: application/json');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path === '/res/v1/web/search' && ($_SERVER['HTTP_X_SUBSCRIPTION_TOKEN'] ?? '') !== '') {
    $query = (string) ($_GET['q'] ?? '');
    $file = $directory . '/search-results.json';
    // A scripted fixture: the test writes the exact results this query should "find", keyed by
    // nothing but call order -- simulating real (if canned) market conditions, not a mock of
    // CommercialResearchService itself.
    $results = is_file($file) ? json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : [];

    echo json_encode(['query' => ['original' => $query], 'web' => ['results' => $results]]);
    exit;
}

http_response_code(404);
echo json_encode(['error' => ['message' => 'Unknown fixture route.']]);
