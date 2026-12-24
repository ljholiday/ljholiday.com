<?php

declare(strict_types=1);

/**
 * Exercises Phase 1 business infrastructure against the configured LJHoliday database.
 * Creates only test-tagged rows (slug/task_type prefixed with "test-phase1") and removes
 * them again, leaving real seed data such as the shelfpress product registration untouched.
 */

use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\App\Database\Migrator;
use LjHoliday\App\Tasks\Dispatcher;
use LjHoliday\App\Tasks\Handlers\AcquisitionReasoningHandler;
use LjHoliday\App\Tasks\Handlers\IngestMailHandler;
use LjHoliday\App\Tasks\Handlers\ReconcileOrdersHandler;
use LjHoliday\App\Tasks\Handlers\ReconcileShelfpressHandler;
use LjHoliday\App\Tasks\Handlers\SendOutboundMailHandler;
use LjHoliday\App\Tasks\TaskHandler;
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

$slug = 'test-phase1-widget';
$taskOkType = 'test.phase1.ok';
$taskFailType = 'test.phase1.fail';

// Captured before anything touches it, and restored exactly afterward -- this test must never
// leave real suspension state changed regardless of what it was when the run started.
$settingsForState = new OperationalSettings($pdo);
$originalSuspended = $settingsForState->isSuspended();
$originalOwnerTimezone = $settingsForState->ownerTimezone();

$cleanup = static function () use ($pdo, $slug, $taskOkType, $taskFailType, $settingsForState, $originalSuspended, $originalOwnerTimezone): void {
    $pdo->prepare('DELETE FROM ledger_entries WHERE external_reference LIKE ?')->execute(['test-phase1-%']);
    $pdo->prepare('DELETE FROM tasks WHERE task_type IN (?, ?)')->execute([$taskOkType, $taskFailType]);
    $pdo->prepare("DELETE FROM activity_log WHERE subject_type = 'task' AND summary LIKE ?")->execute(['%test.phase1%']);
    $pdo->prepare('DELETE FROM products WHERE slug = ?')->execute([$slug]);

    if ($originalSuspended) {
        $settingsForState->suspend();
    } else {
        $settingsForState->resume();
    }
    $settingsForState->setOwnerTimezone($originalOwnerTimezone);
};

$cleanup();

try {
    // Migrations are idempotent: a second run against an already-migrated database is a no-op.
    $migrator = new Migrator($pdo, dirname(__DIR__) . '/migrations', (string) $app->config('database.migration_name_pattern'));
    $check($migrator->up() === 0, 'migrate:up is a no-op once the schema is current');

    // --- display-only owner timezone: storage itself is never affected ---
    $settingsForState->setOwnerTimezone('America/Los_Angeles');
    $check($settingsForState->ownerTimezone() === 'America/Los_Angeles', 'setOwnerTimezone() persists a valid IANA identifier');
    $invalidTimezoneThrew = false;
    try {
        $settingsForState->setOwnerTimezone('Not/A/Real/Zone');
    } catch (DomainException) {
        $invalidTimezoneThrew = true;
    }
    $check($invalidTimezoneThrew, 'setOwnerTimezone() refuses an unrecognized identifier');
    $check($settingsForState->ownerTimezone() === 'America/Los_Angeles', 'a refused timezone change leaves the previous value in place');
    $check(\LjHoliday\App\Admin\AdminLocalTime::format(null, 'UTC') === '-', 'AdminLocalTime::format() renders a missing timestamp as a plain dash, never an empty or malformed date');
    $check(
        \LjHoliday\App\Admin\AdminLocalTime::format('2026-07-04 19:00:00', 'America/Los_Angeles') === 'Jul 4, 2026 12:00 PM PDT',
        'AdminLocalTime::format() converts a stored UTC datetime to the owner\'s zone and labels it with that zone\'s own abbreviation',
    );

    $products = new ProductRepository($pdo);
    $products->create($slug, 'Test Widget', 'page', ['description' => 'Phase 1 regression fixture.']);
    $check($products->find($slug)['status'] === 'draft', 'a new product starts as draft');

    try {
        $products->create('hello', 'Nope', 'page', []);
        $check(false, 'a reserved slug must be rejected');
    } catch (DomainException) {
        $check(true, 'a reserved slug must be rejected');
    }

    try {
        $products->create($slug, 'Duplicate', 'page', []);
        $check(false, 'a duplicate slug must be rejected');
    } catch (DomainException) {
        $check(true, 'a duplicate slug must be rejected');
    }

    $products->publish($slug);
    $check($products->find($slug)['status'] === 'published', 'publish() moves a draft to published');
    $check($products->find($slug)['metadata']['description'] === 'Phase 1 regression fixture.', 'metadata round-trips through JSON');

    $products->retire($slug);
    $check($products->find($slug)['status'] === 'retired', 'retire() moves a published product to retired');

    $products->publish($slug);
    $productId = $products->find($slug)['id'];

    $ledger = new LedgerRepository($pdo);
    $firstId = $ledger->record('revenue', 1200, 'Test sale', $productId, externalReference: 'test-phase1-order-1');
    $replayId = $ledger->record('revenue', 1200, 'Test sale (replayed webhook)', $productId, externalReference: 'test-phase1-order-1');
    $check($firstId !== null, 'a new external_reference is recorded');
    $check($replayId === null, 'a replayed external_reference is not recorded twice');

    $ledger->record('expense', 300, 'Test fee', $productId, externalReference: 'test-phase1-fee-1');
    $totals = $ledger->totalsByProduct();
    $row = current(array_filter($totals, static fn (array $r) => $r['slug'] === $slug));
    $check($row !== false && $row['revenue_cents'] === 1200 && $row['expense_cents'] === 300 && $row['net_cents'] === 900, 'per-product totals attribute revenue and expense correctly');

    $queue = new TaskQueue($pdo);
    $settings = new OperationalSettings($pdo);
    $activity = new ActivityLog($pdo, $queue);
    $settings->resume();

    $okHandler = new class implements TaskHandler {
        public int $calls = 0;

        public function type(): string
        {
            return 'test.phase1.ok';
        }

        public function handle(array $payload): void
        {
            $this->calls++;
        }
    };

    // The real recurring commerce and communications tasks share this table; give them their
    // real handlers so they keep running quietly instead of registering as spurious
    // "no handler" failures here.
    $reconcileHandler = $app->container()->get(ReconcileOrdersHandler::class);
    $sendMailHandler = $app->container()->get(SendOutboundMailHandler::class);
    $ingestMailHandler = $app->container()->get(IngestMailHandler::class);
    $shelfpressHandler = $app->container()->get(ReconcileShelfpressHandler::class);
    $agentReasoningHandler = $app->container()->get(AcquisitionReasoningHandler::class);
    $myTasks = static fn (?string $status = null) => array_values(array_filter(
        $queue->all($status),
        static fn (array $t) => in_array($t['task_type'], [$taskOkType, $taskFailType], true),
    ));

    $queue->enqueue($taskOkType, [], 'discretionary');
    $dispatcher = new Dispatcher($pdo, $queue, $settings, $activity, [
        $taskOkType => $okHandler,
        $reconcileHandler->type() => $reconcileHandler,
        $sendMailHandler->type() => $sendMailHandler,
        $ingestMailHandler->type() => $ingestMailHandler,
        $shelfpressHandler->type() => $shelfpressHandler,
        $agentReasoningHandler->type() => $agentReasoningHandler,
    ]);
    $dispatcher->run();
    $check($okHandler->calls === 1, 'the matching handler is invoked exactly once');
    $check($myTasks('done') !== [] && $myTasks('done')[0]['task_type'] === $taskOkType, 'a completed task is marked done');

    // A task of a type this dispatcher has no handler for is left pending, never claimed and
    // destroyed -- the only safe behavior on a queue many different partial-handler callers
    // share (every test, like this one, registers a narrower handler set than bin/console
    // queue:work's real, complete one; claiming and failing a type you personally don't handle
    // would destroy another caller's real, unrelated recurring task the moment it happened to
    // land in the same batch -- see TaskQueue::claimBatch()).
    $unknownTaskId = $queue->enqueue($taskFailType, [], 'fulfillment');
    $dispatcher->run();
    $stillPending = current(array_filter($myTasks('pending'), static fn (array $t) => (int) $t['id'] === $unknownTaskId));
    $check($stillPending !== false, 'a task of an unhandled type is left pending, not claimed and failed');
    $pdo->prepare('DELETE FROM tasks WHERE id = ?')->execute([$unknownTaskId]);

    // Suspension holds discretionary work but must not block fulfillment of existing obligations.
    $settings->suspend();
    $discretionaryId = $queue->enqueue($taskOkType, [], 'discretionary');
    $queue->enqueue($taskOkType, [], 'fulfillment');
    $okHandler->calls = 0;
    $dispatcher->run();
    $pending = array_column($myTasks('pending'), 'status', 'id');
    $check(($pending[$discretionaryId] ?? null) === 'pending', 'suspension leaves discretionary tasks pending');
    $check($okHandler->calls === 1, 'suspension still runs fulfillment tasks');
    $settings->resume();
    $dispatcher->run();
    $check($myTasks('pending') === [], 'resuming drains the held discretionary task');
} finally {
    $cleanup();
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Business infrastructure tests passed.\n");
