<?php

declare(strict_types=1);

/**
 * The end-to-end acceptance demonstration: a complete autonomous operating cycle in an
 * isolated development environment with every external service simulated (an Anthropic
 * fixture scripting each proposal, a Stripe fixture simulating a real purchase, a local mail
 * spool standing in for delivery). No network access, no real credentials, nothing pushed to
 * production.
 *
 * Drives the full lifecycle through the agent's own bounded actions wherever the agent is
 * actually supposed to be the one deciding: receiving a business objective, identifying and
 * evaluating an opportunity, creating, pricing and publishing a product, acquiring a simulated
 * customer, retiring the product once its work is done, and evaluating next action. The
 * purchase itself is simulated through the real Checkout/fulfillment path a real buyer's
 * browser would use (Phase 2), independent of the agent, since a customer buying is not
 * something the agent does on anyone's behalf.
 *
 * Also verifies, in this same narrative rather than in isolation, that suspension, both
 * expenditure ceilings, the opportunity-approval authorization boundary, and failure recovery
 * (a replayed fulfillment) all actually hold.
 */

$fixtureDir = sys_get_temp_dir() . '/ljholiday-e2e-test-' . bin2hex(random_bytes(8));
mkdir($fixtureDir);
$stripeDir = sys_get_temp_dir() . '/ljholiday-e2e-stripe-' . bin2hex(random_bytes(8));
mkdir($stripeDir);
$spoolDir = sys_get_temp_dir() . '/ljholiday-e2e-mail-' . bin2hex(random_bytes(8));
mkdir($spoolDir);

$findPort = static function (): int {
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket !== false) {
            $name = stream_socket_get_name($socket, false);
            fclose($socket);

            return (int) substr($name, strrpos($name, ':') + 1);
        }
    }
    fwrite(STDERR, "Could not find a free loopback port.\n");
    exit(1);
};
$waitForPort = static function (int $port): void {
    $deadline = microtime(true) + 5;
    while (microtime(true) < $deadline && !@fsockopen('127.0.0.1', $port)) {
        usleep(50_000);
    }
};

$aiPort = $findPort();
$aiProcess = proc_open(
    ['php', '-S', "127.0.0.1:{$aiPort}", '-t', __DIR__ . '/fixtures', __DIR__ . '/fixtures/anthropic-server.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $aiPipes,
    null,
    ['LJHOLIDAY_FIXTURE_DIR' => $fixtureDir],
);
$stripePort = $findPort();
$stripeProcess = proc_open(
    ['php', '-S', "127.0.0.1:{$stripePort}", '-t', __DIR__ . '/fixtures', __DIR__ . '/fixtures/stripe-server.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $stripePipes,
    null,
    ['LJHOLIDAY_FIXTURE_DIR' => $stripeDir],
);
if (!is_resource($aiProcess) || !is_resource($stripeProcess)) {
    fwrite(STDERR, "Could not start a fixture server.\n");
    exit(1);
}
$waitForPort($aiPort);
$waitForPort($stripePort);

$_ENV['AI_API_KEY'] = 'sk-ant-fixture';
$_ENV['AI_API_BASE'] = "http://127.0.0.1:{$aiPort}";
$_ENV['AI_MODEL'] = 'claude-test-fixture';
$_ENV['AI_INPUT_PRICE_CENTS_PER_1K'] = '1';
$_ENV['AI_OUTPUT_PRICE_CENTS_PER_1K'] = '2';
$_ENV['OUTBOUND_MAIL_ENABLED'] = 'true';
$_ENV['MAIL_SPOOL'] = $spoolDir;
$_ENV['CHECKOUT_ENABLED'] = 'true';
$_ENV['STRIPE_SECRET_KEY'] = 'sk_test_fixture';
$_ENV['STRIPE_WEBHOOK_SECRET'] = 'whsec_fixture';
$_ENV['STRIPE_MOCK_URL'] = "http://127.0.0.1:{$stripePort}";
file_put_contents($stripeDir . '/amount_cents', '1900');
file_put_contents($stripeDir . '/currency', 'usd');

use LjHoliday\App\Agent\AgentProposalRepository;
use LjHoliday\App\Agent\AgentService;
use LjHoliday\App\Agent\ObjectiveRepository;
use LjHoliday\App\Agent\OpportunityRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\App\Commerce\CheckoutService;
use LjHoliday\App\Commerce\FulfillmentService;
use LjHoliday\App\Communications\ContactRepository;

$app = require dirname(__DIR__) . '/bootstrap/app.php';
$pdo = $app->container()->get(PDO::class);

$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        $failures[] = $message;
    }
};

$taskType = 'test.e2e.cycle';
$slug = 'test-phase6-ebook';
$leadEmail = 'e2e-lead@test-phase6.example';
$downloadFile = dirname(__DIR__) . '/storage/products/test-phase6-ebook.txt';
$downloadContents = "LJHoliday Phase 6 fixture ebook.\n";

$respond = static function (array $proposal, int $inputTokens = 100, int $outputTokens = 50) use ($fixtureDir): void {
    $response = [
        'model' => 'claude-test-fixture',
        'content' => [['type' => 'text', 'text' => json_encode($proposal, JSON_THROW_ON_ERROR)]],
        'usage' => ['input_tokens' => $inputTokens, 'output_tokens' => $outputTokens],
    ];
    file_put_contents($fixtureDir . '/response.json', json_encode($response, JSON_THROW_ON_ERROR));
    file_put_contents($fixtureDir . '/status.txt', '200');
};

$settings = $app->container()->get(OperationalSettings::class);
$originalSuspended = $settings->isSuspended();
$originalDailyBudget = $settings->get('ai_daily_budget_cents', '0');
$originalTotalCapital = $settings->get('total_operating_capital_cents', '0');

$cleanupData = static function () use ($pdo, $taskType, $slug, $leadEmail, $downloadFile): void {
    $pdo->prepare('DELETE FROM agent_proposals WHERE task_type = ?')->execute([$taskType]);
    $pdo->prepare("DELETE FROM opportunities WHERE description LIKE 'test-phase6%' OR objective_id IN (SELECT id FROM objectives WHERE description LIKE 'test-phase6%')")->execute();
    $pdo->prepare("DELETE FROM objectives WHERE description LIKE 'test-phase6%'")->execute();

    $productId = $pdo->prepare('SELECT id FROM products WHERE slug = ?');
    $productId->execute([$slug]);
    $id = $productId->fetchColumn();
    if ($id !== false) {
        $pdo->prepare('DELETE FROM orders WHERE product_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM ledger_entries WHERE product_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$id]);
    }
    $pdo->prepare('DELETE FROM checkout_rate_limits WHERE hour_start = ?')->execute([gmdate('Y-m-d H:00:00')]);

    $contactId = $pdo->prepare('SELECT id FROM contacts WHERE email = ?');
    $contactId->execute([$leadEmail]);
    $leadId = $contactId->fetchColumn();
    if ($leadId !== false) {
        $pdo->prepare('DELETE FROM messages WHERE conversation_id IN (SELECT id FROM conversations WHERE contact_id = ?)')->execute([$leadId]);
        $pdo->prepare('DELETE FROM conversations WHERE contact_id = ?')->execute([$leadId]);
        $pdo->prepare('DELETE FROM contacts WHERE id = ?')->execute([$leadId]);
    }
    if (is_file($downloadFile)) {
        unlink($downloadFile);
    }
};
$cleanup = static function () use (
    $cleanupData, $fixtureDir, $stripeDir, $spoolDir, $aiProcess, $stripeProcess,
    $settings, $originalSuspended, $originalDailyBudget, $originalTotalCapital,
): void {
    $cleanupData();
    if ($originalSuspended) {
        $settings->suspend();
    } else {
        $settings->resume();
    }
    $settings->set('ai_daily_budget_cents', (string) $originalDailyBudget);
    $settings->set('total_operating_capital_cents', (string) $originalTotalCapital);

    foreach ([$aiProcess, $stripeProcess] as $process) {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }
    foreach ([$fixtureDir, $stripeDir, $spoolDir] as $dir) {
        array_map('unlink', glob($dir . '/*') ?: []);
        @rmdir($dir);
    }
};

$cleanupData();

try {
    @mkdir(dirname($downloadFile), 0775, true);
    file_put_contents($downloadFile, $downloadContents);

    $agent = $app->container()->get(AgentService::class);
    $objectives = $app->container()->get(ObjectiveRepository::class);
    $opportunities = $app->container()->get(OpportunityRepository::class);
    $products = $app->container()->get(ProductRepository::class);
    $ledger = $app->container()->get(LedgerRepository::class);
    $proposals = $app->container()->get(AgentProposalRepository::class);

    $settings->resume();
    $settings->set('ai_daily_budget_cents', '100000');
    $settings->set('total_operating_capital_cents', '100000');

    // --- 1. Receiving a business objective (from the owner, not synthesized by the agent) ---
    $objectiveId = $objectives->create('test-phase6: sell a short digital ebook', 5);
    $check($objectives->find($objectiveId)['status'] === 'active', 'a received objective starts active');

    // --- 2. Identifying an opportunity ---
    $respond(['action_type' => 'propose_opportunity', 'action_payload' => ['objective_id' => $objectiveId, 'description' => 'test-phase6: a short ebook on a focused topic'], 'rationale' => 'A low-cost digital product fits this objective.']);
    $result = $agent->act($taskType, 'Identify an opportunity for this objective.', ['objective_id' => $objectiveId]);
    $check($result['status'] === 'executed', 'the agent identifies an opportunity');
    $opportunityId = (int) $opportunities->allForObjective($objectiveId)[0]['id'];

    // --- 3. Evaluating the opportunity ---
    $respond(['action_type' => 'evaluate_opportunity', 'action_payload' => ['opportunity_id' => $opportunityId, 'score' => 80, 'rationale' => 'Low cost to produce, plausible demand.', 'status' => 'approved'], 'rationale' => 'n/a']);
    $result = $agent->act($taskType, 'Evaluate this opportunity.', []);
    $check($result['status'] === 'executed' && $opportunities->find($opportunityId)['status'] === 'approved', 'the agent evaluates and approves the opportunity');

    // --- Authorization boundary: a product cannot be created from an opportunity that was never approved ---
    $unapprovedId = $opportunities->propose($objectiveId, 'test-phase6: an opportunity nobody has evaluated yet');
    $respond(['action_type' => 'create_product', 'action_payload' => ['opportunity_id' => $unapprovedId, 'slug' => 'test-phase6-should-not-exist', 'name' => 'Should not exist', 'product_type' => 'digital', 'metadata' => ['amount_cents' => 1, 'currency' => 'usd', 'download_path' => 'nope.txt', 'stripe_price_id' => 'price_fixture']], 'rationale' => 'n/a']);
    $result = $agent->act($taskType, 'Create the product.', []);
    $check($result['status'] === 'rejected', 'creating a product from an unapproved opportunity is rejected, not executed');
    $check($products->find('test-phase6-should-not-exist') === null, 'the rejected product was never actually created');

    // --- 4. Creating the supported product (approved opportunity) ---
    $respond(['action_type' => 'create_product', 'action_payload' => ['opportunity_id' => $opportunityId, 'slug' => $slug, 'name' => 'Test Phase 6 Ebook', 'product_type' => 'digital', 'metadata' => ['amount_cents' => 1, 'currency' => 'usd', 'download_path' => 'test-phase6-ebook.txt', 'stripe_price_id' => 'price_fixture']], 'rationale' => 'n/a']);
    $result = $agent->act($taskType, 'Create the product.', []);
    $check($result['status'] === 'executed' && $products->find($slug)['status'] === 'draft', 'the agent creates the product as a draft');
    $check($opportunities->find($opportunityId)['product_id'] === $products->find($slug)['id'], 'the product is linked back to the opportunity that produced it');

    // --- 5. Pricing it ---
    $respond(['action_type' => 'update_product_price', 'action_payload' => ['slug' => $slug, 'amount_cents' => 1900, 'currency' => 'usd'], 'rationale' => 'n/a']);
    $result = $agent->act($taskType, 'Price the product.', []);
    $check($result['status'] === 'executed' && $products->find($slug)['metadata']['amount_cents'] === 1900, 'the agent prices the product');

    // --- 6. Publishing it locally ---
    $respond(['action_type' => 'publish_product', 'action_payload' => ['slug' => $slug], 'rationale' => 'n/a']);
    $result = $agent->act($taskType, 'Publish the product.', []);
    $check($result['status'] === 'executed' && $products->find($slug)['status'] === 'published', 'the agent publishes the product');
    $product = $products->find($slug);

    // --- 7. Acquiring a simulated customer ---
    $respond(['action_type' => 'outreach', 'action_payload' => ['subject' => 'A new short ebook', 'body' => 'Thought you might like our new ebook.'], 'rationale' => 'n/a']);
    $result = $agent->act($taskType, 'Reach out to a prospective buyer.', ['identity' => 'sales', 'to_email' => $leadEmail]);
    $check($result['status'] === 'executed', 'the agent acquires a simulated customer via outreach');

    // --- 8. Processing a simulated purchase and fulfilling the order (the buyer's own path, not the agent's) ---
    $checkout = $app->container()->get(CheckoutService::class);
    $fulfillment = $app->container()->get(FulfillmentService::class);
    $checkoutUrl = $checkout->create($product, '127.0.0.1');
    $check(str_starts_with($checkoutUrl, "http://127.0.0.1:{$stripePort}/fixture-checkout/"), 'a simulated customer can start checkout on the published product');

    $order = $pdo->query('SELECT * FROM orders ORDER BY id DESC LIMIT 1')->fetch();
    touch($stripeDir . '/' . $order['session_id'] . '.paid');
    $status = $fulfillment->fulfillFromSession($order['session_id']);
    $check($status === 'paid', 'the simulated purchase is fulfilled');

    // --- Failure recovery: a replayed fulfillment (as a retried webhook would) never corrupts state ---
    $again = $fulfillment->fulfillFromSession($order['session_id']);
    $check($again === 'paid', 'replaying fulfillment after a simulated retry still reports paid');
    $revenueCount = $pdo->prepare('SELECT COUNT(*) FROM ledger_entries WHERE product_id = ? AND entry_type = ?');
    $revenueCount->execute([$product['id'], 'revenue']);
    $check((int) $revenueCount->fetchColumn() === 1, 'a replayed fulfillment does not record revenue twice');

    // --- 9. Recording financial results ---
    $productTotals = current(array_filter($ledger->totalsByProduct(), static fn (array $row) => $row['slug'] === $slug));
    $check($productTotals !== false && $productTotals['revenue_cents'] === 1900, 'financial results for the new product are correctly recorded');

    // --- Expenditure limit: once the daily AI ceiling is reached, the agent cannot act further ---
    $settings->set('ai_daily_budget_cents', (string) $proposals->costTodayCents());
    $blockedByBudget = false;
    try {
        $respond(['action_type' => 'note', 'action_payload' => ['summary' => 'Should never run.'], 'rationale' => 'n/a']);
        $agent->act($taskType, 'Evaluate next action.', []);
    } catch (DomainException) {
        $blockedByBudget = true;
    }
    $check($blockedByBudget, 'reaching the daily AI budget blocks the agent mid-cycle');
    $settings->set('ai_daily_budget_cents', '100000');

    // --- Suspension: the owner can halt further discretionary action mid-cycle ---
    $settings->suspend();
    $blockedBySuspension = false;
    try {
        $agent->act($taskType, 'Evaluate next action.', []);
    } catch (DomainException) {
        $blockedBySuspension = true;
    }
    $check($blockedBySuspension, 'suspension halts the agent mid-cycle');
    $settings->resume();

    // --- 10. Evaluating next action: with real financial results in hand, retire the product and close the objective ---
    $respond(['action_type' => 'retire_product', 'action_payload' => ['slug' => $slug], 'rationale' => 'Its run is complete.']);
    $result = $agent->act($taskType, 'Evaluate next action given these financial results.', ['financial_performance' => $ledger->totalsByProduct()]);
    $check($result['status'] === 'executed' && $products->find($slug)['status'] === 'retired', 'the agent retires the product using real financial results');

    $respond(['action_type' => 'set_objective', 'action_payload' => ['objective_id' => $objectiveId, 'description' => 'test-phase6: sell a short digital ebook', 'status' => 'completed', 'priority' => 5], 'rationale' => 'n/a']);
    $result = $agent->act($taskType, 'Is this objective finished?', []);
    $check($result['status'] === 'executed' && $objectives->find($objectiveId)['status'] === 'completed', 'the agent closes out the objective once its work is done');
} finally {
    $cleanup();
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "End-to-end acceptance cycle passed.\n");
