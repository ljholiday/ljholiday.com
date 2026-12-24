<?php

declare(strict_types=1);

/**
 * Exercises a functional-area reasoning handler's automatic area-blocking behavior against a
 * real loopback Anthropic fixture: a functional area whose own scheduled reasoning fails three
 * cycles in a row is blocked automatically (no further reasoning attempted for it, no further
 * spend reserved against it) and the owner is notified, while an independent area that
 * succeeds in the same run is never touched, and a global condition (suspension) never counts
 * toward any area's own failure streak.
 * Also confirms the real model/token/cost detail a truncated response already reported survives
 * onto the failed agent_proposals row, rather than being discarded the way settleFailedCall()
 * used to discard everything but cost_cents.
 */

use LjHoliday\App\Agent\AgentProposalRepository;
use LjHoliday\App\Agent\FunctionalAreaRepository;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Tasks\Handlers\BusinessStrategyReasoningHandler;
use LjHoliday\App\Tasks\Handlers\MarketResearchReasoningHandler;
use LjHoliday\App\Tasks\Handlers\ProductDevelopmentReasoningHandler;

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
$areas = $app->container()->get(FunctionalAreaRepository::class);
$proposals = $app->container()->get(AgentProposalRepository::class);
$activity = $app->container()->get(ActivityLog::class);

$blockedTaskType = 'agent.reason.business_strategy';
$healthyTaskType = 'agent.reason.market_research';
$suspendedTaskType = 'agent.reason.product_development';

$originalSuspended = $settings->isSuspended();
$originalDailyBudget = $settings->get('ai_daily_budget_cents', '0');
$originalTotalCapital = $settings->get('total_operating_capital_cents', '0');
$originalAreas = [
    'business_strategy' => $areas->find('business_strategy'),
    'market_research' => $areas->find('market_research'),
    'product_development' => $areas->find('product_development'),
];
$settings->resume();
$settings->set('ai_daily_budget_cents', '100000');
$settings->set('total_operating_capital_cents', '1000000');

$resetArea = static function (string $areaKey) use ($pdo): void {
    $pdo->prepare(
        'UPDATE functional_areas SET last_reasoned_at = NULL, consecutive_failure_count = 0, last_failure_reason = NULL WHERE area_key = ?',
    )->execute([$areaKey]);
};
$clearCooldown = static function (string $areaKey) use ($pdo): void {
    $pdo->prepare('UPDATE functional_areas SET last_reasoned_at = NULL WHERE area_key = ?')->execute([$areaKey]);
};

$cleanup = static function () use (
    $pdo, $blockedTaskType, $healthyTaskType, $suspendedTaskType, $settings,
    $originalSuspended, $originalDailyBudget, $originalTotalCapital, $originalAreas,
): void {
    $pdo->prepare('DELETE FROM agent_proposals WHERE task_type IN (?, ?, ?)')
        ->execute([$blockedTaskType, $healthyTaskType, $suspendedTaskType]);
    foreach ($originalAreas as $areaKey => $original) {
        if ($original === null) {
            continue;
        }
        $pdo->prepare(
            'UPDATE functional_areas SET last_reasoned_at = ?, consecutive_failure_count = ?, last_failure_reason = ? WHERE area_key = ?',
        )->execute([$original['last_reasoned_at'], $original['consecutive_failure_count'], $original['last_failure_reason'], $areaKey]);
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
    $blockedReasoner = $app->container()->get(BusinessStrategyReasoningHandler::class);
    $healthyReasoner = $app->container()->get(MarketResearchReasoningHandler::class);
    $suspendedReasoner = $app->container()->get(ProductDevelopmentReasoningHandler::class);

    // --- 1. A functional area whose own reasoning fails 3 cycles in a row is blocked
    // automatically, preventing further spend on it, with the owner notified ---
    $resetArea('business_strategy');

    $respond($truncatedResponse());
    $blockedReasoner->handle([]);
    $afterFirst = $areas->find('business_strategy');
    $check((int) $afterFirst['consecutive_failure_count'] === 1, 'the first reasoning failure records a streak of 1 without blocking the area');

    $clearCooldown('business_strategy');
    $respond($truncatedResponse());
    $blockedReasoner->handle([]);
    $afterSecond = $areas->find('business_strategy');
    $check((int) $afterSecond['consecutive_failure_count'] === 2, 'a second consecutive failure advances the streak to 2');

    $clearCooldown('business_strategy');
    $respond($truncatedResponse(inputTokens: 700, outputTokens: 256));
    $blockedReasoner->handle([]);
    $afterThird = $areas->find('business_strategy');
    $check((int) $afterThird['consecutive_failure_count'] === 3, 'the third consecutive reasoning failure reaches exactly a streak of 3');
    $check(
        is_string($afterThird['last_failure_reason']) && str_contains($afterThird['last_failure_reason'], 'max_tokens'),
        'the recorded failure reason names the real termination reason the provider reported',
    );

    $blockNotification = $pdo->prepare(
        "SELECT * FROM tasks WHERE task_type = 'owner_notification.immediate' ORDER BY id DESC LIMIT 1",
    );
    $blockNotification->execute();
    $blockNotification = $blockNotification->fetch();
    $check($blockNotification !== false, 'blocking a functional area notifies the owner');
    if ($blockNotification !== false) {
        $payload = json_decode((string) $blockNotification['payload'], true);
        $check(
            is_array($payload) && is_string($payload['summary'] ?? null) && str_contains($payload['summary'], 'business_strategy')
                && str_contains($payload['summary'], 'automatically paused'),
            'the owner notification names the exact area that was automatically paused',
        );
        $check($blockNotification['category'] === 'fulfillment', 'the auto-block owner notification is enqueued as an immediate task, same as any other owner-attention event');
    }

    // The real model/token/cost detail the truncated response already reported must survive
    // onto the failed proposal row -- settleFailedCall() used to overwrite everything but
    // cost_cents with blank/zero values regardless of what the provider actually returned.
    $failedProposal = $pdo->prepare(
        "SELECT * FROM agent_proposals WHERE task_type = ? AND status = 'failed' ORDER BY id DESC LIMIT 1",
    );
    $failedProposal->execute([$blockedTaskType]);
    $failedProposal = $failedProposal->fetch();
    $check($failedProposal !== false, 'the failed reasoning call left a settled agent_proposals row');
    if ($failedProposal !== false) {
        $check($failedProposal['model'] === 'claude-test-fixture', 'the failed proposal preserves the real model the provider reported, not a blank string');
        $check((int) $failedProposal['prompt_tokens'] === 700, 'the failed proposal preserves the real prompt token count the provider reported');
        $check((int) $failedProposal['completion_tokens'] === 256, 'the failed proposal preserves the real completion token count the provider reported');
        $check((float) $failedProposal['cost_cents'] > 0, 'the failed proposal preserves the real incurred cost');
        $check($failedProposal['functional_area'] === 'business_strategy', 'the failed proposal is tagged with the area that produced it');
    }

    // A cycle after blocking must not reconsider this area at all -- its streak and
    // last_reasoned_at stay exactly as they were at the moment it was blocked, and no new
    // agent_proposals row (success or failure) is produced for it.
    $proposalCountBeforeRetry = (int) $pdo->query("SELECT COUNT(*) FROM agent_proposals WHERE task_type = '{$blockedTaskType}'")->fetchColumn();
    $clearCooldown('business_strategy');
    $respond($okResponse(['action_type' => 'note', 'action_payload' => ['summary' => 'should never be reached'], 'rationale' => 'n/a']));
    $blockedReasoner->handle([]);
    $afterBlockedAgain = $areas->find('business_strategy');
    $proposalCountAfterRetry = (int) $pdo->query("SELECT COUNT(*) FROM agent_proposals WHERE task_type = '{$blockedTaskType}'")->fetchColumn();
    $check(
        (int) $afterBlockedAgain['consecutive_failure_count'] === 3 && $afterBlockedAgain['last_reasoned_at'] === null,
        'a cycle after blocking never reconsiders the blocked area -- its streak is untouched and last_reasoned_at (just cleared) is never set again',
    );
    $check($proposalCountAfterRetry === $proposalCountBeforeRetry, 'a blocked area produces no further agent_proposals rows at all');

    // --- 2. An independent functional area is never affected by another area's failures or
    // its automatic blocking, and a successful cycle resets its own streak to zero ---
    $resetArea('market_research');
    $pdo->prepare("UPDATE functional_areas SET consecutive_failure_count = 2 WHERE area_key = 'market_research'")->execute();

    $respond($okResponse(['action_type' => 'note', 'action_payload' => ['summary' => 'healthy area reasoning succeeded'], 'rationale' => 'n/a']));
    $healthyReasoner->handle([]);
    $healthyAfterSuccess = $areas->find('market_research');
    $check((int) $healthyAfterSuccess['consecutive_failure_count'] === 0, 'a successful reasoning cycle resets this area\'s own failure streak to zero');

    $stillBlocked = $areas->find('business_strategy');
    $check((int) $stillBlocked['consecutive_failure_count'] === 3, 'the first area remains blocked while an independent area reasons successfully in the same run');

    // --- 3. A global condition (suspension) never counts toward any area's own streak: every
    // area would hit the exact same wall, so it is not evidence about this one's own
    // reasoning quality. ---
    $resetArea('product_development');
    $settings->suspend();
    $suspendedReasoner->handle([]);
    $afterSuspended = $areas->find('product_development');
    $check(
        (int) $afterSuspended['consecutive_failure_count'] === 0,
        'a reasoning cycle skipped entirely due to suspension never increments an area\'s own failure streak',
    );
    $settings->resume();
} finally {
    $cleanup();
    proc_terminate($process);
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Agent reasoning failure tracking tests passed.\n");
