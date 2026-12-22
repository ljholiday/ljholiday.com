<?php

declare(strict_types=1);

// The depleted-operating-capital scenario below needs AgentService::act() to resolve a
// configured reasoning provider client before it ever reaches the budget check it's testing
// (ModelRouter::clientFor() runs first in AgentService::act(), unconditionally) -- real local
// dev has no AI credential configured at all. These must be set before bootstrap/app.php is
// required. No server is started: propose() (the only call that would actually reach the
// network) is never reached, since reserve() throws before act() calls it.
$_ENV['AI_API_KEY'] = 'sk-ant-owner-notification-test-fixture';
$_ENV['AI_API_BASE'] = 'http://127.0.0.1:1';
$_ENV['AI_MODEL'] = 'claude-test-fixture';
$_ENV['AI_INPUT_PRICE_CENTS_PER_1K'] = '1';
$_ENV['AI_OUTPUT_PRICE_CENTS_PER_1K'] = '2';

use LjHoliday\App\Agent\ObjectiveRepository;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\OwnerNotificationService;
use LjHoliday\App\Communications\Mailer;
use LjHoliday\App\Tasks\Handlers\AgentReasoningHandler;
use LjHoliday\App\Tasks\Handlers\OwnerNotificationDailyHandler;
use LjHoliday\App\Tasks\Handlers\OwnerNotificationImmediateHandler;
use LjHoliday\App\Tasks\Handlers\OwnerNotificationSixHourlyHandler;
use LjHoliday\App\Tasks\Dispatcher;
use LjHoliday\App\Tasks\TaskQueue;

/**
 * Exercises owner reporting end to end against the real ljholiday database: ActivityLog's
 * auto-enqueue of an immediate notification whenever requiresOwnerAttention is true (covering
 * "critical failures" and "required owner intervention" for every existing call site, with no
 * change of its own needed), the depleted-operating-capital notification and its dedup, and
 * the three task handlers actually composing and sending mail. No network access and no real
 * credential: mail is sent to a local spool directory (Mailer's own test transport), never
 * mail() -- OWNER_NOTIFICATION_EMAIL stays unconfigured in this environment either way.
 *
 * "First sale" (FulfillmentService::fulfillFromSession()) is not exercised here: this shared
 * dev database already has real revenue history from months of other suites, so
 * isFirstEverRevenue() can only honestly be checked for consistency with the real count below,
 * never forced true without destroying real data. The wiring itself is a direct code read
 * (FulfillmentService.php), not a gap in coverage worth fabricating a scenario for.
 */

$app = require dirname(__DIR__) . '/bootstrap/app.php';
require __DIR__ . '/support.php';
refuseInProduction($app);
$pdo = $app->container()->get(PDO::class);
acquireSharedTestLock($pdo);
$ownerNotificationWatermark = ownerNotificationTaskWatermark($pdo);

$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        $failures[] = $message;
    }
};

$queue = $app->container()->get(TaskQueue::class);
$activity = $app->container()->get(ActivityLog::class);
$settings = $app->container()->get(OperationalSettings::class);
$ledger = $app->container()->get(LedgerRepository::class);
$objectives = $app->container()->get(ObjectiveRepository::class);
$proposals = $app->container()->get(\LjHoliday\App\Agent\AgentProposalRepository::class);

$marker = 'owner-notif-test-' . bin2hex(random_bytes(8));
$createdObjectiveIds = [];
$originalTotalCapital = $settings->get('total_operating_capital_cents', '0');
$originalDailyBudget = $settings->get('ai_daily_budget_cents', '0');
$originalNotifiedFor = $settings->get('capital_depleted_notified_for');
$originalSuspended = $settings->isSuspended();
$settings->resume();

try {
    // --- 1. isFirstEverRevenue() matches the real count, whatever it is ---
    $actualRevenueCount = (int) $pdo->query("SELECT COUNT(*) FROM ledger_entries WHERE entry_type = 'revenue'")->fetchColumn();
    $check($ledger->isFirstEverRevenue() === ($actualRevenueCount === 1), 'isFirstEverRevenue() reflects the real revenue-entry count');

    // --- 2. ActivityLog::record() enqueues an immediate owner notification exactly when
    // requiresOwnerAttention is true, with the event's own detail in the payload ---
    $tasksBefore = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE task_type = 'owner_notification.immediate'")->fetchColumn();
    $activity->record(category: 'test', summary: "{$marker}: routine, no attention needed");
    $afterRoutine = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE task_type = 'owner_notification.immediate'")->fetchColumn();
    $check($afterRoutine === $tasksBefore, 'a routine activity_log entry (requiresOwnerAttention=false) enqueues no notification task');

    $activity->record(
        category: 'test',
        summary: "{$marker}: needs attention",
        subjectType: 'test_subject',
        subjectId: '42',
        level: 'error',
        detail: ['marker' => $marker],
        requiresOwnerAttention: true,
    );
    $afterCritical = $pdo->prepare(
        "SELECT * FROM tasks WHERE task_type = 'owner_notification.immediate' ORDER BY id DESC LIMIT 1",
    );
    $afterCritical->execute();
    $immediateTask = $afterCritical->fetch();
    $check($immediateTask !== false, 'a requiresOwnerAttention=true entry enqueues an immediate notification task');
    if ($immediateTask !== false) {
        $payload = json_decode($immediateTask['payload'], true, flags: JSON_THROW_ON_ERROR);
        $check($payload['summary'] === "{$marker}: needs attention", 'the enqueued task carries the real summary');
        $check($payload['detail']['marker'] === $marker, 'the enqueued task carries the real detail');
        $check($immediateTask['category'] === 'fulfillment', 'the immediate notification task is category fulfillment, so it runs even while suspended');
    }

    // --- 3. Depleted operating capital: notified once per distinct ceiling value, via the
    // real scheduled-reasoning path, with no AI provider call needed -- reserve() refuses
    // before any provider is ever contacted. ---
    $settings->set('capital_depleted_notified_for', '__owner-notif-test-sentinel__');
    $settings->set('ai_daily_budget_cents', '100000'); // plenty of daily headroom: isolate the total-capital ceiling specifically
    $settings->set('total_operating_capital_cents', (string) $proposals->costAllTimeCents());

    $objectiveId = $objectives->create("{$marker}: depleted-capital scenario", 1);
    $createdObjectiveIds[] = $objectiveId;

    $reasoner = $app->container()->get(AgentReasoningHandler::class);
    $depletedLogBefore = (int) $pdo->query(
        "SELECT COUNT(*) FROM activity_log WHERE summary LIKE 'Operating capital is depleted%'",
    )->fetchColumn();

    $reasoner->handle([]);

    $depletedLogAfter = (int) $pdo->query(
        "SELECT COUNT(*) FROM activity_log WHERE summary LIKE 'Operating capital is depleted%'",
    )->fetchColumn();
    $check($depletedLogAfter === $depletedLogBefore + 1, 'reaching the total operating-capital ceiling during scheduled reasoning notifies the owner once');
    $check($settings->get('capital_depleted_notified_for') === (string) $proposals->costAllTimeCents(), 'the notified-for ceiling value is recorded');

    // Reasoning again at the exact same ceiling must not notify a second time. Reset this
    // objective's cooldown first, so this call reliably reaches the ceiling check again
    // regardless of which objective (this one or another real one, if due) triggered the
    // first notification.
    $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$objectiveId]);
    $reasoner->handle([]);
    $depletedLogAfterSecond = (int) $pdo->query(
        "SELECT COUNT(*) FROM activity_log WHERE summary LIKE 'Operating capital is depleted%'",
    )->fetchColumn();
    $check($depletedLogAfterSecond === $depletedLogAfter, 'reasoning again at the same ceiling does not notify a second time (dedup)');

    // Changing the ceiling to a new value (still exhausted) resets the dedup and notifies again.
    $settings->set('total_operating_capital_cents', (string) ($proposals->costAllTimeCents() + 0.01));
    $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$objectiveId]);
    $reasoner->handle([]);
    $depletedLogAfterThird = (int) $pdo->query(
        "SELECT COUNT(*) FROM activity_log WHERE summary LIKE 'Operating capital is depleted%'",
    )->fetchColumn();
    $check($depletedLogAfterThird === $depletedLogAfter + 1, 'raising the ceiling to any new value resets the dedup and notifies again if still exhausted');

    // --- 3b. An unconfigured AI provider is itself a notified, deduplicated owner-attention
    // event, not a buried per-objective warning: UnavailableAiProvider::estimateMaxCostCents()
    // throws before AgentService::act() ever reaches reserve(), so without this, the capital
    // ceiling above could never be detected either while the provider is also unresolvable. A
    // second AgentReasoningHandler is built here with a deliberately unconfigured ModelRouter
    // in place of the container's (real, working) one -- everything else real and shared. ---
    $unconfiguredTierConfig = [
        'enabled' => false, 'provider' => '', 'name' => '',
        'input_price_per_million' => 10.0, 'cached_input_price_per_million' => null, 'output_price_per_million' => 20.0,
    ];
    $brokenRouter = new \LjHoliday\App\Agent\ModelRouter([
        'timeout_seconds' => 30,
        'output_tokens' => 256,
        'anthropic' => ['api_key' => '', 'base_url' => 'http://127.0.0.1:1'],
        'openai' => ['api_key' => '', 'base_url' => 'http://127.0.0.1:1'],
        'ollama' => ['url' => 'http://127.0.0.1:1'],
        'tiers' => ['frontier' => $unconfiguredTierConfig, 'cheap' => $unconfiguredTierConfig, 'in_house' => $unconfiguredTierConfig],
    ]);
    $brokenAgentService = new \LjHoliday\App\Agent\AgentService(
        $brokenRouter,
        $proposals,
        $app->container()->get(\LjHoliday\App\Agent\AgentActionExecutor::class),
        $settings,
        $activity,
        $ledger,
        $app->container()->get(\LjHoliday\App\Business\AdministrativeExpenseRepository::class),
    );
    $brokenReasoner = new AgentReasoningHandler(
        $objectives,
        $app->container()->get(\LjHoliday\App\Agent\OpportunityRepository::class),
        $proposals,
        $brokenAgentService,
        $queue,
        $activity,
        $ledger,
        $app->container()->get(\LjHoliday\App\Business\ProductRepository::class),
        $app->container()->get(\LjHoliday\App\Agent\ProspectRepository::class),
        $app->container()->get(\LjHoliday\App\Agent\ResearchEvidenceRepository::class),
        $settings,
    );

    $originalProviderUnavailableNotified = $settings->get('provider_unavailable_notified');
    $settings->set('provider_unavailable_notified', '0');
    $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$objectiveId]);

    $providerLogBefore = (int) $pdo->query(
        "SELECT COUNT(*) FROM activity_log WHERE summary LIKE 'No AI reasoning provider is configured%'",
    )->fetchColumn();
    $brokenReasoner->handle([]);
    $providerLogAfter = (int) $pdo->query(
        "SELECT COUNT(*) FROM activity_log WHERE summary LIKE 'No AI reasoning provider is configured%'",
    )->fetchColumn();
    $check($providerLogAfter === $providerLogBefore + 1, 'an unconfigured provider notifies the owner once during scheduled reasoning');
    $check($settings->get('provider_unavailable_notified') === '1', 'the provider-unavailable notice is flagged, for dedup');

    $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$objectiveId]);
    $brokenReasoner->handle([]);
    $providerLogAfterSecond = (int) $pdo->query(
        "SELECT COUNT(*) FROM activity_log WHERE summary LIKE 'No AI reasoning provider is configured%'",
    )->fetchColumn();
    $check($providerLogAfterSecond === $providerLogAfter, 'reasoning again while still unconfigured does not notify a second time (dedup)');

    // Simulates the real clear-on-success path (exercised directly in AgentReasoningHandler's
    // own try block, not reachable from here without a real provider) to confirm dedup keys
    // off this flag and genuinely resets, rather than ever being a one-time, permanent notice.
    $settings->set('provider_unavailable_notified', '0');
    $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$objectiveId]);
    $brokenReasoner->handle([]);
    $providerLogAfterReset = (int) $pdo->query(
        "SELECT COUNT(*) FROM activity_log WHERE summary LIKE 'No AI reasoning provider is configured%'",
    )->fetchColumn();
    $check($providerLogAfterReset === $providerLogAfter + 1, 'clearing the flag (as a real successful reasoning cycle does) lets a later outage notify again');

    if ($originalProviderUnavailableNotified === null) {
        $pdo->prepare("DELETE FROM operational_settings WHERE setting_key = 'provider_unavailable_notified'")->execute();
    } else {
        $settings->set('provider_unavailable_notified', $originalProviderUnavailableNotified);
    }
    $pdo->prepare("DELETE FROM activity_log WHERE summary LIKE 'No AI reasoning provider is configured%' AND occurred_at >= NOW() - INTERVAL 1 MINUTE")->execute();

    // --- 4. The three handlers actually compose and send real mail, to a local spool file,
    // using a directly-constructed OwnerNotificationService (not the container's, which has no
    // configured owner address in this environment) -- the same substitution pattern this
    // codebase already uses elsewhere to keep a real transport without a real network call. ---
    $spoolDir = sys_get_temp_dir() . '/ljholiday-owner-notif-test-' . bin2hex(random_bytes(8));
    mkdir($spoolDir);

    try {
        $testMailer = new Mailer(['mail_spool' => $spoolDir, 'mail_envelope_from' => '']);
        $testNotifications = new OwnerNotificationService($testMailer, $activity, 'owner-test@example.com', 'info@ljholiday.com');

        $immediateHandler = new OwnerNotificationImmediateHandler($testNotifications);
        $immediateHandler->handle(['summary' => "{$marker}: immediate test", 'level' => 'critical', 'category' => 'test']);
        $sent = glob($spoolDir . '/*.eml');
        $check(count($sent) === 1, 'the immediate handler sends exactly one email');
        $check($sent !== [] && str_contains(file_get_contents($sent[0]), "{$marker}: immediate test"), 'the immediate email body contains the real summary');
        array_map('unlink', $sent);

        $sixHourlyHandler = new OwnerNotificationSixHourlyHandler(
            $testNotifications,
            $queue,
            $settings,
            $proposals,
            $ledger,
            $app->container()->get(\LjHoliday\App\Business\AdministrativeExpenseRepository::class),
            $objectives,
            $app->container()->get(\LjHoliday\App\Agent\OpportunityRepository::class),
        );
        $tasksBeforeSixHourly = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE task_type = 'owner_notification.six_hourly'")->fetchColumn();
        $sixHourlyHandler->handle([]);
        $sent = glob($spoolDir . '/*.eml');
        $check(count($sent) === 1 && str_contains(file_get_contents($sent[0]), 'Commercial progress and expenditure'), 'the six-hourly handler sends the commercial progress report');
        array_map('unlink', $sent);
        $tasksAfterSixHourly = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE task_type = 'owner_notification.six_hourly'")->fetchColumn();
        $check($tasksAfterSixHourly === $tasksBeforeSixHourly + 1, 'the six-hourly handler re-enqueues its own next run');

        $dailyHandler = new OwnerNotificationDailyHandler($testNotifications, $queue, $ledger, $activity, $settings);
        $tasksBeforeDaily = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE task_type = 'owner_notification.daily'")->fetchColumn();
        $dailyHandler->handle([]);
        $sent = glob($spoolDir . '/*.eml');
        $check(count($sent) === 1 && str_contains(file_get_contents($sent[0]), 'Financial and operational summary'), 'the daily handler sends the financial and operational summary');
        array_map('unlink', $sent);
        $tasksAfterDaily = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE task_type = 'owner_notification.daily'")->fetchColumn();
        $check($tasksAfterDaily === $tasksBeforeDaily + 1, 'the daily handler re-enqueues its own next run');

        // --- 5. A blank owner address sends nothing and reports failure, never an exception ---
        $unconfigured = new OwnerNotificationService($testMailer, $activity, '', 'info@ljholiday.com');
        $check($unconfigured->send('subject', 'body') === false, 'sending with no configured owner address returns false rather than throwing');
        $check(glob($spoolDir . '/*.eml') === [], 'nothing is sent when no owner address is configured');
    } finally {
        array_map('unlink', glob($spoolDir . '/*.eml') ?: []);
        rmdir($spoolDir);
    }

    // --- 6. A failing transport never recurses. OwnerNotificationService::send() never lets
    // Mailer's own exception escape, and records the failure without requiresOwnerAttention;
    // and a real owner_notification.immediate task that fails permanently through Dispatcher,
    // for any reason, never enqueues a successor of its own, which is Dispatcher's own
    // structural guard (never conditioned on which handler or failure reason). ---
    $brokenMailer = new Mailer(['mail_spool' => '/nonexistent-ljholiday-owner-notification-test-spool', 'mail_envelope_from' => '']);
    $brokenNotifications = new OwnerNotificationService($brokenMailer, $activity, 'owner-test@example.com', 'info@ljholiday.com');

    $ownerLogBefore = (int) $pdo->query(
        "SELECT COUNT(*) FROM activity_log WHERE category = 'system' AND summary LIKE 'Owner notification%could not be sent%'",
    )->fetchColumn();
    $immediateTaskCountBefore = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE task_type = 'owner_notification.immediate'")->fetchColumn();

    $sentDuringFailure = $brokenNotifications->send("{$marker}: transport failure test", 'body');
    $check($sentDuringFailure === false, 'a broken transport makes send() return false rather than throwing');

    $ownerLogAfter = (int) $pdo->query(
        "SELECT COUNT(*) FROM activity_log WHERE category = 'system' AND summary LIKE 'Owner notification%could not be sent%'",
    )->fetchColumn();
    $check($ownerLogAfter === $ownerLogBefore + 1, 'a broken transport is recorded in the activity log');

    $immediateTaskCountAfter = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE task_type = 'owner_notification.immediate'")->fetchColumn();
    $check($immediateTaskCountAfter === $immediateTaskCountBefore, 'a broken transport never enqueues another owner notification task -- no recursion at the service level');

    // Full integration, via Dispatcher's own structural guard rather than the service's: a
    // real owner_notification.immediate task that fails permanently for a reason that has
    // nothing to do with the mail transport (OwnerNotificationService::send() already never
    // throws, per above) must still never enqueue a successor. Dispatcher's guard is keyed on
    // the task type alone, not on why it failed -- a deliberately-throwing handler stands in
    // for any such reason, a bug in the handler's own logic included.
    $throwingHandler = new class implements \LjHoliday\App\Tasks\TaskHandler {
        public function type(): string
        {
            return 'owner_notification.immediate';
        }

        public function handle(array $payload): void
        {
            throw new \RuntimeException('forced test failure, unrelated to the mail transport');
        }
    };
    $failingTaskId = $queue->enqueue('owner_notification.immediate', ['summary' => "{$marker}: dispatcher recursion test"], 'fulfillment');
    $pdo->prepare('UPDATE tasks SET max_attempts = 1 WHERE id = ?')->execute([$failingTaskId]);

    $dispatcher = new Dispatcher($pdo, $queue, $settings, $activity, ['owner_notification.immediate' => $throwingHandler]);
    $immediateTaskCountBeforeDispatch = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE task_type = 'owner_notification.immediate'")->fetchColumn();
    $dispatcher->run();

    $failingTaskStatus = $pdo->prepare('SELECT status FROM tasks WHERE id = ?');
    $failingTaskStatus->execute([$failingTaskId]);
    $check($failingTaskStatus->fetchColumn() === 'failed', 'the forced-failing task is itself correctly marked failed');

    $immediateTaskCountAfterDispatch = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE task_type = 'owner_notification.immediate'")->fetchColumn();
    $check($immediateTaskCountAfterDispatch === $immediateTaskCountBeforeDispatch, 'a permanently-failed owner_notification task enqueues no successor through the real Dispatcher');
} finally {
    foreach ($createdObjectiveIds as $id) {
        $pdo->prepare('DELETE FROM objectives WHERE id = ?')->execute([$id]);
    }
    $pdo->prepare("DELETE FROM activity_log WHERE summary LIKE ?")->execute(['%' . $marker . '%']);
    $pdo->prepare("DELETE FROM activity_log WHERE summary LIKE 'Operating capital is depleted%' AND occurred_at >= NOW() - INTERVAL 1 MINUTE")->execute();
    if (isset($failingTaskId)) {
        $pdo->prepare("DELETE FROM activity_log WHERE subject_type = 'task' AND subject_id = ?")->execute([(string) $failingTaskId]);
    }
    // Every owner_notification.* row this run created, whatever it was for -- the real
    // six-hourly/daily handlers were called directly above and re-enqueue their own next run
    // each time, which the narrower marker-based deletes above never touched.
    sweepOwnerNotificationTasksSince($pdo, $ownerNotificationWatermark);
    $settings->set('total_operating_capital_cents', $originalTotalCapital);
    $settings->set('ai_daily_budget_cents', $originalDailyBudget);
    if ($originalSuspended) {
        $settings->suspend();
    } else {
        $settings->resume();
    }
    if ($originalNotifiedFor === null) {
        $pdo->prepare("DELETE FROM operational_settings WHERE setting_key = 'capital_depleted_notified_for'")->execute();
    } else {
        $settings->set('capital_depleted_notified_for', $originalNotifiedFor);
    }
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Owner notification tests passed.\n");
