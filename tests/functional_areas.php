<?php

declare(strict_types=1);

/**
 * Phase 13 / Issue #81: the five independent functional areas (acquisition, market_research,
 * product_development, business_strategy, site_maintenance), their own reasoning/failure
 * streak, and weighted workload scheduling (Smooth Weighted Round Robin) against each area's
 * own scheduling weight.
 */

use LjHoliday\App\Agent\AgentActionExecutor;
use LjHoliday\App\Agent\AgentProposalRepository;
use LjHoliday\App\Agent\AgentService;
use LjHoliday\App\Agent\FunctionalAreaRepository;
use LjHoliday\App\Agent\FunctionalAreaScheduler;
use LjHoliday\App\Agent\ModelRouter;
use LjHoliday\App\Agent\ModelTier;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\AdministrativeExpenseRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Tasks\Handlers\AcquisitionReasoningHandler;
use LjHoliday\App\Tasks\Handlers\BusinessStrategyReasoningHandler;
use LjHoliday\App\Tasks\Handlers\MarketResearchReasoningHandler;
use LjHoliday\App\Tasks\Handlers\ProductDevelopmentReasoningHandler;
use LjHoliday\App\Tasks\Handlers\SiteMaintenanceReasoningHandler;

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
$openAiFixtureDir = sys_get_temp_dir() . '/ljholiday-functional-areas-openai-' . bin2hex(random_bytes(8));
mkdir($openAiFixtureDir);
$openAiPort = $findPort();
$openAiProcess = proc_open(
    ['php', '-S', "127.0.0.1:{$openAiPort}", '-t', __DIR__ . '/fixtures', __DIR__ . '/fixtures/openai-server.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    null,
    ['LJHOLIDAY_FIXTURE_DIR' => $openAiFixtureDir],
);
$waitForPort($openAiPort);
$respondOpenAi = static function (array $response, int $status = 200) use ($openAiFixtureDir): void {
    file_put_contents($openAiFixtureDir . '/response.json', json_encode($response, JSON_THROW_ON_ERROR));
    file_put_contents($openAiFixtureDir . '/status.txt', (string) $status);
};
$openAiProposalResponse = static function (array $proposal, int $inputTokens = 100, int $outputTokens = 50): array {
    return [
        'model' => 'gpt-test-fixture',
        'output_text' => json_encode($proposal, JSON_THROW_ON_ERROR),
        'usage' => ['input_tokens' => $inputTokens, 'output_tokens' => $outputTokens, 'input_tokens_details' => ['cached_tokens' => 0]],
        'status' => 'completed',
    ];
};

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

$areas = $app->container()->get(FunctionalAreaRepository::class);
$proposals = $app->container()->get(AgentProposalRepository::class);
$settings = $app->container()->get(OperationalSettings::class);
$scheduler = $app->container()->get(FunctionalAreaScheduler::class);

$originalAreas = $areas->all();
$originalDailyBudget = $settings->get('ai_daily_budget_cents', '0');
$originalSuspended = $settings->isSuspended();
$originalTotalCapital = $settings->get('total_operating_capital_cents', '0');

$cleanup = static function () use ($pdo, $areas, $originalAreas, $settings, $originalDailyBudget, $originalSuspended, $originalTotalCapital): void {
    foreach ($originalAreas as $area) {
        $pdo->prepare(
            'UPDATE functional_areas SET weight_percent = ?, current_weight = ?, consecutive_failure_count = ?, last_failure_reason = ?, last_reasoned_at = ?, last_reallocated_at = ?, last_reallocation_rationale = ? WHERE area_key = ?',
        )->execute([
            $area['weight_percent'], $area['current_weight'], $area['consecutive_failure_count'], $area['last_failure_reason'],
            $area['last_reasoned_at'], $area['last_reallocated_at'], $area['last_reallocation_rationale'], $area['area_key'],
        ]);
    }
    $pdo->prepare("DELETE FROM agent_proposals WHERE task_type = 'test.functional-areas'")->execute();
    $settings->set('ai_daily_budget_cents', $originalDailyBudget);
    $settings->set('total_operating_capital_cents', $originalTotalCapital);
    if ($originalSuspended) {
        $settings->suspend();
    } else {
        $settings->resume();
    }
};

try {
    // --- 1. Seeded areas cover exactly the six known keys. Their sum is not itself asserted
    // here: Issue #83 added engineering's own weight without rebalancing the original five,
    // since a relative scheduling weight (Issue #81) has no requirement to sum to any
    // particular total -- only reallocate_resources' own all-at-once change enforces summing
    // to 100, verified separately below. ---
    $check(count($originalAreas) === 6, 'exactly six functional areas are seeded');
    $check(
        array_diff(FunctionalAreaRepository::AREA_KEYS, array_column($originalAreas, 'area_key')) === [],
        'every known area_key is present among the seeded rows',
    );

    // --- 2. markReasonedNow / lastReasonedAt / recordReasoningSuccess / recordReasoningFailure ---
    $areas->markReasonedNow('acquisition');
    $acquisitionArea = $areas->find('acquisition');
    $check($acquisitionArea['last_reasoned_at'] !== null, 'markReasonedNow sets this area\'s own last_reasoned_at');
    $check($areas->lastReasonedAt() !== null, 'lastReasonedAt reflects the most recent reasoning cycle across every area');

    $failureCount = $areas->recordReasoningFailure('site_maintenance', 'simulated failure');
    $check($failureCount === 1, 'recordReasoningFailure returns the new streak count');
    $failureCount = $areas->recordReasoningFailure('site_maintenance', 'simulated failure again');
    $check($failureCount === 2, 'a second consecutive failure increments the same streak');
    $areas->recordReasoningSuccess('site_maintenance');
    $check((int) $areas->find('site_maintenance')['consecutive_failure_count'] === 0, 'recordReasoningSuccess resets the streak to zero');

    // --- 3. reallocate(): validates presence of all six keys, their sum, and a non-empty rationale ---
    $missingKeyThrew = false;
    try {
        $areas->reallocate(['acquisition' => 100.0], 'incomplete');
    } catch (DomainException $error) {
        $missingKeyThrew = str_contains($error->getMessage(), 'missing percentages');
    }
    $check($missingKeyThrew, 'reallocate() refuses a set missing any of the six known area keys');

    $badSumThrew = false;
    try {
        $areas->reallocate([
            'acquisition' => 50.0, 'market_research' => 20.0, 'product_development' => 20.0,
            'business_strategy' => 10.0, 'site_maintenance' => 10.0, 'engineering' => 10.0, // sums to 120
        ], 'does not sum to 100');
    } catch (DomainException $error) {
        $badSumThrew = str_contains($error->getMessage(), 'sum to exactly 100');
    }
    $check($badSumThrew, 'reallocate() refuses a set that does not sum to exactly 100');

    $emptyRationaleThrew = false;
    try {
        $areas->reallocate([
            'acquisition' => 40.0, 'market_research' => 20.0, 'product_development' => 15.0,
            'business_strategy' => 10.0, 'site_maintenance' => 5.0, 'engineering' => 10.0,
        ], '   ');
    } catch (DomainException $error) {
        $emptyRationaleThrew = str_contains($error->getMessage(), 'rationale');
    }
    $check($emptyRationaleThrew, 'reallocate() refuses an empty rationale');

    $areas->reallocate([
        'acquisition' => 60.0, 'market_research' => 10.0, 'product_development' => 10.0,
        'business_strategy' => 10.0, 'site_maintenance' => 5.0, 'engineering' => 5.0,
    ], 'acquisition underperformed its weight; testing reallocation');
    $reallocated = $areas->find('acquisition');
    $check((float) $reallocated['weight_percent'] === 60.0, 'reallocate() actually persists the new weight');
    $check($reallocated['last_reallocation_rationale'] === 'acquisition underperformed its weight; testing reallocation', 'reallocate() persists its own rationale');
    $check($reallocated['last_reallocated_at'] !== null, 'reallocate() stamps when it happened');

    // Restore the owner's known weights for the SWRR tests below, independent of the above
    // reallocation test. engineering is given 0 here deliberately -- the SWRR-exactness test
    // below passes only the original five keys to applySwrrRound(), so engineering's own
    // weight does not affect it; 0 keeps the five historical values' own sum-to-100 property
    // exactly as it was for that test's math.
    $areas->reallocate([
        'acquisition' => 45.0, 'market_research' => 20.0, 'product_development' => 20.0,
        'business_strategy' => 10.0, 'site_maintenance' => 5.0, 'engineering' => 0.0,
    ], 'reset for SWRR scheduling test');
    $pdo->prepare('UPDATE functional_areas SET current_weight = 0')->execute();

    // --- 4. FunctionalAreaRepository::applySwrrRound(): Smooth Weighted Round Robin, proven
    // exact against the real SQL-backed implementation, the same algorithm and the same
    // properties already verified by direct simulation while designing this (10,000 rounds,
    // see Issue #81's plan) -- here at a smaller, test-speed round count. ---
    $allFive = ['acquisition', 'market_research', 'product_development', 'business_strategy', 'site_maintenance'];
    $selections = array_fill_keys($allFive, 0);
    for ($round = 0; $round < 500; $round++) {
        $winner = $areas->applySwrrRound($allFive);
        $selections[$winner]++;
    }
    // 500 rounds = 5 exact cycles of the 45/20/20/10/5 weights (which sum to 100), so SWRR's
    // known exactness holds without any tolerance band.
    $check($selections['acquisition'] === 225, 'SWRR selects acquisition exactly 45% of continuously-backlogged rounds (225/500)');
    $check($selections['market_research'] === 100, 'SWRR selects market_research exactly 20% of continuously-backlogged rounds (100/500)');
    $check($selections['product_development'] === 100, 'SWRR selects product_development exactly 20% of continuously-backlogged rounds (100/500)');
    $check($selections['business_strategy'] === 50, 'SWRR selects business_strategy exactly 10% of continuously-backlogged rounds (50/500)');
    $check($selections['site_maintenance'] === 25, 'SWRR selects site_maintenance exactly 5% of continuously-backlogged rounds (25/500)');

    // --- 4b. Idle redistribution: once business_strategy and site_maintenance are excluded
    // from the backlogged set, the remaining three settle into their exactly renormalized
    // shares (45:20:20 renormalized to sum to 100), never still reserving a share for an area
    // this round never even offered. ---
    $pdo->prepare('UPDATE functional_areas SET current_weight = 0')->execute();
    $threeOnly = ['acquisition', 'market_research', 'product_development'];
    $threeSelections = array_fill_keys($threeOnly, 0);
    for ($round = 0; $round < 850; $round++) {
        $winner = $areas->applySwrrRound($threeOnly);
        $threeSelections[$winner]++;
    }
    // acquisition:market_research:product_development weights are 45:20:20 = 9:4:4 in lowest
    // terms (sum 17); 850 = 17 * 50, so the exact ratio holds with no tolerance band.
    $check($threeSelections['acquisition'] === 450, 'idle redistribution: acquisition settles into exactly its renormalized 9/17 share (450/850)');
    $check($threeSelections['market_research'] === 200, 'idle redistribution: market_research settles into exactly its renormalized 4/17 share (200/850)');
    $check($threeSelections['product_development'] === 200, 'idle redistribution: product_development settles into exactly its renormalized 4/17 share (200/850)');

    // --- 4c. A single backlogged area wins every round it is offered in, regardless of weight
    // -- the mechanism issue #81 explicitly asked to be demonstrated: unused capacity actually
    // flows to the one area with real eligible work rather than sitting idle. ---
    $pdo->prepare('UPDATE functional_areas SET current_weight = 0')->execute();
    for ($round = 0; $round < 20; $round++) {
        $check($areas->applySwrrRound(['site_maintenance']) === 'site_maintenance', 'the only backlogged area wins every single round it is offered in, however small its own weight');
    }

    // --- 4d. FunctionalAreaScheduler::pickCycles(): the real five container handlers, workload-
    // driven. In this test's otherwise-empty fixtures, acquisition/product_development/
    // site_maintenance all correctly report hasBacklog() === false (nothing in their own real
    // tables), while market_research and business_strategy are unconditionally true (Issue
    // #81's "autonomous work origination" requirement) -- so with every area unblocked,
    // exactly those two compete for the tick's cycles. ---
    $pdo->prepare('UPDATE functional_areas SET current_weight = 0, consecutive_failure_count = 0, last_failure_reason = NULL')->execute();
    $handlersByAreaKey = [
        'acquisition' => $app->container()->get(AcquisitionReasoningHandler::class),
        'market_research' => $app->container()->get(MarketResearchReasoningHandler::class),
        'product_development' => $app->container()->get(ProductDevelopmentReasoningHandler::class),
        'site_maintenance' => $app->container()->get(SiteMaintenanceReasoningHandler::class),
        'business_strategy' => $app->container()->get(BusinessStrategyReasoningHandler::class),
    ];
    $picks = $scheduler->pickCycles($handlersByAreaKey);
    $check(count($picks) === FunctionalAreaScheduler::MAX_CYCLES_PER_TICK, 'pickCycles() fills up to MAX_CYCLES_PER_TICK when at least one area has real backlog');
    $check(array_diff($picks, ['market_research', 'business_strategy']) === [], 'pickCycles() only ever picks an area that actually reports hasBacklog() === true');

    // --- 4e. A single functional area with sufficient eligible work consumes all of this
    // tick's available scheduling capacity when every other area is idle -- blocking
    // business_strategy (the other unconditionally-true area) leaves market_research the only
    // eligible area, and it is picked every single cycle, never left idle while capacity goes
    // unused. ---
    $areas->block('business_strategy', 3, 'test: force-block to isolate market_research');
    $soleHandler = ['market_research' => $handlersByAreaKey['market_research']];
    $solePicks = $scheduler->pickCycles($soleHandler);
    $check(
        $solePicks === array_fill(0, FunctionalAreaScheduler::MAX_CYCLES_PER_TICK, 'market_research'),
        'a single area with sufficient eligible work consumes every cycle of this tick\'s capacity when it is the only one offered',
    );

    // --- 5. AgentService::act() with a functionalArea tag actually persists functional_area and model_tier ---
    $tier = static fn (bool $enabled, string $provider = '', string $name = '') => [
        'enabled' => $enabled, 'provider' => $provider, 'name' => $name,
        'input_price_per_million' => 10.0, 'cached_input_price_per_million' => null, 'output_price_per_million' => 20.0,
    ];
    $router = new ModelRouter([
        'timeout_seconds' => 30,
        'output_tokens' => 256,
        'anthropic' => ['api_key' => '', 'base_url' => 'http://127.0.0.1:1'],
        'openai' => ['api_key' => 'sk-openai-fixture', 'base_url' => "http://127.0.0.1:{$openAiPort}"],
        'ollama' => ['url' => 'http://127.0.0.1:1'],
        'tiers' => [
            'frontier' => $tier(true, 'openai', 'gpt-test-fixture'),
            'cheap' => $tier(true, 'openai', 'gpt-test-fixture'),
            'in_house' => $tier(false),
        ],
    ], $app->container()->get(\LjHoliday\App\Agent\Artifacts\ArtifactGeneratorRegistry::class));

    $settings->resume();
    $settings->set('ai_daily_budget_cents', '100000');
    $settings->set('total_operating_capital_cents', '100000');
    $agent = new AgentService(
        $router,
        $proposals,
        $app->container()->get(AgentActionExecutor::class),
        $settings,
        $app->container()->get(ActivityLog::class),
        $app->container()->get(LedgerRepository::class),
        $app->container()->get(AdministrativeExpenseRepository::class),
    );
    $respondOpenAi($openAiProposalResponse(['action_type' => 'note', 'action_payload' => ['summary' => 'functional-area test'], 'rationale' => 'n/a']));
    $result = $agent->act('test.functional-areas', 'Take an action.', [], ModelTier::Cheap, functionalArea: 'acquisition');
    $check($result['status'] === 'executed', 'a tagged act() call still executes normally');
    $check($result['functional_area'] === 'acquisition', 'the settled proposal carries the functional_area it was tagged with');
    $check($result['model_tier'] === 'cheap', 'the settled proposal carries the model_tier it was called with');

    $spentAfter = $proposals->costTodayCentsForArea('acquisition');
    $check($spentAfter > 0, 'costTodayCentsForArea reflects the real settled cost of a tagged call');

    $recentForArea = $proposals->recentForArea('acquisition', 5);
    $check($recentForArea !== [] && (int) $recentForArea[0]['id'] === (int) $result['id'], 'recentForArea surfaces this area\'s own proposal, most recent first');

    $tierBreakdown = $proposals->tierBreakdown();
    $check(isset($tierBreakdown['cheap']) && $tierBreakdown['cheap']['today_calls'] >= 1, 'tierBreakdown reports at least this one call under the cheap tier');

    $respondOpenAi($openAiProposalResponse(['action_type' => 'note', 'action_payload' => ['summary' => 'untagged test'], 'rationale' => 'n/a']));
    $untaggedResult = $agent->act('test.functional-areas', 'Take an action.', [], ModelTier::Frontier);
    $check($untaggedResult['functional_area'] === null, 'a call made with no functionalArea argument records null, never a guessed area');

    // --- 6. ModelRouter::isDirectlyConfigured(): no fallback, unlike clientFor() ---
    $tier = static fn (bool $enabled, string $provider = '', string $name = '') => [
        'enabled' => $enabled, 'provider' => $provider, 'name' => $name,
        'input_price_per_million' => 10.0, 'cached_input_price_per_million' => null, 'output_price_per_million' => 20.0,
    ];
    $realRouter = new ModelRouter([
        'timeout_seconds' => 30,
        'output_tokens' => 256,
        'anthropic' => ['api_key' => 'sk-ant-fixture', 'base_url' => 'http://127.0.0.1:1'],
        'openai' => ['api_key' => '', 'base_url' => 'http://127.0.0.1:1'],
        'ollama' => ['url' => 'http://127.0.0.1:1'],
        'tiers' => [
            'frontier' => $tier(true, 'anthropic', 'claude-test-fixture'),
            'cheap' => $tier(false),
            'in_house' => $tier(false),
        ],
    ], $app->container()->get(\LjHoliday\App\Agent\Artifacts\ArtifactGeneratorRegistry::class));
    $check($realRouter->isDirectlyConfigured(ModelTier::Frontier), 'isDirectlyConfigured is true for a tier that is actually enabled and configured');
    $check(!$realRouter->isDirectlyConfigured(ModelTier::Cheap), 'isDirectlyConfigured is false for a disabled tier, even though clientFor() would fall back to frontier for it');
    $check($realRouter->clientFor(ModelTier::Cheap)->name() === 'anthropic', 'clientFor() itself still falls back for the exact same disabled tier -- the two methods disagree on purpose');
} finally {
    $cleanup();
    proc_terminate($openAiProcess);
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Functional area tests passed.\n");
