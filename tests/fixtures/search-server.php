<?php
/** Loopback Brave Web Search fixture. Never used outside this test suite. */
declare(strict_types=1);

$directory = getenv('LJHOLIDAY_FIXTURE_DIR');
if (!$directory || !is_dir($directory) || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') {
    http_response_code(403);
    exit;
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path === '/res/v1/web/search' && ($_SERVER['HTTP_X_SUBSCRIPTION_TOKEN'] ?? '') !== '') {
    header('Content-Type: application/json');
    $query = (string) ($_GET['q'] ?? '');
    $file = $directory . '/search-results.json';
    // A scripted fixture: the test writes the exact results this query should "find", keyed by
    // nothing but call order -- simulating real (if canned) market conditions, not a mock of
    // CommercialResearchService itself.
    $results = is_file($file) ? json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : [];

    echo json_encode(['query' => ['original' => $query], 'web' => ['results' => $results]]);
    exit;
}

// Any other path simulates a search result's own source page, fetched directly by
// PageContentFetcher -- real retrieval of real (if canned) content, not a mock of that class.
// A test pointing a result's url at /no-invitation or /unreachable exercises the cases where
// retrieval succeeds but shows no actual invitation to contact, or fails outright; any other
// path is content that genuinely does invite contact.
if ($path === '/no-invitation') {
    header('Content-Type: text/html');
    echo '<html><body>Just a plain article page, nothing addressed to a reader in particular.</body></html>';
    exit;
}
if ($path === '/unreachable') {
    http_response_code(404);
    exit;
}
if ($path !== null && $path !== '/') {
    header('Content-Type: text/html');
    echo '<html><body>We are actively looking for a partner for this -- please contact us or get in touch to discuss working together.</body></html>';
    exit;
}

http_response_code(404);
header('Content-Type: application/json');
echo json_encode(['error' => ['message' => 'Unknown fixture route.']]);
