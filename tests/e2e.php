<?php

declare(strict_types=1);

/**
 * The end-to-end acceptance demonstration: starting from nothing but a business objective,
 * authorized operating limits and simulated external services, the application itself must
 * connect research, opportunity evaluation, product creation, pricing, publication and a real
 * sale into one functioning commercial operation -- driven entirely through the real scheduled
 * dispatcher (the market_research, product_development and business_strategy functional-area
 * reasoning handlers, the same handlers queue:work runs on a cron schedule), never by this test
 * calling individual agent actions with hand-picked payloads.
 *
 * This test supplies no finished product, no prospective customer and no predetermined Stripe
 * Price ID. Every one of those is produced by the running application: the "AI" side is a
 * fixture (tests/fixtures/anthropic-brain-server.php) that computes its next decision from the
 * same context each functional-area handler really builds, exactly standing in for what a real
 * model's response would be -- it is the fixture simulating a provider's responses, not this test
 * dictating the agent's decisions. A loopback search fixture simulates real market conditions
 * (tests/fixtures/search-server.php); the Stripe fixture simulates real payment events.
 *
 * Within this same run: suspension and the AI daily budget ceiling are shown to actually halt
 * progress (not merely in isolation), and a replayed fulfillment -- as a retried webhook would
 * cause -- never double-records revenue.
 *
 * Runs against the real `ljholiday` database -- the single local development/testing
 * database, the same one every other composer test:* suite already runs against -- never a
 * separate database of its own. Isolation here is the same discipline every other test in this
 * project already uses: every row this test creates is scoped to its own test-specific
 * objective/product/contact and deleted in `finally`, every `operational_settings` value it
 * changes is captured before and restored after, and its broad-looking task-reschedule UPDATE
 * and pending-reasoning-task DELETE are themselves scoped (see `$tick()` and `$cleanupData()`
 * below) rather than relying on a separate database for safety. `refuseInProduction()`
 * (tests/support.php) additionally refuses to run at all if APP_ENV is production, regardless
 * of which database it points at. Nothing here spends real money, sends real mail or publishes
 * anything publicly.
 */

$fixtureDir = sys_get_temp_dir() . '/ljholiday-e2e-search-' . bin2hex(random_bytes(8));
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

$processes = [];
$launch = static function (string $script, int $port, string $dir) use (&$processes): void {
    $process = proc_open(
        ['php', '-S', "127.0.0.1:{$port}", '-t', __DIR__ . '/fixtures', __DIR__ . '/fixtures/' . $script],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        ['LJHOLIDAY_FIXTURE_DIR' => $dir],
    );
    if (!is_resource($process)) {
        fwrite(STDERR, "Could not start {$script}.\n");
        exit(1);
    }
    $processes[] = $process;
};

$aiPort = $findPort();
$launch('anthropic-brain-server.php', $aiPort, sys_get_temp_dir());
$waitForPort($aiPort);
$searchPort = $findPort();
$launch('search-server.php', $searchPort, $fixtureDir);
$waitForPort($searchPort);
$stripePort = $findPort();
$launch('stripe-server.php', $stripePort, $stripeDir);
$waitForPort($stripePort);

$_ENV['AI_API_KEY'] = 'sk-ant-fixture';
$_ENV['AI_API_BASE'] = "http://127.0.0.1:{$aiPort}";
$_ENV['AI_MODEL'] = 'claude-test-fixture';
$_ENV['AI_INPUT_PRICE_CENTS_PER_1K'] = '1';
$_ENV['AI_OUTPUT_PRICE_CENTS_PER_1K'] = '2';
$_ENV['SEARCH_API_KEY'] = 'brave-fixture-token';
$_ENV['SEARCH_API_BASE'] = "http://127.0.0.1:{$searchPort}";
// This test's research_market retrieval points at the loopback search fixture itself, which
// PageContentFetcher's SSRF protection would otherwise correctly refuse as a private address.
$_ENV['PAGE_FETCHER_ALLOW_PRIVATE_HOSTS'] = 'true';
$_ENV['OUTBOUND_MAIL_ENABLED'] = 'true';
$_ENV['MAIL_SPOOL'] = $spoolDir;
$_ENV['CHECKOUT_ENABLED'] = 'true';
$_ENV['STRIPE_SECRET_KEY'] = 'sk_test_fixture';
$_ENV['STRIPE_WEBHOOK_SECRET'] = 'whsec_fixture';
$_ENV['STRIPE_MOCK_URL'] = "http://127.0.0.1:{$stripePort}";
// Simulates Stripe's own Checkout Session response for whatever price the agent actually sets
// (the brain fixture always prices at 1900/usd) -- the test's own simulated-payment-events
// setup, not a predetermined business decision.
file_put_contents($stripeDir . '/amount_cents', '1900');
file_put_contents($stripeDir . '/currency', 'usd');

// A fixed set of canned "market" results: simulated market conditions, present throughout the
// run, exactly like a real search index would be -- not written per-call by this test. Each
// result's own url is retrieved for real by the application (finding: retrieval and evaluation
// of original sources), so it must point at a real page -- the search fixture itself serves one
// for any path it does not reserve for the search API, with genuinely inviting content.
file_put_contents($fixtureDir . '/search-results.json', json_encode([
    ['title' => 'People are actively asking for this', 'url' => "http://127.0.0.1:{$searchPort}/demand-1", 'description' => 'A real recurring request for exactly this kind of guide.'],
    ['title' => 'A second independent demand signal', 'url' => "http://127.0.0.1:{$searchPort}/demand-2", 'description' => 'Corroborating evidence of real interest.'],
], JSON_THROW_ON_ERROR));

use LjHoliday\App\Agent\AgentProposalRepository;
use LjHoliday\App\Agent\FunctionalAreaRepository;
use LjHoliday\App\Agent\ObjectiveRepository;
use LjHoliday\App\Agent\OpportunityRepository;
use LjHoliday\App\Agent\ResearchEvidenceRepository;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\App\Commerce\CheckoutService;
use LjHoliday\App\Commerce\FulfillmentService;
use LjHoliday\App\Tasks\Dispatcher;
use LjHoliday\App\Tasks\Handlers\BusinessStrategyReasoningHandler;
use LjHoliday\App\Tasks\Handlers\MarketResearchReasoningHandler;
use LjHoliday\App\Tasks\Handlers\ProductDevelopmentReasoningHandler;
use LjHoliday\App\Tasks\Handlers\SendOutboundMailHandler;
use LjHoliday\App\Tasks\TaskQueue;

const E2E_AREA_KEYS = ['market_research', 'product_development', 'business_strategy'];
const E2E_TASK_TYPES = ['agent.reason.market_research', 'agent.reason.product_development', 'agent.reason.business_strategy'];

$app = require dirname(__DIR__) . '/bootstrap/app.php';
require __DIR__ . '/support.php';
refuseInProduction($app);
$pdo = $app->container()->get(PDO::class);
acquireSharedTestLock($pdo);

$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        $failures[] = $message;
    }
};

$settings = $app->container()->get(OperationalSettings::class);
$originalSuspended = $settings->isSuspended();
$originalDailyBudget = $settings->get('ai_daily_budget_cents', '0');
$originalTotalCapital = $settings->get('total_operating_capital_cents', '0');
$originalResearchEnabled = $settings->get('research_enabled', 'false');
$originalPublicationEnabled = $settings->get('publication_enabled', 'false');

$objectiveId = null;
$productSlug = null;

// This run's own objective and product are deleted on cleanup, but each functional area's own
// consecutive_failure_count is not -- a run interrupted before it could sell and retire its own
// product (a crash, a Ctrl-C, an earlier bug) can leave an area auto-blocked from this run's own
// rejected attempts, which would otherwise silently fail every run after it. Capture and restore
// each of the three areas this test drives, and clear any pre-existing block before starting, so
// this test's own result never depends on a previous run's leftover state.
$areasRepository = $app->container()->get(FunctionalAreaRepository::class);
$originalAreaRows = [];
foreach (E2E_AREA_KEYS as $areaKey) {
    $originalAreaRows[$areaKey] = $areasRepository->find($areaKey);
}
$pdo->prepare(
    'UPDATE functional_areas SET consecutive_failure_count = 0, last_failure_reason = NULL WHERE area_key IN ('
    . implode(',', array_fill(0, count(E2E_AREA_KEYS), '?')) . ')',
)->execute(E2E_AREA_KEYS);

$cleanupData = static function () use (&$objectiveId, &$productSlug, $pdo): void {
    $placeholders = implode(',', array_fill(0, count(E2E_TASK_TYPES), '?'));
    $pdo->prepare(
        "DELETE FROM agent_proposals WHERE task_type IN ({$placeholders}) AND context LIKE '%test-phase7%'",
    )->execute(E2E_TASK_TYPES);

    $pdo->prepare("DELETE FROM research_evidence WHERE query LIKE 'test-phase7%'")->execute();

    if ($productSlug !== null) {
        $productId = $pdo->prepare('SELECT id FROM products WHERE slug = ?');
        $productId->execute([$productSlug]);
        $id = $productId->fetchColumn();
        if ($id !== false) {
            // FulfillmentService::fulfillFromSession() marks requiresOwnerAttention: true on
            // whichever order happens to be the first the ledger has ever recorded revenue for
            // -- genuinely true every run in an environment with no real revenue history yet.
            // Matched by the exact order id(s) this test's own product owns, queried before
            // those orders are deleted below, never by when the notification happened.
            $pdo->prepare(
                "DELETE FROM tasks WHERE task_type = 'owner_notification.immediate'
                 AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.subject_type')) = 'order'
                 AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.subject_id')) IN (SELECT CAST(id AS CHAR) FROM orders WHERE product_id = ?)",
            )->execute([$id]);
            $pdo->prepare(
                "DELETE FROM activity_log WHERE subject_type = 'order'
                 AND subject_id IN (SELECT CAST(id AS CHAR) FROM orders WHERE product_id = ?)",
            )->execute([$id]);
            $pdo->prepare('DELETE FROM opportunities WHERE product_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM orders WHERE product_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM ledger_entries WHERE product_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$id]);
        }
        $downloadFile = dirname(__DIR__) . '/storage/products/' . $productSlug . '.txt';
        if (is_file($downloadFile)) {
            unlink($downloadFile);
        }
    }

    if ($objectiveId !== null) {
        $pdo->prepare('DELETE FROM opportunities WHERE objective_id = ?')->execute([$objectiveId]);
        $pdo->prepare('DELETE FROM objectives WHERE id = ?')->execute([$objectiveId]);
    }
    $pdo->prepare('DELETE FROM checkout_rate_limits WHERE hour_start = ?')->execute([gmdate('Y-m-d H:00:00')]);

    // Calling each handler directly (not through a claimed, scheduled Dispatcher run outside
    // this test) still enqueues its own next run each time; collapse each of the three areas'
    // own task type back to the one pending row the self-perpetuating invariant expects.
    foreach (E2E_TASK_TYPES as $taskTypeToCollapse) {
        $keepId = $pdo->prepare("SELECT MAX(id) FROM tasks WHERE task_type = ? AND status = 'pending'");
        $keepId->execute([$taskTypeToCollapse]);
        $keepId = $keepId->fetchColumn();
        if ($keepId !== false && $keepId !== null) {
            $pdo->prepare("DELETE FROM tasks WHERE task_type = ? AND status = 'pending' AND id != ?")->execute([$taskTypeToCollapse, $keepId]);
        }
    }
};
$cleanup = static function () use (
    $cleanupData, $fixtureDir, $stripeDir, $spoolDir, $processes,
    $settings, $originalSuspended, $originalDailyBudget, $originalTotalCapital,
    $originalResearchEnabled, $originalPublicationEnabled, $pdo, $originalAreaRows,
): void {
    $cleanupData();
    foreach ($originalAreaRows as $areaKey => $row) {
        if ($row !== null) {
            $pdo->prepare(
                'UPDATE functional_areas SET last_reasoned_at = ?, consecutive_failure_count = ?, last_failure_reason = ? WHERE area_key = ?',
            )->execute([$row['last_reasoned_at'], $row['consecutive_failure_count'], $row['last_failure_reason'], $areaKey]);
        }
    }
    if ($originalSuspended) {
        $settings->suspend();
    } else {
        $settings->resume();
    }
    $settings->set('ai_daily_budget_cents', (string) $originalDailyBudget);
    $settings->set('total_operating_capital_cents', (string) $originalTotalCapital);
    $settings->set('research_enabled', (string) $originalResearchEnabled);
    $settings->set('publication_enabled', (string) $originalPublicationEnabled);

    foreach ($processes as $process) {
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
    $objectives = $app->container()->get(ObjectiveRepository::class);
    $opportunities = $app->container()->get(OpportunityRepository::class);
    $products = $app->container()->get(ProductRepository::class);
    $evidence = $app->container()->get(ResearchEvidenceRepository::class);
    $ledger = $app->container()->get(LedgerRepository::class);
    $proposals = $app->container()->get(AgentProposalRepository::class);
    $queue = $app->container()->get(TaskQueue::class);
    $activity = $app->container()->get(ActivityLog::class);
    $areas = $app->container()->get(FunctionalAreaRepository::class);
    $marketResearchReasoner = $app->container()->get(MarketResearchReasoningHandler::class);
    $productDevelopmentReasoner = $app->container()->get(ProductDevelopmentReasoningHandler::class);
    $businessStrategyReasoner = $app->container()->get(BusinessStrategyReasoningHandler::class);
    $mailSender = $app->container()->get(SendOutboundMailHandler::class);
    $checkout = $app->container()->get(CheckoutService::class);
    $fulfillment = $app->container()->get(FulfillmentService::class);

    $dispatcher = new Dispatcher($pdo, $queue, $settings, $activity, [
        $marketResearchReasoner->type() => $marketResearchReasoner,
        $productDevelopmentReasoner->type() => $productDevelopmentReasoner,
        $businessStrategyReasoner->type() => $businessStrategyReasoner,
        $mailSender->type() => $mailSender,
    ]);

    $settings->resume();
    $settings->set('ai_daily_budget_cents', '100000');
    $settings->set('total_operating_capital_cents', '100000');
    // Finding: research and publication are each off by default on a fresh installation; the
    // owner must authorize them independently of suspend/resume. This acceptance run represents
    // an owner who has already done so for both.
    $settings->set('research_enabled', 'true');
    $settings->set('publication_enabled', 'true');

    // --- Start with nothing but a business objective and authorized operating limits ---
    $objectiveId = $objectives->create('test-phase7: build and sell a small digital product line', 5);
    $productSlug = 'fixture-ebook-' . $objectiveId;

    $tick = static function () use ($pdo, $dispatcher): void {
        // Makes every functional area due again and its own task claimable right now --
        // accelerating the real schedule for a test, not instructing any business decision.
        // Each area's own cooldown lives on functional_areas (one shared clock per area, never
        // one row per objective), so clearing all three is clearing the shared clocks
        // themselves, not any objective's own data.
        $placeholders = implode(',', array_fill(0, count(E2E_AREA_KEYS), '?'));
        $pdo->prepare("UPDATE functional_areas SET last_reasoned_at = NULL WHERE area_key IN ({$placeholders})")->execute(E2E_AREA_KEYS);
        $taskPlaceholders = implode(',', array_fill(0, count(E2E_TASK_TYPES), '?'));
        $pdo->prepare("UPDATE tasks SET run_at = NOW() WHERE task_type IN ({$taskPlaceholders}) AND status = 'pending'")->execute(E2E_TASK_TYPES);
        $dispatcher->run();
    };

    $purchased = false;
    $suspendedOnce = false;
    $budgetCheckedOnce = false;
    $maxIterations = 40;

    for ($i = 0; $i < $maxIterations; $i++) {
        $objective = $objectives->find($objectiveId);
        if ($objective['status'] === 'completed') {
            break;
        }

        // --- Mid-cycle: suspension actually halts progress, not just in isolation ---
        if (!$suspendedOnce && $opportunities->allForObjective($objectiveId) !== []) {
            $before = count($proposals->recent(200));
            $settings->suspend();
            $tick();
            $settings->resume();
            $after = count($proposals->recent(200));
            $check($after === $before, 'suspending mid-cycle halts further agent progress, with no new proposal recorded while suspended');
            $suspendedOnce = true;

            continue;
        }

        // --- Mid-cycle: the daily AI budget ceiling actually halts progress too ---
        if (!$budgetCheckedOnce && $opportunities->allForObjective($objectiveId) !== []) {
            $spentSoFar = $proposals->costTodayCents();
            $before = count($proposals->recent(200));
            $settings->set('ai_daily_budget_cents', (string) $spentSoFar);
            $tick();
            $after = count($proposals->recent(200));
            $check($after === $before, 'reaching the daily AI budget ceiling mid-cycle halts further progress, with no new proposal recorded');
            $settings->set('ai_daily_budget_cents', '100000');
            $budgetCheckedOnce = true;

            continue;
        }

        $tick();

        // --- The simulated customer: once the application has published a priced product, a
        // real (simulated) buyer finds it through the public site and purchases it through the
        // real Checkout/fulfillment path -- never the agent's own action, since buying is not
        // something the agent does for anyone, and no agent-initiated contact precedes it in
        // the new model. It is the fixture simulating customer behavior and a payment event,
        // not this test instructing a business decision. ---
        if (!$purchased) {
            $product = $products->find($productSlug);
            if ($product !== null && $product['status'] === 'published' && ($product['metadata']['stripe_price_id'] ?? '') !== '') {
                $checkoutUrl = $checkout->create($product, '127.0.0.1');
                $check(str_starts_with($checkoutUrl, "http://127.0.0.1:{$stripePort}/fixture-checkout/"), 'a simulated buyer can start checkout on the product the agent itself published');

                $orderQuery = $pdo->prepare('SELECT * FROM orders WHERE product_id = ? ORDER BY id DESC LIMIT 1');
                $orderQuery->execute([$product['id']]);
                $order = $orderQuery->fetch();
                touch($stripeDir . '/' . $order['session_id'] . '.paid');
                $status = $fulfillment->fulfillFromSession($order['session_id']);
                $check($status === 'paid', 'the simulated purchase is fulfilled');

                // --- Failure recovery: a replayed fulfillment, as a retried webhook would cause, never double-records revenue ---
                $again = $fulfillment->fulfillFromSession($order['session_id']);
                $check($again === 'paid', 'replaying fulfillment after a simulated retry still reports paid');
                $revenueCount = $pdo->prepare('SELECT COUNT(*) FROM ledger_entries WHERE product_id = ? AND entry_type = ?');
                $revenueCount->execute([$product['id'], 'revenue']);
                $check((int) $revenueCount->fetchColumn() === 1, 'a replayed fulfillment does not record revenue twice');

                $purchased = true;
            }
        }
    }

    $finalObjective = $objectives->find($objectiveId);
    $check($finalObjective !== null && $finalObjective['status'] === 'completed', 'the application carried the objective through to completion entirely on its own');

    $finalOpportunities = $opportunities->allForObjective($objectiveId);
    $check($finalOpportunities !== [] && $finalOpportunities[0]['status'] === 'approved', 'an opportunity was identified and evaluated without this test naming one');

    $check(count($evidence->recentForObjective($objectiveId)) >= 2, 'real market research was actually performed and persisted as evidence, not invented');

    $finalProduct = $products->find($productSlug);
    $check($finalProduct !== null && $finalProduct['status'] === 'retired', 'the product the application itself created was published, sold, and retired once its run was complete');
    $check(($finalProduct['metadata']['stripe_price_id'] ?? '') !== '', 'the product was priced with a real, provisioned Stripe price -- never a predetermined one this test supplied');

    $check($purchased, 'the simulated customer actually completed a purchase of the product the application published');
    $productTotals = current(array_filter($ledger->totalsByProduct(), static fn (array $row) => $row['slug'] === $productSlug));
    $check($productTotals !== false && $productTotals['revenue_cents'] === 1900, 'real financial results were recorded for the product the application created, priced and sold');
} finally {
    $cleanup();
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "End-to-end acceptance cycle passed.\n");
