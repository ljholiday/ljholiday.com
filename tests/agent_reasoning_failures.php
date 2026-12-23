<?php

declare(strict_types=1);

/**
 * Exercises AgentReasoningHandler's automatic objective-blocking behavior against a real
 * loopback Anthropic fixture: an objective whose own scheduled reasoning fails three cycles in
 * a row is blocked automatically (no further spend reserved against it) and the owner is
 * notified, while an independent objective that succeeds in the same cycle is never touched.
 * Also confirms the real model/token/cost detail a truncated response already reported survives
 * onto the failed agent_proposals row, rather than being discarded the way settleFailedCall()
 * used to discard everything but cost_cents.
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
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\App\Tasks\Handlers\AgentReasoningHandler;
use LjHoliday\App\Tasks\TaskQueue;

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
$fixtureDir = sys_get_temp_dir() . '/ljholiday-reasoning-failures-' . bin2hex(random_bytes(8));
mkdir($fixtureDir);
$port = $findPort();
$process = proc_open(
    ['php', '-S', "127.0.0.1:{$port}", '-t', __DIR__ . '/fixtures', __DIR__ . '/fixtures/anthropic-server.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    null,
    ['LJHOLIDAY_FIXTURE_DIR' => $fixtureDir],
);
if (!is_resource($process)) {
    fwrite(STDERR, "Could not start the Anthropic fixture server.\n");
    exit(1);
}
$waitForPort($port);

$_ENV['AI_API_KEY'] = 'sk-ant-reasoning-failures-fixture';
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

$respond = static function (array $response, int $status = 200) use ($fixtureDir): void {
    file_put_contents($fixtureDir . '/response.json', json_encode($response, JSON_THROW_ON_ERROR));
    file_put_contents($fixtureDir . '/status.txt', (string) $status);
};
$truncatedResponse = static function (int $inputTokens = 500, int $outputTokens = 256): array {
    return [
        'model' => 'claude-test-fixture',
        'content' => [['type' => 'text', 'text' => '{"action_type":"']],
        'usage' => ['input_tokens' => $inputTokens, 'output_tokens' => $outputTokens],
        'stop_reason' => 'max_tokens',
    ];
};
$okResponse = static function (array $proposal, int $inputTokens = 100, int $outputTokens = 50): array {
    return [
        'model' => 'claude-test-fixture',
        'content' => [['type' => 'text', 'text' => json_encode($proposal, JSON_THROW_ON_ERROR)]],
        'usage' => ['input_tokens' => $inputTokens, 'output_tokens' => $outputTokens],
        'stop_reason' => 'end_turn',
    ];
};

$settings = $app->container()->get(OperationalSettings::class);
$objectives = $app->container()->get(ObjectiveRepository::class);
$proposals = $app->container()->get(AgentProposalRepository::class);
$activity = $app->container()->get(ActivityLog::class);
$ledger = $app->container()->get(LedgerRepository::class);
$queue = $app->container()->get(TaskQueue::class);

$taskType = 'objective.step'; // the real task type AgentReasoningHandler::reasonAbout() invokes AgentService::act() under
$originalSuspended = $settings->isSuspended();
$originalDailyBudget = $settings->get('ai_daily_budget_cents', '0');
$originalTotalCapital = $settings->get('total_operating_capital_cents', '0');
$settings->resume();
$settings->set('ai_daily_budget_cents', '100000');
$settings->set('total_operating_capital_cents', '1000000');

$blockedObjectiveId = null;
$healthyObjectiveId = null;

$cleanup = static function () use (
    $pdo, $taskType, $settings, $originalSuspended, $originalDailyBudget, $originalTotalCapital,
    &$blockedObjectiveId, &$healthyObjectiveId,
): void {
    $pdo->prepare('DELETE FROM agent_proposals WHERE task_type = ?')->execute([$taskType]);
    foreach ([$blockedObjectiveId, $healthyObjectiveId] as $id) {
        if ($id !== null) {
            $pdo->prepare('DELETE FROM objectives WHERE id = ?')->execute([$id]);
        }
    }
    $settings->set('ai_daily_budget_cents', $originalDailyBudget);
    $settings->set('total_operating_capital_cents', $originalTotalCapital);
    if ($originalSuspended) {
        $settings->suspend();
    } else {
        $settings->resume();
    }
};

try {
    $router = $app->container()->get(ModelRouter::class);
    $agent = new AgentService(
        $router,
        $proposals,
        $app->container()->get(AgentActionExecutor::class),
        $settings,
        $activity,
        $ledger,
        $app->container()->get(AdministrativeExpenseRepository::class),
    );
    $reasoner = new AgentReasoningHandler(
        $objectives,
        $app->container()->get(OpportunityRepository::class),
        $proposals,
        $agent,
        $queue,
        $activity,
        $ledger,
        $app->container()->get(ProductRepository::class),
        $app->container()->get(ResearchEvidenceRepository::class),
        $settings,
        $app->container()->get(AdministrativeExpenseRepository::class),
        $app->container()->get(\LjHoliday\App\Agent\Artifacts\ArtifactGeneratorRegistry::class),
        $app->container()->get(\LjHoliday\App\Business\SiteRepository::class),
        $app->container()->get(\LjHoliday\App\Business\WebsiteInspectionRepository::class),
        $app->container()->get(\LjHoliday\App\Business\ProductPresentationRepository::class),
        $app->container()->get(\LjHoliday\App\Business\EngineeringTicketRepository::class),
        $app->container()->get(\LjHoliday\App\Business\PageViewRepository::class),
        $app->container()->get(\LjHoliday\App\Commerce\OrderRepository::class),
        $app->container()->get(\LjHoliday\App\Business\BusinessRepository::class),
        $app->container()->get(\LjHoliday\App\Business\SocialAccountRepository::class),
        $app->container()->get(\LjHoliday\App\Business\DiscoveryRepository::class),
        $app->container()->get(\LjHoliday\App\Business\CampaignRepository::class),
        $app->container()->get(\LjHoliday\App\Business\CommunityRepository::class),
        $app->container()->get(\LjHoliday\App\Business\ReferralRepository::class),
    );

    // --- 1. An objective whose own reasoning fails 3 cycles in a row is blocked automatically,
    // preventing further spend on it, with the owner notified by exact task id ---
    $blockedObjectiveId = $objectives->create('agent-reasoning-failures-test: will be auto-blocked', 1);

    $respond($truncatedResponse());
    $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$blockedObjectiveId]);
    $reasoner->handle([]);
    $afterFirst = $objectives->find($blockedObjectiveId);
    $check($afterFirst['status'] === 'active' && (int) $afterFirst['consecutive_failure_count'] === 1, 'the first reasoning failure records a streak of 1 without blocking the objective');
    $check($reasoner->lastObjectiveBlockedNotificationTaskId() === null, 'the first failure does not notify an auto-block (nothing was blocked yet)');

    $respond($truncatedResponse());
    $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$blockedObjectiveId]);
    $reasoner->handle([]);
    $afterSecond = $objectives->find($blockedObjectiveId);
    $check($afterSecond['status'] === 'active' && (int) $afterSecond['consecutive_failure_count'] === 2, 'a second consecutive failure advances the streak to 2, still active');

    $respond($truncatedResponse(inputTokens: 700, outputTokens: 256));
    $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$blockedObjectiveId]);
    $reasoner->handle([]);
    $afterThird = $objectives->find($blockedObjectiveId);
    $check($afterThird['status'] === 'blocked', 'the third consecutive reasoning failure automatically blocks the objective');
    $check((int) $afterThird['consecutive_failure_count'] === 3, 'the streak reaches exactly 3 at the moment of blocking');
    $check(
        is_string($afterThird['last_failure_reason']) && str_contains($afterThird['last_failure_reason'], 'max_tokens'),
        'the recorded failure reason names the real termination reason the provider reported',
    );
    $blockTaskId = $reasoner->lastObjectiveBlockedNotificationTaskId();
    $check($blockTaskId !== null, 'blocking an objective notifies the owner by exact task id');
    if ($blockTaskId !== null) {
        $blockTask = $pdo->prepare('SELECT * FROM tasks WHERE id = ?');
        $blockTask->execute([$blockTaskId]);
        $blockTask = $blockTask->fetch();
        $check($blockTask !== false && $blockTask['category'] === 'fulfillment', 'the auto-block owner notification is enqueued as an immediate task, same as any other owner-attention event');
    }

    // The real model/token/cost detail the truncated response already reported must survive
    // onto the failed proposal row -- settleFailedCall() used to overwrite everything but
    // cost_cents with blank/zero values regardless of what the provider actually returned.
    $failedProposal = $pdo->prepare(
        "SELECT * FROM agent_proposals WHERE task_type = ? AND status = 'failed' ORDER BY id DESC LIMIT 1",
    );
    $failedProposal->execute([$taskType]);
    $failedProposal = $failedProposal->fetch();
    $check($failedProposal !== false, 'the failed reasoning call left a settled agent_proposals row');
    if ($failedProposal !== false) {
        $check($failedProposal['model'] === 'claude-test-fixture', 'the failed proposal preserves the real model the provider reported, not a blank string');
        $check((int) $failedProposal['prompt_tokens'] === 700, 'the failed proposal preserves the real prompt token count the provider reported');
        $check((int) $failedProposal['completion_tokens'] === 256, 'the failed proposal preserves the real completion token count the provider reported');
        $check((float) $failedProposal['cost_cents'] > 0, 'the failed proposal preserves the real incurred cost');
    }

    // A reasoning cycle after blocking must not touch this objective again at all -- all('active')
    // no longer iterates it, so its streak and status stay exactly as they were when it was blocked.
    $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$blockedObjectiveId]);
    $reasoner->handle([]);
    $afterBlockedAgain = $objectives->find($blockedObjectiveId);
    $check(
        $afterBlockedAgain['status'] === 'blocked' && (int) $afterBlockedAgain['consecutive_failure_count'] === 3,
        'a reasoning cycle after blocking never reconsiders the blocked objective -- its streak and status are untouched',
    );

    // --- 2. An independent objective is never affected by another objective's failures or
    // its automatic blocking, and a successful cycle resets its own streak to zero ---
    $healthyObjectiveId = $objectives->create('agent-reasoning-failures-test: stays healthy', 1);
    $pdo->prepare("UPDATE objectives SET consecutive_failure_count = 2 WHERE id = ?")->execute([$healthyObjectiveId]);

    $respond($okResponse(['action_type' => 'note', 'action_payload' => ['summary' => 'healthy objective reasoning succeeded'], 'rationale' => 'n/a']));
    $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$healthyObjectiveId]);
    $reasoner->handle([]);
    $healthyAfterSuccess = $objectives->find($healthyObjectiveId);
    $check($healthyAfterSuccess['status'] === 'active', 'a second, independent objective is never blocked by the first objective\'s own failures');
    $check((int) $healthyAfterSuccess['consecutive_failure_count'] === 0, 'a successful reasoning cycle resets this objective\'s own failure streak to zero');

    $stillBlocked = $objectives->find($blockedObjectiveId);
    $check($stillBlocked['status'] === 'blocked', 'the first objective remains blocked while an independent objective reasons successfully in the same run');

    // --- 3. A global condition (suspension) never counts toward any objective's own streak:
    // every objective would hit the exact same wall, so it is not evidence about this one's
    // own reasoning quality. ---
    $thirdObjectiveId = $objectives->create('agent-reasoning-failures-test: global condition does not count', 1);
    $settings->suspend();
    $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$thirdObjectiveId]);
    $reasoner->handle([]);
    $afterSuspended = $objectives->find($thirdObjectiveId);
    $check(
        $afterSuspended['status'] === 'active' && (int) $afterSuspended['consecutive_failure_count'] === 0,
        'reasoning cycles skipped entirely due to suspension never increment an objective\'s own failure streak',
    );
    $settings->resume();
    $pdo->prepare('DELETE FROM objectives WHERE id = ?')->execute([$thirdObjectiveId]);
} finally {
    $cleanup();
    proc_terminate($process);
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Agent reasoning failure tracking tests passed.\n");
