<?php

declare(strict_types=1);

/**
 * Phase 13: the five independent functional areas (acquisition, market_research,
 * product_development, business_strategy, site_maintenance) and their own reasoning
 * schedule, failure streak and share of the daily AI budget -- replacing the single
 * cross-objective reasoning loop's "whatever the model picks" allocation.
 */

use LjHoliday\App\Agent\AgentActionExecutor;
use LjHoliday\App\Agent\AgentProposalRepository;
use LjHoliday\App\Agent\AgentService;
use LjHoliday\App\Agent\FunctionalAreaBudget;
use LjHoliday\App\Agent\FunctionalAreaRepository;
use LjHoliday\App\Agent\ModelRouter;
use LjHoliday\App\Agent\ModelTier;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\AdministrativeExpenseRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;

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
$budget = $app->container()->get(FunctionalAreaBudget::class);

$originalAreas = $areas->all();
$originalDailyBudget = $settings->get('ai_daily_budget_cents', '0');
$originalSuspended = $settings->isSuspended();
$originalTotalCapital = $settings->get('total_operating_capital_cents', '0');

$cleanup = static function () use ($pdo, $areas, $originalAreas, $settings, $originalDailyBudget, $originalSuspended, $originalTotalCapital): void {
    foreach ($originalAreas as $area) {
        $pdo->prepare(
            'UPDATE functional_areas SET allocation_percent = ?, consecutive_failure_count = ?, last_failure_reason = ?, last_reasoned_at = ?, last_reallocated_at = ?, last_reallocation_rationale = ? WHERE area_key = ?',
        )->execute([
            $area['allocation_percent'], $area['consecutive_failure_count'], $area['last_failure_reason'],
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
    // --- 1. Seeded areas sum to 100 and cover exactly the five known keys ---
    $check(count($originalAreas) === 5, 'exactly five functional areas are seeded');
    $sum = round(array_sum(array_map(static fn (array $a): float => (float) $a['allocation_percent'], $originalAreas)), 2);
    $check($sum === 100.00, 'the seeded allocation percentages sum to exactly 100');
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

    // --- 3. reallocate(): validates presence of all five keys, their sum, and a non-empty rationale ---
    $missingKeyThrew = false;
    try {
        $areas->reallocate(['acquisition' => 100.0], 'incomplete');
    } catch (DomainException $error) {
        $missingKeyThrew = str_contains($error->getMessage(), 'missing percentages');
    }
    $check($missingKeyThrew, 'reallocate() refuses a set missing any of the five known area keys');

    $badSumThrew = false;
    try {
        $areas->reallocate([
            'acquisition' => 50.0, 'market_research' => 20.0, 'product_development' => 20.0,
            'business_strategy' => 10.0, 'site_maintenance' => 10.0, // sums to 110
        ], 'does not sum to 100');
    } catch (DomainException $error) {
        $badSumThrew = str_contains($error->getMessage(), 'sum to exactly 100');
    }
    $check($badSumThrew, 'reallocate() refuses a set that does not sum to exactly 100');

    $emptyRationaleThrew = false;
    try {
        $areas->reallocate([
            'acquisition' => 45.0, 'market_research' => 20.0, 'product_development' => 20.0,
            'business_strategy' => 10.0, 'site_maintenance' => 5.0,
        ], '   ');
    } catch (DomainException $error) {
        $emptyRationaleThrew = str_contains($error->getMessage(), 'rationale');
    }
    $check($emptyRationaleThrew, 'reallocate() refuses an empty rationale');

    $areas->reallocate([
        'acquisition' => 60.0, 'market_research' => 15.0, 'product_development' => 15.0,
        'business_strategy' => 5.0, 'site_maintenance' => 5.0,
    ], 'acquisition underperformed its allocation; testing reallocation');
    $reallocated = $areas->find('acquisition');
    $check((float) $reallocated['allocation_percent'] === 60.0, 'reallocate() actually persists the new percentage');
    $check($reallocated['last_reallocation_rationale'] === 'acquisition underperformed its allocation; testing reallocation', 'reallocate() persists its own rationale');
    $check($reallocated['last_reallocated_at'] !== null, 'reallocate() stamps when it happened');

    // Restore a known allocation for the budget arithmetic below, independent of the above reallocation test.
    $areas->reallocate([
        'acquisition' => 40.0, 'market_research' => 20.0, 'product_development' => 20.0,
        'business_strategy' => 10.0, 'site_maintenance' => 10.0,
    ], 'reset for budget arithmetic test');

    // --- 4. FunctionalAreaBudget: this area's own share of today's budget, minus what it has already spent ---
    $settings->set('ai_daily_budget_cents', '1000'); // $10.00/day
    $acquisitionArea = $areas->find('acquisition'); // 40% => 400 cents
    $check(abs($budget->remainingTodayCents($acquisitionArea) - 400.0) < 0.0001, 'an area with nothing spent today has its full allocated share remaining');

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
