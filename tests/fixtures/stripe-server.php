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
        'metadata' => ['ljholiday_order_id' => $orderId],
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

http_response_code(404);
echo json_encode(['error' => ['message' => 'Unknown fixture route.']]);
