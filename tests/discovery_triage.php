<?php

declare(strict_types=1);

/**
 * Phase 13e: DiscoveryTriageHandler, the hourly cheap-tier classification pass over discoveries
 * still awaiting triage, against a real loopback fixture standing in for OpenAI -- no network
 * access, no real credential. Exercises both verdicts, the proposal's own functional_area/
 * model_tier tagging, the ModelRouter::isDirectlyConfigured() skip (never a silent fallback to
 * frontier), the functional-area budget skip, and the handler's own self-perpetuation.
 */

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

$fixtureDir = sys_get_temp_dir() . '/ljholiday-discovery-triage-' . bin2hex(random_bytes(8));
mkdir($fixtureDir);
$port = $findPort();
$fixtureProcess = proc_open(
    ['php', '-S', "127.0.0.1:{$port}", '-t', __DIR__ . '/fixtures', __DIR__ . '/fixtures/openai-server.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    null,
    ['LJHOLIDAY_FIXTURE_DIR' => $fixtureDir],
);
if (!is_resource($fixtureProcess)) {
    fwrite(STDERR, "Could not start the OpenAI fixture server.\n");
    exit(1);
}
$waitForPort($port);

// Set before bootstrap/app.php reads config/config.php, so the container's own real
// ModelRouter/AgentService -- not a hand-built stand-in -- actually resolves a cheap tier
// pointed at the loopback fixture, with real, owner-verified pricing.
$_ENV['OPENAI_API_KEY'] = 'sk-openai-fixture';
$_ENV['OPENAI_API_BASE'] = "http://127.0.0.1:{$port}";
$_ENV['MODEL_CHEAP_ENABLED'] = 'true';
$_ENV['MODEL_CHEAP_PROVIDER'] = 'openai';
$_ENV['MODEL_CHEAP_NAME'] = 'gpt-test-fixture';
$_ENV['MODEL_CHEAP_INPUT_PRICE_PER_MILLION'] = '0.10';
$_ENV['MODEL_CHEAP_CACHED_INPUT_PRICE_PER_MILLION'] = '0.01';
$_ENV['MODEL_CHEAP_OUTPUT_PRICE_PER_MILLION'] = '0.50';

use LjHoliday\App\Agent\AgentProposalRepository;
use LjHoliday\App\Agent\AgentService;
use LjHoliday\App\Agent\FunctionalAreaBudget;
use LjHoliday\App\Agent\FunctionalAreaRepository;
use LjHoliday\App\Agent\ModelRouter;
use LjHoliday\App\Business\BusinessRepository;
use LjHoliday\App\Business\DiscoveryRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Tasks\Handlers\DiscoveryTriageHandler;
use LjHoliday\App\Tasks\TaskQueue;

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

$respond = static function (array $response, int $status = 200) use ($fixtureDir): void {
    file_put_contents($fixtureDir . '/response.json', json_encode($response, JSON_THROW_ON_ERROR));
    file_put_contents($fixtureDir . '/status.txt', (string) $status);
};
$proposalResponse = static function (array $proposal, int $inputTokens = 50, int $outputTokens = 20): array {
    return [
        'model' => 'gpt-test-fixture',
        'output_text' => json_encode($proposal, JSON_THROW_ON_ERROR),
        'usage' => ['input_tokens' => $inputTokens, 'output_tokens' => $outputTokens, 'input_tokens_details' => ['cached_tokens' => 0]],
        'status' => 'completed',
    ];
};

$businesses = $app->container()->get(BusinessRepository::class);
$discoveries = $app->container()->get(DiscoveryRepository::class);
$areas = $app->container()->get(FunctionalAreaRepository::class);
$proposals = $app->container()->get(AgentProposalRepository::class);
$settings = $app->container()->get(OperationalSettings::class);
$queue = $app->container()->get(TaskQueue::class);
$handler = $app->container()->get(DiscoveryTriageHandler::class);

$businessSlug = 'test_triage_' . bin2hex(random_bytes(6));
$createdBusinessId = null;
$createdDiscoveryIds = [];
$originalDailyBudget = $settings->get('ai_daily_budget_cents', '0');
$originalAcquisitionArea = $areas->find('acquisition');

$insertDiscovery = static function (int $businessId, string $expressedProblem) use ($pdo): int {
    $externalPostId = 'triage-test-' . bin2hex(random_bytes(6));
    $statement = $pdo->prepare(
        "INSERT INTO discoveries (business_id, platform_key, external_post_id, external_url, author_handle, expressed_problem)
         VALUES (?, 'forum', ?, ?, 'prospect', ?)",
    );
    $statement->execute([$businessId, $externalPostId, "https://example.test/{$externalPostId}", $expressedProblem]);

    return (int) $pdo->lastInsertId();
};

$cleanup = static function () use (
    &$createdBusinessId, &$createdDiscoveryIds, $pdo, $settings, $areas,
    $originalDailyBudget, $originalAcquisitionArea, $fixtureDir, $fixtureProcess,
): void {
    foreach ($createdDiscoveryIds as $id) {
        $pdo->prepare('DELETE FROM discoveries WHERE id = ?')->execute([$id]);
    }
    // Every triage call this test made is real, settled cost against acquisition's own
    // functional_area -- left in place, it would wrongly count as today's real spend for every
    // later test (functional_areas.php in particular) that assumes a clean budget.
    $pdo->prepare("DELETE FROM agent_proposals WHERE task_type = 'acquisition.discovery_triage'")->execute();
    if ($createdBusinessId !== null) {
        $pdo->prepare('DELETE FROM businesses WHERE id = ?')->execute([$createdBusinessId]);
    }
    $settings->set('ai_daily_budget_cents', (string) $originalDailyBudget);
    if ($originalAcquisitionArea !== null) {
        $pdo->prepare(
            'UPDATE functional_areas SET consecutive_failure_count = ?, last_failure_reason = ? WHERE area_key = ?',
        )->execute([$originalAcquisitionArea['consecutive_failure_count'], $originalAcquisitionArea['last_failure_reason'], 'acquisition']);
    }
    $keepId = $pdo->query("SELECT MIN(id) FROM tasks WHERE task_type = 'acquisition.discovery_triage' AND status = 'pending'")->fetchColumn();
    if ($keepId !== false && $keepId !== null) {
        $pdo->prepare("DELETE FROM tasks WHERE task_type = 'acquisition.discovery_triage' AND status = 'pending' AND id != ?")->execute([$keepId]);
    }
    if (is_resource($fixtureProcess)) {
        proc_terminate($fixtureProcess);
        proc_close($fixtureProcess);
    }
    array_map('unlink', glob($fixtureDir . '/*') ?: []);
    @rmdir($fixtureDir);
};

try {
    $createdBusinessId = $businessId = $businesses->create($businessSlug, 'Test Triage Business', 'https://example.test');

    // --- A discarded verdict removes the discovery from frontier's attention entirely ---
    $createdDiscoveryIds[] = $discardedId = $insertDiscovery($businessId, 'test-triage: totally unrelated spam link');
    $respond($proposalResponse(['action_type' => 'triage_discovery', 'action_payload' => ['discovery_id' => $discardedId, 'verdict' => 'discarded'], 'rationale' => 'No real commercial signal.']));
    $handler->handle([]);
    $afterDiscard = $discoveries->find($discardedId);
    $check($afterDiscard['triage_status'] === 'discarded', 'a discarded verdict is recorded on the discovery\'s own triage_status');
    $check($afterDiscard['status'] === 'irrelevant', 'a discarded verdict also moves status straight to irrelevant, in the same action');

    // --- A promising verdict leaves status alone, simply flagging it for frontier's attention ---
    $createdDiscoveryIds[] = $promisingId = $insertDiscovery($businessId, 'test-triage: genuinely looking for exactly this kind of product');
    $respond($proposalResponse(['action_type' => 'triage_discovery', 'action_payload' => ['discovery_id' => $promisingId, 'verdict' => 'promising'], 'rationale' => 'Real commercial signal.']));
    $handler->handle([]);
    $afterPromising = $discoveries->find($promisingId);
    $check($afterPromising['triage_status'] === 'promising', 'a promising verdict is recorded on the discovery\'s own triage_status');
    $check($afterPromising['status'] === 'new', 'a promising verdict leaves status at new -- it is not itself an evaluation');

    // --- The resulting proposal is tagged with the cheap tier and acquisition's own area, not a guess ---
    $triageProposal = current(array_filter(
        $proposals->recent(20),
        static fn (array $p): bool => $p['task_type'] === 'acquisition.discovery_triage',
    ));
    $check(
        $triageProposal !== false && $triageProposal['model_tier'] === 'cheap' && $triageProposal['functional_area'] === 'acquisition',
        'a triage proposal is tagged with the cheap model tier and the acquisition functional area',
    );

    // --- ModelRouter::isDirectlyConfigured() false: the sweep skips entirely, never falling back to frontier ---
    $createdDiscoveryIds[] = $unconfiguredId = $insertDiscovery($businessId, 'test-triage: should not be touched while cheap is unconfigured');
    $disabledRouter = new ModelRouter(
        [
            'timeout_seconds' => 30, 'output_tokens' => 512, 'image_tokens_per_image' => 1500,
            'anthropic' => ['api_key' => '', 'base_url' => ''],
            'openai' => ['api_key' => '', 'base_url' => ''],
            'ollama' => ['url' => ''],
            'tiers' => [
                'frontier' => ['enabled' => false, 'provider' => '', 'name' => '', 'input_price_per_million' => 0.0, 'cached_input_price_per_million' => null, 'output_price_per_million' => 0.0],
                'cheap' => ['enabled' => false, 'provider' => '', 'name' => '', 'input_price_per_million' => 0.0, 'cached_input_price_per_million' => null, 'output_price_per_million' => 0.0],
                'in_house' => ['enabled' => false, 'provider' => '', 'name' => '', 'input_price_per_million' => 0.0, 'cached_input_price_per_million' => null, 'output_price_per_million' => 0.0],
            ],
        ],
        $app->container()->get(\LjHoliday\App\Agent\Artifacts\ArtifactGeneratorRegistry::class),
    );
    $check(!$disabledRouter->isDirectlyConfigured(\LjHoliday\App\Agent\ModelTier::Cheap), 'isDirectlyConfigured(Cheap) is false when the cheap tier is not enabled');
    $disabledAgent = new AgentService(
        $disabledRouter,
        $proposals,
        $app->container()->get(\LjHoliday\App\Agent\AgentActionExecutor::class),
        $settings,
        $app->container()->get(\LjHoliday\App\Business\ActivityLog::class),
        $app->container()->get(\LjHoliday\App\Business\LedgerRepository::class),
        $app->container()->get(\LjHoliday\App\Business\AdministrativeExpenseRepository::class),
    );
    $unconfiguredHandler = new DiscoveryTriageHandler($discoveries, $disabledAgent, $disabledRouter, $areas, $app->container()->get(FunctionalAreaBudget::class), $queue);
    $unconfiguredHandler->handle([]);
    $check($discoveries->find($unconfiguredId)['triage_status'] === 'pending', 'the sweep skips entirely while the cheap tier is not directly configured, never falling back to frontier');

    // --- The acquisition area's own share of today's AI budget, once exhausted, also skips the sweep ---
    $createdDiscoveryIds[] = $budgetExhaustedId = $insertDiscovery($businessId, 'test-triage: should not be touched once the area budget is exhausted');
    $spentTodayForAcquisition = $proposals->costTodayCentsForArea('acquisition');
    $settings->set('ai_daily_budget_cents', (string) ($spentTodayForAcquisition / (((float) $originalAcquisitionArea['allocation_percent']) / 100.0)));
    $respond($proposalResponse(['action_type' => 'triage_discovery', 'action_payload' => ['discovery_id' => $budgetExhaustedId, 'verdict' => 'discarded'], 'rationale' => 'n/a']));
    $handler->handle([]);
    $check($discoveries->find($budgetExhaustedId)['triage_status'] === 'pending', 'the sweep skips entirely once acquisition\'s own share of today\'s AI budget is exhausted');
    $settings->set('ai_daily_budget_cents', (string) $originalDailyBudget);

    // That discovery is still pending, so this final handle() call also exercises the real
    // container handler against it, proving the earlier skip was the budget check, not something
    // structurally broken.
    $respond($proposalResponse(['action_type' => 'triage_discovery', 'action_payload' => ['discovery_id' => $budgetExhaustedId, 'verdict' => 'discarded'], 'rationale' => 'n/a']));
    $tasksBefore = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE task_type = 'acquisition.discovery_triage' AND status = 'pending'")->fetchColumn();
    $handler->handle([]);
    $tasksAfter = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE task_type = 'acquisition.discovery_triage' AND status = 'pending'")->fetchColumn();
    $check($discoveries->find($budgetExhaustedId)['triage_status'] === 'discarded', 'once budget is restored, the same discovery is triaged normally on the next scheduled run');
    $check($tasksAfter > $tasksBefore, 'the triage handler re-enqueues its own next run every time it is called, same as the other self-perpetuating handlers');
} finally {
    $cleanup();
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Discovery triage tests passed.\n");
