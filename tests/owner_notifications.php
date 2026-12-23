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
// Every owner_notification.* task id this run itself creates, by exact id only -- a direct
// enqueue()/record() return value, or AgentReasoningHandler's/the six-hourly and daily
// handlers' own "what did my last call create" getters -- never a before/after diff over the
// shared table, which an unrelated concurrent notification (a real cron tick, a real webhook)
// could land inside and be swept up by, and never content matching, which an unrelated real
// occurrence of the exact same condition could equally produce. Section 7 below verifies this
// directly: a simulated unrelated notification, sharing the exact same message text as one of
// this test's own, must survive this test's cleanup untouched.
$ownOwnerNotificationTaskIds = [];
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

    $needsAttentionTaskId = $activity->record(
        category: 'test',
        summary: "{$marker}: needs attention",
        subjectType: 'test_subject',
        subjectId: '42',
        level: 'error',
        detail: ['marker' => $marker],
        requiresOwnerAttention: true,
    );
    $check($needsAttentionTaskId !== null, 'a requiresOwnerAttention=true entry enqueues an immediate notification task');
    if ($needsAttentionTaskId !== null) {
        $ownOwnerNotificationTaskIds[] = $needsAttentionTaskId;
        $immediateTask = $pdo->prepare('SELECT * FROM tasks WHERE id = ?');
        $immediateTask->execute([$needsAttentionTaskId]);
        $immediateTask = $immediateTask->fetch();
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

    $reasoner->handle([]);
    $firstDepletedTaskId = $reasoner->lastCapitalDepletedNotificationTaskId();
    $check($firstDepletedTaskId !== null, 'reaching the total operating-capital ceiling during scheduled reasoning notifies the owner once');
    $check($settings->get('capital_depleted_notified_for') === (string) $proposals->costAllTimeCents(), 'the notified-for ceiling value is recorded');
    if ($firstDepletedTaskId !== null) {
        $ownOwnerNotificationTaskIds[] = $firstDepletedTaskId;
    }

    // --- Verification: an unrelated, genuinely concurrent notification -- simulating a real
    // occurrence that is not this test's own, sharing the exact same message text a real one
    // would at this exact ceiling value -- must survive this test's cleanup untouched (checked
    // near the end of the file, after the finally block runs). Proves cleanup is scoped by
    // exact id, never by content a real unrelated occurrence could equally produce, nor by a
    // before/after window a real one could land inside. ---
    $unrelatedNotificationSummary = "Operating capital is depleted at the current ceiling of {$proposals->costAllTimeCents()} cents.";
    $unrelatedTaskId = $activity->record(
        category: 'system',
        summary: $unrelatedNotificationSummary,
        level: 'error',
        requiresOwnerAttention: true,
    );
    $check($unrelatedTaskId !== null && $unrelatedTaskId !== $firstDepletedTaskId, 'the simulated unrelated notification is a genuinely different task row');

    // Reasoning again at the exact same ceiling must not notify a second time. Reset this
    // objective's cooldown first, so this call reliably reaches the ceiling check again
    // regardless of which objective (this one or another real one, if due) triggered the
    // first notification.
    $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$objectiveId]);
    $reasoner->handle([]);
    $check($reasoner->lastCapitalDepletedNotificationTaskId() === null, 'reasoning again at the same ceiling does not notify a second time (dedup)');

    // Changing the ceiling to a new value (still exhausted) resets the dedup and notifies again.
    $settings->set('total_operating_capital_cents', (string) ($proposals->costAllTimeCents() + 0.01));
    $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$objectiveId]);
    $reasoner->handle([]);
    $thirdDepletedTaskId = $reasoner->lastCapitalDepletedNotificationTaskId();
    $check($thirdDepletedTaskId !== null, 'raising the ceiling to any new value resets the dedup and notifies again if still exhausted');
    if ($thirdDepletedTaskId !== null) {
        $ownOwnerNotificationTaskIds[] = $thirdDepletedTaskId;
    }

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
    ], $app->container()->get(\LjHoliday\App\Agent\Artifacts\ArtifactGeneratorRegistry::class));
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
        $app->container()->get(\LjHoliday\App\Agent\ResearchEvidenceRepository::class),
        $settings,
        $app->container()->get(\LjHoliday\App\Business\AdministrativeExpenseRepository::class),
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

    $originalProviderUnavailableNotified = $settings->get('provider_unavailable_notified');
    $settings->set('provider_unavailable_notified', '0');
    $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$objectiveId]);

    $brokenReasoner->handle([]);
    $firstProviderTaskId = $brokenReasoner->lastProviderUnavailableNotificationTaskId();
    $check($firstProviderTaskId !== null, 'an unconfigured provider notifies the owner once during scheduled reasoning');
    $check($settings->get('provider_unavailable_notified') === '1', 'the provider-unavailable notice is flagged, for dedup');
    if ($firstProviderTaskId !== null) {
        $ownOwnerNotificationTaskIds[] = $firstProviderTaskId;
    }

    $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$objectiveId]);
    $brokenReasoner->handle([]);
    $check($brokenReasoner->lastProviderUnavailableNotificationTaskId() === null, 'reasoning again while still unconfigured does not notify a second time (dedup)');

    // Simulates the real clear-on-success path (exercised directly in AgentReasoningHandler's
    // own try block, not reachable from here without a real provider) to confirm dedup keys
    // off this flag and genuinely resets, rather than ever being a one-time, permanent notice.
    $settings->set('provider_unavailable_notified', '0');
    $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$objectiveId]);
    $brokenReasoner->handle([]);
    $resetProviderTaskId = $brokenReasoner->lastProviderUnavailableNotificationTaskId();
    $check($resetProviderTaskId !== null, 'clearing the flag (as a real successful reasoning cycle does) lets a later outage notify again');
    if ($resetProviderTaskId !== null) {
        $ownOwnerNotificationTaskIds[] = $resetProviderTaskId;
    }

    // --- 3c. Capital depletion and provider unavailability are identified independently when
    // both are true at once in the same reasoning cycle -- checkCapitalIndependently() runs
    // unconditionally at the top of handle(), before the per-objective loop ever resolves (or
    // fails to resolve) a provider, so neither condition can mask the other regardless of which
    // is checked first. The ceiling is set to exactly the current committed total, via the same
    // formula checkCapitalIndependently() itself uses, so depletion is guaranteed regardless of
    // timing rather than inferred from an earlier scenario's leftover state. ---
    $administrativeExpenses = $app->container()->get(\LjHoliday\App\Business\AdministrativeExpenseRepository::class);
    $exactCommittedTotal = $proposals->committedTotalCents()
        + (float) $ledger->totalsExcludingSources(['shelfpress', 'provenance_disclosure'])['expense_cents']
        + $administrativeExpenses->totalCents();
    $settings->set('total_operating_capital_cents', (string) $exactCommittedTotal);
    $settings->set('capital_depleted_notified_for', '__owner-notif-test-sentinel-simultaneous__');
    $settings->set('provider_unavailable_notified', '0');
    $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$objectiveId]);

    $brokenReasoner->handle([]);
    $simultaneousDepletedTaskId = $brokenReasoner->lastCapitalDepletedNotificationTaskId();
    $simultaneousProviderTaskId = $brokenReasoner->lastProviderUnavailableNotificationTaskId();
    $check($simultaneousDepletedTaskId !== null, 'depleted capital is identified even when the provider is also unavailable in the same cycle');
    $check($simultaneousProviderTaskId !== null, 'provider unavailability is identified even when capital is also depleted in the same cycle');
    $check($simultaneousDepletedTaskId !== $simultaneousProviderTaskId, 'the two conditions are recorded as two distinct notifications, not one shared row');
    if ($simultaneousDepletedTaskId !== null) {
        $ownOwnerNotificationTaskIds[] = $simultaneousDepletedTaskId;
    }
    if ($simultaneousProviderTaskId !== null) {
        $ownOwnerNotificationTaskIds[] = $simultaneousProviderTaskId;
    }

    if ($originalProviderUnavailableNotified === null) {
        $pdo->prepare("DELETE FROM operational_settings WHERE setting_key = 'provider_unavailable_notified'")->execute();
    } else {
        $settings->set('provider_unavailable_notified', $originalProviderUnavailableNotified);
    }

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
        $sixHourlyHandler->handle([]);
        $sixHourlyNextRunTaskId = $sixHourlyHandler->lastEnqueuedTaskId();
        $sent = glob($spoolDir . '/*.eml');
        $check(count($sent) === 1 && str_contains(file_get_contents($sent[0]), 'Commercial progress and expenditure'), 'the six-hourly handler sends the commercial progress report');
        array_map('unlink', $sent);
        $check($sixHourlyNextRunTaskId !== null, 'the six-hourly handler re-enqueues its own next run');
        if ($sixHourlyNextRunTaskId !== null) {
            $ownOwnerNotificationTaskIds[] = $sixHourlyNextRunTaskId;
        }

        $dailyHandler = new OwnerNotificationDailyHandler($testNotifications, $queue, $ledger, $activity, $settings);
        $dailyHandler->handle([]);
        $dailyNextRunTaskId = $dailyHandler->lastEnqueuedTaskId();
        $sent = glob($spoolDir . '/*.eml');
        $check(count($sent) === 1 && str_contains(file_get_contents($sent[0]), 'Financial and operational summary'), 'the daily handler sends the financial and operational summary');
        array_map('unlink', $sent);
        $check($dailyNextRunTaskId !== null, 'the daily handler re-enqueues its own next run');
        if ($dailyNextRunTaskId !== null) {
            $ownOwnerNotificationTaskIds[] = $dailyNextRunTaskId;
        }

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
    $ownOwnerNotificationTaskIds[] = $failingTaskId;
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
    // The capital-depleted/provider-unavailable scenarios' own activity_log rows are
    // deliberately left in place: they are permanent audit-trail entries, never dispatched or
    // sent to anyone by themselves (only the owner_notification.* task row, cleaned by exact id
    // below, is ever actionable), the same category of historical signal this suite already
    // leaves behind elsewhere. $unrelatedTaskId's matching row is the one exception, cleaned
    // explicitly below by its own exact, literal content after the survival check confirms it
    // was never touched by this cleanup.
    if (isset($failingTaskId)) {
        $pdo->prepare("DELETE FROM activity_log WHERE subject_type = 'task' AND subject_id = ?")->execute([(string) $failingTaskId]);
    }
    // Every owner_notification.* task row this run itself created, identified by its exact id
    // as it was captured above -- never by when it happened to appear, so a row some other,
    // genuinely unrelated process created in the same window (a real webhook, a real cron run)
    // is never at risk of being swept away with it.
    if ($ownOwnerNotificationTaskIds !== []) {
        $placeholders = implode(',', array_fill(0, count($ownOwnerNotificationTaskIds), '?'));
        $pdo->prepare("DELETE FROM tasks WHERE id IN ({$placeholders})")->execute(array_values(array_unique($ownOwnerNotificationTaskIds)));
    }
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

// Verification: the simulated unrelated notification, sharing the exact same message text as
// this test's own first capital-depleted notification, must have survived every cleanup step
// above untouched -- proving cleanup never acted on content or timing, only on the exact ids
// this test itself tracked. Checked after the finally block has already run its cleanup.
if (isset($unrelatedTaskId)) {
    $unrelatedTaskStatus = $pdo->prepare('SELECT COUNT(*) FROM tasks WHERE id = ?');
    $unrelatedTaskStatus->execute([$unrelatedTaskId]);
    $check((int) $unrelatedTaskStatus->fetchColumn() === 1, 'an unrelated concurrent notification task survives this test\'s cleanup untouched');

    $unrelatedLogStatus = $pdo->prepare(
        "SELECT COUNT(*) FROM activity_log WHERE summary = ? AND requires_owner_attention = 1",
    );
    $unrelatedLogStatus->execute([$unrelatedNotificationSummary]);
    $check((int) $unrelatedLogStatus->fetchColumn() >= 1, 'the unrelated notification\'s activity_log entry survives this test\'s cleanup untouched');

    // This artifact was fabricated purely for the verification above and has no real
    // counterpart to protect; removed now, by its own exact task id and the exact literal text
    // this test itself constructed, so the shared database is left exactly as it was found.
    $pdo->prepare('DELETE FROM tasks WHERE id = ?')->execute([$unrelatedTaskId]);
    $pdo->prepare('DELETE FROM activity_log WHERE summary = ? AND requires_owner_attention = 1')
        ->execute([$unrelatedNotificationSummary]);
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Owner notification tests passed.\n");
