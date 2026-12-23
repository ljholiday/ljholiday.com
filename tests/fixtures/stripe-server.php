<?php
/** Loopback Stripe Checkout fixture for commerce tests. Never used outside tests/commerce.php. */
declare(strict_types=1);

$directory = getenv('LJHOLIDAY_FIXTURE_DIR');
if (!$directory || !is_dir($directory) || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') {
    http_response_code(403);
    exit;
}

header('Content-Type: application/json');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];

if ($path === '/v1/checkout/sessions' && $method === 'POST') {
    $orderId = $_POST['metadata']['ljholiday_order_id'] ?? '';
    $price = $_POST['line_items'][0]['price'] ?? '';
    if (!ctype_digit((string) $orderId) || $price === ''
        || ($_POST['line_items'][0]['quantity'] ?? '') !== '1'
        || ($_POST['mode'] ?? '') !== 'payment'
        || !str_contains($_POST['success_url'] ?? '', '{CHECKOUT_SESSION_ID}')) {
        http_response_code(400);
        echo json_encode(['error' => ['message' => 'Unexpected Checkout parameters.']]);
        exit;
    }

    $id = 'cs_test_ljholiday' . $orderId;
    $host = 'http://' . $_SERVER['HTTP_HOST'];
    $amount = (int) (file_get_contents($directory . '/amount_cents') ?: '500');
    $currency = (string) (file_get_contents($directory . '/currency') ?: 'usd');
    $data = [
        'id' => $id, 'object' => 'checkout.session', 'livemode' => false,
        'mode' => 'payment', 'status' => 'open', 'payment_status' => 'unpaid',
        'currency' => $currency, 'amount_subtotal' => $amount, 'amount_total' => $amount,
        'metadata' => ['ljholiday_order_id' => $orderId, 'ljh_ref' => $_POST['metadata']['ljh_ref'] ?? ''],
        'url' => $host . '/fixture-checkout/' . $id,
        'success_url' => str_replace('{CHECKOUT_SESSION_ID}', $id, $_POST['success_url']),
        'payment_intent' => 'pi_fixture' . $orderId,
        'customer_details' => ['email' => 'buyer@example.test'],
        'line_items' => ['object' => 'list', 'has_more' => false, 'data' => [
            ['object' => 'item', 'quantity' => 1, 'price' => ['object' => 'price', 'id' => $price]],
        ]],
    ];
    file_put_contents($directory . '/' . $id . '.json', json_encode($data, JSON_THROW_ON_ERROR), LOCK_EX);
    echo json_encode($data);
    exit;
}

if ($method === 'GET' && preg_match('~^/v1/checkout/sessions/(cs_test_ljholiday[0-9]+)$~D', $path, $match)) {
    $record = $directory . '/' . $match[1] . '.json';
    if (is_file($record) && ($_GET['expand'] ?? []) === ['line_items']) {
        $data = json_decode((string) file_get_contents($record), true, flags: JSON_THROW_ON_ERROR);
        // The buyer has "paid" once this fixture file is marked; before that the session is still open.
        if (is_file($directory . '/' . $match[1] . '.paid')) {
            $data['status'] = 'complete';
            $data['payment_status'] = 'paid';
        }
        echo json_encode($data);
        exit;
    }
}

// Stands in for another application's Checkout Session on the same shared Stripe merchant
// account (Shelfpress, say): same event shape, but no ljholiday_order_id metadata at all, for
// tests/commerce.php's "LJHoliday only processes its own transactions" coverage.
if ($method === 'GET' && preg_match('~^/v1/checkout/sessions/(cs_test_foreign[a-z0-9]+)$~D', $path, $match)
    && ($_GET['expand'] ?? []) === ['line_items']) {
    echo json_encode([
        'id' => $match[1], 'object' => 'checkout.session', 'livemode' => false,
        'mode' => 'payment', 'status' => 'complete', 'payment_status' => 'paid',
        'currency' => 'usd', 'amount_subtotal' => 500, 'amount_total' => 500,
        'metadata' => [],
        'customer_details' => ['email' => 'buyer@example.test'],
        'line_items' => ['object' => 'list', 'has_more' => false, 'data' => []],
    ]);
    exit;
}

// Stands in for Stripe's own PaymentIntents search/retrieve, for tests/shelfpress.php. Fixture
// payment intents are written directly as pi_*.json files, simulating transactions Shelfpress
// already created in Stripe -- LJHoliday only ever reads them, never creates them.
if ($path === '/v1/payment_intents/search' && $method === 'GET') {
    $query = (string) ($_GET['query'] ?? '');
    preg_match('/created>(\d+)/', $query, $createdMatch);
    $since = isset($createdMatch[1]) ? (int) $createdMatch[1] : 0;
    // Each reconciliation service (Shelfpress, Provenance Disclosure, ...) searches for its own
    // metadata['store_product'] value; extracted here rather than hardcoded to one business, so
    // this fixture serves every one of them identically.
    preg_match("/metadata\['store_product'\]:'([^']*)'/", $query, $productMatch);
    $wantedProduct = $productMatch[1] ?? '';

    $data = [];
    foreach (glob($directory . '/pi_*.json') ?: [] as $file) {
        $intent = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $matchesProduct = $wantedProduct !== '' && ($intent['metadata']['store_product'] ?? '') === $wantedProduct;
        if ($matchesProduct && $intent['status'] === 'succeeded' && $intent['created'] > $since) {
            $data[] = $intent;
        }
    }
    echo json_encode(['object' => 'search_result', 'data' => $data, 'has_more' => false, 'next_page' => null]);
    exit;
}

if ($method === 'GET' && preg_match('~^/v1/payment_intents/(pi_[a-zA-Z0-9_]+)$~D', $path, $match)) {
    $record = $directory . '/' . $match[1] . '.json';
    if (is_file($record)) {
        echo file_get_contents($record);
        exit;
    }
}

// Bare list endpoints, for bin/console stripe:verify (tests/stripe_verify.php) to exercise
// read access to each resource with a plain limit=1 call, independent of every other route
// above that simulates a specific real scenario. deny_<resource>.flag, if present, makes that
// one resource's list call look exactly like a restricted key lacking that permission, so the
// command's own "FAIL ... (permission denied)" branch can be exercised, not just its "ok" one.
foreach ([
    'products' => '/v1/products',
    'prices' => '/v1/prices',
    'checkout/sessions' => '/v1/checkout/sessions',
    'payment_intents' => '/v1/payment_intents',
    'charges' => '/v1/charges',
    'balance_transactions' => '/v1/balance_transactions',
] as $flagName => $listPath) {
    if ($method === 'GET' && $path === $listPath && !isset($_GET['lookup_keys']) && !isset($_GET['query'])) {
        if (is_file($directory . '/deny_' . str_replace('/', '_', $flagName) . '.flag')) {
            http_response_code(403);
            echo json_encode(['error' => ['type' => 'invalid_request_error', 'code' => 'permission_denied', 'message' => "This API key does not have permission to perform this list operation on resource: {$flagName}."]]);
            exit;
        }
        echo json_encode(['object' => 'list', 'data' => [], 'has_more' => false]);
        exit;
    }
}

// Balance has no list endpoint -- a single retrieve, for bin/console stripe:verify and
// AdminDashboardController::stripeBalance() (tests/admin_dashboard.php) to exercise the same
// way the list endpoints above are exercised.
if ($method === 'GET' && $path === '/v1/balance') {
    if (is_file($directory . '/deny_balance.flag')) {
        http_response_code(403);
        echo json_encode(['error' => ['type' => 'invalid_request_error', 'code' => 'permission_denied', 'message' => 'This API key does not have permission to perform this request on resource: balance.']]);
        exit;
    }
    echo json_encode(['object' => 'balance', 'available' => [['amount' => 0, 'currency' => 'usd']], 'pending' => [['amount' => 0, 'currency' => 'usd']]]);
    exit;
}

// Stands in for Stripe's own Products/Prices API, for StripeProductService's test-mode
// provisioning (tests/commerce.php, tests/e2e.php). Each object is stored as a file keyed by
// its own id, exactly like the Checkout/PaymentIntent fixtures above.
if ($path === '/v1/products' && $method === 'POST') {
    $id = 'prod_test_' . bin2hex(random_bytes(8));
    $data = [
        'id' => $id, 'object' => 'product', 'active' => true,
        'name' => (string) ($_POST['name'] ?? ''),
        'metadata' => is_array($_POST['metadata'] ?? null) ? $_POST['metadata'] : [],
    ];
    file_put_contents($directory . '/' . $id . '.json', json_encode($data, JSON_THROW_ON_ERROR), LOCK_EX);
    echo json_encode($data);
    exit;
}

if ($path === '/v1/products/search' && $method === 'GET') {
    $query = (string) ($_GET['query'] ?? '');
    preg_match("/metadata\['ljholiday_slug'\]:'([^']*)'/", $query, $slugMatch);
    $slug = $slugMatch[1] ?? '';

    $data = [];
    foreach (glob($directory . '/prod_test_*.json') ?: [] as $file) {
        $product = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        if (($product['metadata']['ljholiday_slug'] ?? '') === $slug && ($product['active'] ?? false)) {
            $data[] = $product;
        }
    }
    echo json_encode(['object' => 'search_result', 'data' => $data, 'has_more' => false, 'next_page' => null]);
    exit;
}

if ($path === '/v1/prices' && $method === 'POST') {
    $id = 'price_test_' . bin2hex(random_bytes(8));
    $data = [
        'id' => $id, 'object' => 'price', 'active' => true,
        'product' => (string) ($_POST['product'] ?? ''),
        'unit_amount' => (int) ($_POST['unit_amount'] ?? 0),
        'currency' => strtolower((string) ($_POST['currency'] ?? 'usd')),
        'lookup_key' => (string) ($_POST['lookup_key'] ?? ''),
        'metadata' => is_array($_POST['metadata'] ?? null) ? $_POST['metadata'] : [],
    ];
    file_put_contents($directory . '/' . $id . '.json', json_encode($data, JSON_THROW_ON_ERROR), LOCK_EX);
    echo json_encode($data);
    exit;
}

if ($path === '/v1/prices' && $method === 'GET') {
    $lookupKeys = $_GET['lookup_keys'] ?? [];
    $wantActive = ($_GET['active'] ?? '') === 'true';

    $data = [];
    foreach (glob($directory . '/price_test_*.json') ?: [] as $file) {
        $price = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        if (in_array($price['lookup_key'] ?? '', $lookupKeys, true) && (!$wantActive || ($price['active'] ?? false))) {
            $data[] = $price;
        }
    }
    echo json_encode(['object' => 'list', 'data' => $data, 'has_more' => false]);
    exit;
}

if ($method === 'POST' && preg_match('~^/v1/prices/(price_test_[a-f0-9]+)$~D', $path, $match)) {
    $record = $directory . '/' . $match[1] . '.json';
    if (is_file($record)) {
        $price = json_decode((string) file_get_contents($record), true, flags: JSON_THROW_ON_ERROR);
        if (isset($_POST['active'])) {
            $price['active'] = filter_var($_POST['active'], FILTER_VALIDATE_BOOL);
        }
        file_put_contents($record, json_encode($price, JSON_THROW_ON_ERROR), LOCK_EX);
        echo json_encode($price);
        exit;
    }
}

http_response_code(404);
echo json_encode(['error' => ['message' => 'Unknown fixture route.']]);
