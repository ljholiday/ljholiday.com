<?php

declare(strict_types=1);

/**
 * Exercises the owner's autonomous-business mandate's three concrete technical gaps closed in
 * this change: a product's own commercial presentation (headline/description/highlights,
 * distinct from its price, fed into the agent's own reasoning context and rendered on its real
 * purchase page), the business agent's direct report_technical_limitation channel to
 * engineering (no owner relay), and real customer-acquisition measurement (page views,
 * conversion) so "no visitors" is distinguishable from "visitors, no sales". No network access
 * beyond one loopback Anthropic fixture, used only to prove the reasoning context a real cycle
 * actually sends includes all of the above.
 */

use LjHoliday\App\Agent\AgentActionExecutor;
use LjHoliday\App\Agent\AgentProposalRepository;
use LjHoliday\App\Agent\AgentService;
use LjHoliday\App\Agent\ModelRouter;
use LjHoliday\App\Agent\ObjectiveRepository;
use LjHoliday\App\Agent\OpportunityRepository;
use LjHoliday\App\Agent\ResearchEvidenceRepository;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\AdministrativeExpenseRepository;
use LjHoliday\App\Business\EngineeringTicketRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\PageViewRepository;
use LjHoliday\App\Business\ProductPresentationRepository;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\App\Commerce\OrderRepository;
use LjHoliday\App\Tasks\Handlers\BusinessStrategyReasoningHandler;
use LjHoliday\App\Tasks\Handlers\ProductDevelopmentReasoningHandler;
use LjHoliday\App\Tasks\TaskQueue;
use LjHoliday\Framework\Http\Request;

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

$fixtureDir = sys_get_temp_dir() . '/ljholiday-mandate-' . bin2hex(random_bytes(8));
mkdir($fixtureDir);
$port = $findPort();
$fixtureProcess = proc_open(
    ['php', '-S', "127.0.0.1:{$port}", '-t', __DIR__ . '/fixtures', __DIR__ . '/fixtures/anthropic-server.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    null,
    ['LJHOLIDAY_FIXTURE_DIR' => $fixtureDir],
);
if (!is_resource($fixtureProcess)) {
    fwrite(STDERR, "Could not start the Anthropic fixture server.\n");
    exit(1);
}
$waitForPort($port);

$_ENV['AI_API_KEY'] = 'sk-ant-fixture';
$_ENV['AI_API_BASE'] = "http://127.0.0.1:{$port}";
$_ENV['AI_MODEL'] = 'claude-test-fixture';
$_ENV['AI_INPUT_PRICE_CENTS_PER_1K'] = '1';
$_ENV['AI_OUTPUT_PRICE_CENTS_PER_1K'] = '2';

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
$areas = $app->container()->get(\LjHoliday\App\Agent\FunctionalAreaRepository::class);
$originalProductDevelopmentArea = $areas->find('product_development');
$originalBusinessStrategyArea = $areas->find('business_strategy');

$products = $app->container()->get(ProductRepository::class);
$presentations = $app->container()->get(ProductPresentationRepository::class);
$presentationValidator = $app->container()->get(\LjHoliday\App\Agent\ProductPresentationValidator::class);
$pageViews = $app->container()->get(PageViewRepository::class);
$orders = $app->container()->get(OrderRepository::class);
$tickets = $app->container()->get(EngineeringTicketRepository::class);
$executor = $app->container()->get(AgentActionExecutor::class);

$productSlug = 'test-mandate-product';
$objectiveId = $app->container()->get(ObjectiveRepository::class)->create('test-mandate-objective', 5);

$respond = static function (array $response) use ($fixtureDir): void {
    file_put_contents($fixtureDir . '/response.json', json_encode($response, JSON_THROW_ON_ERROR));
    file_put_contents($fixtureDir . '/status.txt', '200');
};
$anthropicResponse = static function (array $proposal): array {
    return [
        'model' => 'claude-test-fixture',
        'content' => [['type' => 'text', 'text' => json_encode($proposal, JSON_THROW_ON_ERROR)]],
        'usage' => ['input_tokens' => 100, 'output_tokens' => 50],
        'stop_reason' => 'end_turn',
    ];
};

$cleanup = static function () use (
    $pdo, $productSlug, $objectiveId, $fixtureDir, $fixtureProcess, $settings,
    $originalSuspended, $originalDailyBudget, $originalTotalCapital, $originalProductDevelopmentArea, $originalBusinessStrategyArea,
): void {
    $productId = $pdo->prepare('SELECT id FROM products WHERE slug = ?');
    $productId->execute([$productSlug]);
    $id = $productId->fetchColumn();
    if ($id !== false) {
        $pdo->prepare('DELETE FROM product_presentation_versions WHERE product_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM orders WHERE product_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$id]);
    }
    $pdo->prepare('DELETE FROM page_views WHERE subject_slug = ?')->execute([$productSlug]);
    $pdo->prepare("DELETE FROM engineering_tickets WHERE description LIKE 'test-mandate%'")->execute();
    $pdo->prepare('DELETE FROM agent_proposals WHERE objective_id = ?')->execute([$objectiveId]);
    $pdo->prepare("DELETE FROM agent_proposals WHERE task_type IN ('agent.reason.product_development', 'agent.reason.business_strategy')")->execute();
    $pdo->prepare('DELETE FROM objectives WHERE id = ?')->execute([$objectiveId]);

    foreach ([
        'product_development' => $originalProductDevelopmentArea,
        'business_strategy' => $originalBusinessStrategyArea,
    ] as $areaKey => $original) {
        if ($original !== null) {
            $pdo->prepare(
                'UPDATE functional_areas SET last_reasoned_at = ?, consecutive_failure_count = ?, last_failure_reason = ? WHERE area_key = ?',
            )->execute([$original['last_reasoned_at'], $original['consecutive_failure_count'], $original['last_failure_reason'], $areaKey]);
        }
    }

    if ($originalSuspended) {
        $settings->suspend();
    } else {
        $settings->resume();
    }
    $settings->set('ai_daily_budget_cents', (string) $originalDailyBudget);
    $settings->set('total_operating_capital_cents', (string) $originalTotalCapital);

    if (is_resource($fixtureProcess)) {
        proc_terminate($fixtureProcess);
        proc_close($fixtureProcess);
    }
    foreach (glob($fixtureDir . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($fixtureDir);
};

try {
    $settings->resume();
    $settings->set('ai_daily_budget_cents', '100000');
    $settings->set('total_operating_capital_cents', '1000000');

    $productId = (int) $products->create($productSlug, 'Test Mandate Product', 'digital', ['amount_cents' => 1900, 'currency' => 'usd', 'download_path' => 'x', 'artifact_format' => 'markdown.text', 'artifact_validated' => true]);
    $products->publish($productSlug);

    // --- 1. ProductPresentationValidator: a closed, bounded grammar ---
    $validSpec = $presentationValidator->validate(['headline' => 'Plan a year of cash flow with confidence', 'description' => 'A 12-month forecasting toolkit for small businesses.', 'highlights' => ['12 months of projections', 'Accounts for payment delay']]);
    $check($validSpec['kind'] === 'product_presentation' && count($validSpec['highlights']) === 2, 'a well-formed product presentation validates cleanly');

    $rejectedEmptyHeadline = false;
    try {
        $presentationValidator->validate(['headline' => '', 'description' => 'x']);
    } catch (DomainException) {
        $rejectedEmptyHeadline = true;
    }
    $check($rejectedEmptyHeadline, 'an empty headline is refused');

    $rejectedTooManyHighlights = false;
    try {
        $presentationValidator->validate(['headline' => 'x', 'description' => 'x', 'highlights' => array_fill(0, \LjHoliday\App\Agent\ProductPresentationSchema::MAX_HIGHLIGHTS + 1, 'y')]);
    } catch (DomainException) {
        $rejectedTooManyHighlights = true;
    }
    $check($rejectedTooManyHighlights, 'too many highlights is refused');

    // --- 2. ProductPresentationRepository: insert-only version history ---
    $presentations->addVersion($productId, ['kind' => 'product_presentation', 'headline' => 'First headline', 'description' => 'First description.', 'highlights' => []]);
    $presentations->addVersion($productId, ['kind' => 'product_presentation', 'headline' => 'Second headline', 'description' => 'Second description.', 'highlights' => ['A real highlight']]);
    $current = $presentations->currentVersion($productId);
    $check($current['version_number'] === 2 && $current['spec']['headline'] === 'Second headline', 'the current presentation is the highest version, with its real content');

    $presentations->revertToVersion($productId, 1);
    $afterRevert = $presentations->currentVersion($productId);
    $check($afterRevert['version_number'] === 3 && $afterRevert['spec']['headline'] === 'First headline', 'reverting appends a new version copying the target version, never rewriting history');
    $check(count($presentations->listVersions($productId)) === 3, 'every version, including the one reverted from, stays on file');

    // --- 3. The real purchase page renders this specific product's own presentation, escaped ---
    $presentations->addVersion($productId, $presentationValidator->validate(['headline' => '<script>alert(1)</script>', 'description' => 'Safe description.', 'highlights' => ['Escaped highlight']]));
    $buyResponse = $app->handle(new Request('GET', '/' . $productSlug));
    $check($buyResponse->status() === 200 && str_contains($buyResponse->body(), '&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($buyResponse->body(), '<script>alert(1)</script>'), 'the real purchase page renders this product\'s own headline, HTML-escaped');
    $check(str_contains($buyResponse->body(), 'Escaped highlight'), 'the real purchase page renders this product\'s own highlights');

    // --- 4. Page views: a real GET is counted, isolated per subject_type and per slug ---
    $before = $pageViews->totalsForSlug('product', $productSlug);
    $app->handle(new Request('GET', '/' . $productSlug));
    $after = $pageViews->totalsForSlug('product', $productSlug);
    $check($after['all_time'] === $before['all_time'] + 1, 'a real page view increments this product\'s own view count');
    $check(($pageViews->totalsForSlug('site', $productSlug))['all_time'] === 0, 'a product\'s views never leak into the site subject_type bucket of the same slug');

    // --- 5. OrderRepository::paidCountsByProduct: only paid, non-reversed orders count ---
    $order = $orders->create($productId);
    $orders->markPaid('test-mandate-sess', 'test-mandate-pi', 'buyer@example.test', 1900, 'usd', (int) $order['id']);
    $paidCounts = $orders->paidCountsByProduct();
    $check(($paidCounts[$productSlug] ?? 0) === 1, 'a real paid order is counted against its product slug');

    // --- 6. EngineeringTicketRepository: report, dedup while open, resolve, no longer deduped after resolution ---
    $first = $tickets->report('test-mandate limitation: no field exists for X', 'evidence A', null);
    $check($first['created'] === true, 'a new technical limitation creates a new ticket');
    $second = $tickets->report('test-mandate limitation: no field exists for X', 'evidence B', null);
    $check($second['created'] === false && $second['id'] === $first['id'], 'reporting the same open limitation again returns the existing ticket, not a duplicate');
    $check(count(array_filter($tickets->open(), static fn (array $t) => $t['id'] === $first['id'])) === 1, 'the ticket appears exactly once among open tickets');

    $tickets->resolve((int) $first['id'], 'Added the missing field.');
    $resolved = $tickets->find((int) $first['id']);
    $check($resolved['status'] === 'resolved' && $resolved['resolution_summary'] === 'Added the missing field.', 'resolving a ticket records its real resolution');

    $third = $tickets->report('test-mandate limitation: no field exists for X', 'evidence C', null);
    $check($third['created'] === true && $third['id'] !== $first['id'], 'the same limitation reported again after resolution creates a fresh ticket, never permanently suppressed');
    $tickets->resolve((int) $third['id'], 'cleanup');

    // --- 7. AgentActionExecutor: the three new actions, end to end, through the real executor ---
    $check(
        in_array('update_product_presentation', AgentActionExecutor::ACTION_TYPES, true)
        && in_array('revert_product_presentation', AgentActionExecutor::ACTION_TYPES, true)
        && in_array('report_technical_limitation', AgentActionExecutor::ACTION_TYPES, true),
        'all three new action types are registered in the one closed action list',
    );

    $executor->execute('update_product_presentation', ['slug' => $productSlug, 'spec' => ['headline' => 'Executor-written headline', 'description' => 'Executor-written description.', 'highlights' => []]]);
    $check($presentations->currentVersion($productId)['spec']['headline'] === 'Executor-written headline', 'update_product_presentation actually writes a new version through the real executor');

    $beforeRevertVersion = $presentations->currentVersion($productId)['version_number'];
    $executor->execute('revert_product_presentation', ['slug' => $productSlug, 'to_version' => 1]);
    $check($presentations->currentVersion($productId)['version_number'] === $beforeRevertVersion + 1 && $presentations->currentVersion($productId)['spec']['headline'] === 'First headline', 'revert_product_presentation appends a new version through the real executor');

    $executor->execute('report_technical_limitation', ['description' => 'test-mandate executor-reported limitation', 'evidence' => null, 'objective_id' => $objectiveId]);
    $reportedTicket = current(array_filter($tickets->open(), static fn (array $t) => $t['description'] === 'test-mandate executor-reported limitation'));
    $check($reportedTicket !== false && (int) $reportedTicket['objective_id'] === $objectiveId, 'report_technical_limitation actually creates a ticket through the real executor, linked to the real objective');
    $tickets->resolve((int) $reportedTicket['id'], 'cleanup');

    $rejectedUnknownProduct = false;
    try {
        $executor->execute('update_product_presentation', ['slug' => 'test-mandate-no-such-product', 'spec' => ['headline' => 'x', 'description' => 'x']]);
    } catch (DomainException) {
        $rejectedUnknownProduct = true;
    }
    $check($rejectedUnknownProduct, 'update_product_presentation refuses a slug with no registered product');

    // --- 8. The reasoning context a real cycle actually sends includes presentation and
    // acquisition (product_development's own area) and engineering_tickets (business_strategy's
    // own area) -- each functional area reasons independently, so these are two separate cycles. ---
    $presentations->addVersion($productId, ['kind' => 'product_presentation', 'headline' => 'Context-check headline', 'description' => 'Context-check description for the reasoning cycle.', 'highlights' => []]);
    // Both areas' own cooldown is cleared explicitly -- the shared test database may carry a
    // recent last_reasoned_at over from an unrelated earlier test run, which would otherwise
    // silently skip this cycle (and this test's own cleanup already restores each area's real
    // prior value in `finally`, so this is safe to do unconditionally).
    $pdo->prepare("UPDATE functional_areas SET last_reasoned_at = NULL WHERE area_key = 'product_development'")->execute();
    $productDevelopmentReasoner = $app->container()->get(ProductDevelopmentReasoningHandler::class);
    $respond($anthropicResponse(['action_type' => 'note', 'action_payload' => ['summary' => 'Reviewed.'], 'rationale' => 'n/a']));
    $productDevelopmentReasoner->runOneCycle();
    $sentContext = json_decode((string) file_get_contents($fixtureDir . '/request.json'), true);
    $sentPrompt = $sentContext['messages'][0]['content'];
    $sentPrompt = is_array($sentPrompt) ? ($sentPrompt[0]['text'] ?? '') : $sentPrompt;
    $check(str_contains((string) $sentPrompt, '"acquisition"') && str_contains((string) $sentPrompt, 'views_last_7_days'), 'a real reasoning cycle\'s own request actually carries per-product acquisition data');
    $check(str_contains((string) $sentPrompt, '"presentation"') && str_contains((string) $sentPrompt, 'Context-check description for the reasoning cycle'), 'a real reasoning cycle\'s own request actually carries this product\'s current presentation content');

    $pdo->prepare("UPDATE functional_areas SET last_reasoned_at = NULL WHERE area_key = 'business_strategy'")->execute();
    $businessStrategyReasoner = $app->container()->get(BusinessStrategyReasoningHandler::class);
    $respond($anthropicResponse(['action_type' => 'note', 'action_payload' => ['summary' => 'Reviewed.'], 'rationale' => 'n/a']));
    $businessStrategyReasoner->runOneCycle();
    $sentContext = json_decode((string) file_get_contents($fixtureDir . '/request.json'), true);
    $sentPrompt = $sentContext['messages'][0]['content'];
    $sentPrompt = is_array($sentPrompt) ? ($sentPrompt[0]['text'] ?? '') : $sentPrompt;
    $check(str_contains((string) $sentPrompt, '"engineering_tickets"'), 'a real reasoning cycle\'s own request actually carries the engineering ticket channel\'s state');
} finally {
    $cleanup();
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Mandate capability tests passed.\n");
