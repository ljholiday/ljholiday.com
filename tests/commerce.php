<?php

declare(strict_types=1);

/**
 * Exercises Phase 2 commerce against the real ljholiday database and a loopback Stripe
 * Checkout fixture (no network access, no real Stripe account). Covers: Checkout Session
 * creation, immediate post-redirect confirmation, signed webhook fulfillment, a refund
 * reversal, protected download delivery, and checkout rate limiting. Test-tagged rows are
 * removed again; nothing here touches the shelfpress product or real credentials.
 */

$fixtureDir = sys_get_temp_dir() . '/ljholiday-commerce-test-' . bin2hex(random_bytes(8));
mkdir($fixtureDir);
file_put_contents($fixtureDir . '/amount_cents', '500');
file_put_contents($fixtureDir . '/currency', 'usd');

$port = null;
for ($attempt = 0; $attempt < 20 && $port === null; $attempt++) {
    $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($socket !== false) {
        $name = stream_socket_get_name($socket, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($socket);
    }
}
if ($port === null) {
    fwrite(STDERR, "Could not find a free loopback port for the Stripe fixture.\n");
    exit(1);
}

$fixtureProcess = proc_open(
    ['php', '-S', "127.0.0.1:{$port}", '-t', __DIR__ . '/fixtures', __DIR__ . '/fixtures/stripe-server.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    null,
    ['LJHOLIDAY_FIXTURE_DIR' => $fixtureDir],
);
if (!is_resource($fixtureProcess)) {
    fwrite(STDERR, "Could not start the Stripe fixture server.\n");
    exit(1);
}

$deadline = microtime(true) + 5;
while (microtime(true) < $deadline && !@fsockopen('127.0.0.1', $port)) {
    usleep(50_000);
}

$_ENV['CHECKOUT_ENABLED'] = 'true';
$_ENV['STRIPE_SECRET_KEY'] = 'sk_test_fixture';
$_ENV['STRIPE_WEBHOOK_SECRET'] = 'whsec_fixture';
$_ENV['STRIPE_MOCK_URL'] = "http://127.0.0.1:{$port}";

use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\BusinessRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\App\Business\ReferralRepository;
use LjHoliday\App\Commerce\CheckoutService;
use LjHoliday\App\Commerce\FulfillmentService;
use LjHoliday\App\Commerce\OrderRepository;
use LjHoliday\App\Controller\OrderController;
use LjHoliday\App\Controller\StripeWebhookController;
use LjHoliday\Framework\Http\Request;

$app = require dirname(__DIR__) . '/bootstrap/app.php';
require __DIR__ . '/support.php';
refuseInProduction($app);
$pdo = $app->container()->get(PDO::class);

$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        $failures[] = $message;
    }
};

$slug = 'test-phase2-digital';
$downloadFile = dirname(__DIR__) . '/storage/products/test-phase2-widget.txt';
$downloadContents = "LJHoliday Phase 2 fixture download.\n";

// Only database/file state is cleaned both before (in case a prior run was interrupted) and
// after. The fixture process and its directory belong solely to this run and are torn down
// once, at the very end -- never before the test has used them.
$createdReferralIds = [];
$cleanupData = static function () use ($pdo, $slug, $downloadFile, &$createdReferralIds): void {
    $productId = $pdo->prepare('SELECT id FROM products WHERE slug = ?');
    $productId->execute([$slug]);
    $id = $productId->fetchColumn();
    if ($id !== false) {
        $pdo->prepare(
            'DELETE FROM referral_conversions WHERE ledger_entry_id IN
             (SELECT id FROM ledger_entries WHERE product_id = ?)',
        )->execute([$id]);
        foreach ($createdReferralIds as $referralId) {
            $pdo->prepare('DELETE FROM referrals WHERE id = ?')->execute([$referralId]);
        }
        $createdReferralIds = [];
        // FulfillmentService::fulfillFromSession() marks requiresOwnerAttention: true on
        // whichever order happens to be the first the ledger has ever recorded revenue for --
        // genuinely true every run in an environment with no real revenue history yet, so this
        // test's own fixture order triggers it deterministically, not as a rare edge case.
        // Matched by the exact order id(s) this test's own product owns, queried before those
        // orders are deleted below, never by when the notification happened to be created.
        $pdo->prepare(
            "DELETE FROM tasks WHERE task_type = 'owner_notification.immediate'
             AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.subject_type')) = 'order'
             AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.subject_id')) IN (SELECT CAST(id AS CHAR) FROM orders WHERE product_id = ?)",
        )->execute([$id]);
        $pdo->prepare(
            "DELETE FROM activity_log WHERE subject_type = 'order'
             AND subject_id IN (SELECT CAST(id AS CHAR) FROM orders WHERE product_id = ?)",
        )->execute([$id]);
        $pdo->prepare('DELETE r FROM order_reversals r JOIN orders o ON o.id = r.order_id WHERE o.product_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM orders WHERE product_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM ledger_entries WHERE product_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$id]);
    }
    $pdo->prepare('DELETE FROM checkout_rate_limits WHERE hour_start = ?')->execute([gmdate('Y-m-d H:00:00')]);

    if (is_file($downloadFile)) {
        unlink($downloadFile);
    }
};
$cleanup = static function () use ($cleanupData, $fixtureProcess, $fixtureDir): void {
    $cleanupData();
    if (is_resource($fixtureProcess)) {
        proc_terminate($fixtureProcess);
        proc_close($fixtureProcess);
    }
    array_map('unlink', glob($fixtureDir . '/*') ?: []);
    @rmdir($fixtureDir);
};

$cleanupData();

try {
    @mkdir(dirname($downloadFile), 0775, true);
    file_put_contents($downloadFile, $downloadContents);

    $products = new ProductRepository($pdo);
    $products->create($slug, 'Test Digital Widget', 'digital', [
        'stripe_price_id' => 'price_fixture',
        'amount_cents' => 500,
        'currency' => 'usd',
        'download_path' => 'test-phase2-widget.txt',
    ]);
    $products->publish($slug);
    $product = $products->find($slug);

    $orders = new OrderRepository($pdo);
    $checkout = $app->container()->get(CheckoutService::class);
    $fulfillment = $app->container()->get(FulfillmentService::class);
    $ledger = new LedgerRepository($pdo);

    // --- Checkout Session creation ---
    $checkoutUrl = $checkout->create($product, '127.0.0.1');
    $check(str_starts_with($checkoutUrl, "http://127.0.0.1:{$port}/fixture-checkout/cs_test_ljholiday"), 'checkout creates a Session on the configured Stripe price and returns its URL');

    $orderAQuery = $pdo->prepare('SELECT * FROM orders WHERE product_id = ? ORDER BY id DESC LIMIT 1');
    $orderAQuery->execute([$product['id']]);
    $orderA = $orderAQuery->fetch();
    $check($orderA !== false && $orderA['product_id'] === $product['id'], 'the order is attributed to the product being purchased');

    // --- Immediate post-redirect confirmation (buyer lands on the success_url) ---
    touch($fixtureDir . '/' . $orderA['session_id'] . '.paid');
    $status = $fulfillment->fulfillFromSession($orderA['session_id']);
    $check($status === 'paid', 'fulfilling a completed session returns "paid"');
    $again = $fulfillment->fulfillFromSession($orderA['session_id']);
    $check($again === 'paid', 'fulfilling an already-paid session is still "paid", not an error');

    $revenueRows = $pdo->prepare('SELECT COUNT(*) FROM ledger_entries WHERE product_id = ? AND entry_type = ?');
    $revenueRows->execute([$product['id'], 'revenue']);
    $check((int) $revenueRows->fetchColumn() === 1, 'replaying fulfillment does not record revenue twice');

    // --- Protected download ---
    $orderController = $app->container()->get(OrderController::class);
    $orderA = $orders->find((int) $orderA['id']);
    $download = $orderController->download(new Request('GET', "/orders/{$orderA['access_key']}/download"), $orderA['access_key']);
    $check($download->status() === 200 && $download->body() === $downloadContents, 'a paid order can download its product file');
    $check(str_contains($download->headers()['Content-Disposition'] ?? '', 'test-phase2-widget.txt'), 'the download is served as an attachment');
    $check(str_starts_with($download->headers()['Content-Type'] ?? '', 'text/plain'), 'a product with no artifact_format recorded (every product created before the generator registry existed) still serves the correct, real markdown.text content type');

    // --- Signed webhook fulfillment, for a second order ---
    $checkout->create($product, '127.0.0.1');
    $orderBQuery = $pdo->prepare('SELECT * FROM orders WHERE product_id = ? ORDER BY id DESC LIMIT 1');
    $orderBQuery->execute([$product['id']]);
    $orderB = $orderBQuery->fetch();
    touch($fixtureDir . '/' . $orderB['session_id'] . '.paid');

    $webhook = $app->container()->get(StripeWebhookController::class);
    $post = static function (array $event) use ($webhook): \LjHoliday\Framework\Http\Response {
        $payload = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", 'whsec_fixture');

        return $webhook->handle(new Request('POST', '/stripe/webhook', [], [], ['stripe-signature' => "t={$timestamp},v1={$signature}"], $payload));
    };

    $response = $post(['id' => 'evt_1', 'type' => 'checkout.session.completed', 'data' => ['object' => ['id' => $orderB['session_id']]]]);
    $check($response->status() === 204, 'a validly signed Checkout webhook is accepted');
    $orderB = $orders->find((int) $orderB['id']);
    $check($orderB['paid_at'] !== null, 'the webhook fulfilled the order');

    // --- Another application's Checkout Session on the same shared Stripe merchant account is
    // skipped silently, never treated as an error, so Stripe never retries it and no owner
    // attention is raised for something that is expected to happen regularly ---
    $attentionBefore = count($app->container()->get(ActivityLog::class)->pendingOwnerAttention());
    $foreignResponse = $post(['id' => 'evt_foreign', 'type' => 'checkout.session.completed', 'data' => ['object' => ['id' => 'cs_test_foreignabc123']]]);
    $check($foreignResponse->status() === 204, 'another application\'s Checkout Session event is accepted, not retried');
    $attentionAfter = count($app->container()->get(ActivityLog::class)->pendingOwnerAttention());
    $check($attentionAfter === $attentionBefore, 'skipping another application\'s event never raises owner attention');

    // --- Invalid signature is rejected ---
    $tamperedResponse = $webhook->handle(new Request('POST', '/stripe/webhook', [], [], ['stripe-signature' => 't=1,v1=not-a-real-signature'], '{}'));
    $check($tamperedResponse->status() === 400, 'an invalid webhook signature is rejected');

    // --- Refund reverses the first order's revenue ---
    $refundEvent = ['id' => 'evt_2', 'type' => 'charge.refunded', 'data' => ['object' => ['payment_intent' => $orderA['payment_intent']]]];
    $check($post($refundEvent)->status() === 204, 'a refund webhook is accepted');
    $check($post($refundEvent)->status() === 204, 'replaying the same refund webhook is still accepted');

    $expenseRows = $pdo->prepare('SELECT COUNT(*) FROM ledger_entries WHERE product_id = ? AND entry_type = ?');
    $expenseRows->execute([$product['id'], 'expense']);
    $check((int) $expenseRows->fetchColumn() === 1, 'a replayed refund webhook records the reversal only once');

    $afterRefund = $orders->findByAccessKey($orderA['access_key']);
    $check($afterRefund['reversal_reason'] === 'refunded', 'the order shows its reversal reason');
    $blockedDownload = $orderController->download(new Request('GET', "/orders/{$afterRefund['access_key']}/download"), $afterRefund['access_key']);
    $check($blockedDownload->status() === 404, 'a refunded order can no longer be downloaded');

    $totals = $ledger->totalsByProduct();
    $row = current(array_filter($totals, static fn (array $r) => $r['slug'] === $slug));
    $check($row !== false && $row['revenue_cents'] === 1000 && $row['expense_cents'] === 500 && $row['net_cents'] === 500, 'net revenue correctly nets the refunded order against the two sales');

    // --- Phase 12f: an ljref attribution token rides through LJHoliday's own checkout to the
    // same ledger entry, and is attributed to the referral that generated it ---
    $businesses = $app->container()->get(BusinessRepository::class);
    $referralsRepo = $app->container()->get(ReferralRepository::class);
    $ljholidayBusiness = $businesses->findBySlug('ljholiday');
    $referral = $referralsRepo->create((int) $ljholidayBusiness['id'], null, null, null, '/' . $slug);
    $createdReferralIds[] = $referral['id'];

    $checkout->create($product, '127.0.0.1', $referral['token']);
    $orderCQuery = $pdo->prepare('SELECT * FROM orders WHERE product_id = ? ORDER BY id DESC LIMIT 1');
    $orderCQuery->execute([$product['id']]);
    $orderC = $orderCQuery->fetch();
    touch($fixtureDir . '/' . $orderC['session_id'] . '.paid');
    $fulfillment->fulfillFromSession($orderC['session_id']);
    $attributedLedgerRow = $pdo->prepare('SELECT id FROM ledger_entries WHERE product_id = ? ORDER BY id DESC LIMIT 1');
    $attributedLedgerRow->execute([$product['id']]);
    $attributedLedgerEntryId = (int) $attributedLedgerRow->fetchColumn();
    $conversionRow = $pdo->prepare('SELECT * FROM referral_conversions WHERE referral_id = ? AND ledger_entry_id = ?');
    $conversionRow->execute([$referral['id'], $attributedLedgerEntryId]);
    $check($conversionRow->fetch() !== false, 'a checkout carrying a valid ljref token is attributed to that referral on fulfillment');

    // A referral token created for a different business (Shelfpress, not LJHoliday itself) is never attributed here.
    $shelfpressBusiness = $businesses->findBySlug('shelfpress');
    $wrongBusinessReferral = $referralsRepo->create((int) $shelfpressBusiness['id'], null, null, null, '/');
    $createdReferralIds[] = $wrongBusinessReferral['id'];
    $checkout->create($product, '127.0.0.1', $wrongBusinessReferral['token']);
    $orderDQuery = $pdo->prepare('SELECT * FROM orders WHERE product_id = ? ORDER BY id DESC LIMIT 1');
    $orderDQuery->execute([$product['id']]);
    $orderD = $orderDQuery->fetch();
    touch($fixtureDir . '/' . $orderD['session_id'] . '.paid');
    $fulfillment->fulfillFromSession($orderD['session_id']);
    $crossBusinessConversions = $pdo->prepare('SELECT COUNT(*) FROM referral_conversions WHERE referral_id = ?');
    $crossBusinessConversions->execute([$wrongBusinessReferral['id']]);
    $check((int) $crossBusinessConversions->fetchColumn() === 0, 'a referral token created for a different business is never attributed to an LJHoliday sale');

    // --- Checkout rate limiting ---
    $limited = false;
    for ($i = 0; $i < 25; $i++) {
        try {
            $checkout->create($product, '127.0.0.1');
        } catch (DomainException) {
            $limited = true;

            break;
        }
    }
    $check($limited, 'checkout is rate-limited per remote address');
} finally {
    $cleanup();
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Commerce tests passed.\n");
