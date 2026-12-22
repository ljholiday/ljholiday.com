<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks;

use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\OperationalSettings;
use PDO;
use Throwable;

/**
 * The single cron entry point's engine: reclaims stale locks, honors the global suspension
 * flag, then claims and runs due tasks with per-task retry and backoff.
 */
final class Dispatcher
{
    /**
     * Public so a local test (tests/support.php's acquireSharedTestLock()) can hold this exact
     * lock for its whole critical section, not a separately-named one: operational_settings and
     * tasks are shared, global state, and the only thing that actually keeps an ordinary local
     * worker (a developer's own `queue:work`, or production cron) from acting on a test's
     * temporarily-enabled settings or claiming its pending tasks is contending on this same
     * lock, from a different connection, exactly as two ordinary dispatcher runs already do.
     */
    public const LOCK_NAME = 'ljholiday:dispatcher';

    private const BATCH_LIMIT = 25;
    private const STALE_MINUTES = 10;

    /** @param array<string, TaskHandler> $handlers keyed by TaskHandler::type() */
    public function __construct(
        private readonly PDO $db,
        private readonly TaskQueue $queue,
        private readonly OperationalSettings $settings,
        private readonly ActivityLog $activity,
        private readonly array $handlers,
    ) {
    }

    /** @return array{ran: int, failed: int, skipped_suspended: bool} */
    public function run(): array
    {
        // A test that already holds this lock on this exact connection (acquireSharedTestLock())
        // is itself the outer critical section; GET_LOCK is not reference-counted, so acquiring
        // and releasing it again here would let a second, unrelated process in between this
        // call and the test's next one. Detect that case by comparing the lock's holder to this
        // connection's own id, and simply run without touching the lock at all.
        $holderStatement = $this->db->prepare('SELECT IS_USED_LOCK(?)');
        $holderStatement->execute([self::LOCK_NAME]);
        $holder = $holderStatement->fetchColumn();
        $connectionId = (int) $this->db->query('SELECT CONNECTION_ID()')->fetchColumn();
        if ($holder !== false && $holder !== null && (int) $holder === $connectionId) {
            return $this->runLocked();
        }

        $lock = $this->db->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([self::LOCK_NAME]);
        if ((int) $lock->fetchColumn() !== 1) {
            return ['ran' => 0, 'failed' => 0, 'skipped_suspended' => false];
        }

        try {
            return $this->runLocked();
        } finally {
            $release = $this->db->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([self::LOCK_NAME]);
        }
    }

    /** @return array{ran: int, failed: int, skipped_suspended: bool} */
    private function runLocked(): array
    {
        $this->queue->reclaimStale(self::STALE_MINUTES);

        $suspended = $this->settings->isSuspended();
        $categories = $suspended ? ['fulfillment'] : TaskQueue::CATEGORIES;
        $tasks = $this->queue->claimBatch($categories, array_keys($this->handlers), self::BATCH_LIMIT);

        $ran = 0;
        $failed = 0;
        foreach ($tasks as $task) {
            if ($this->runOne($task)) {
                $ran++;
            } else {
                $failed++;
            }
        }

        return ['ran' => $ran, 'failed' => $failed, 'skipped_suspended' => $suspended];
    }

    /** @param array<string, mixed> $task */
    private function runOne(array $task): bool
    {
        $id = (int) $task['id'];
        $type = (string) $task['task_type'];
        $attempts = (int) $task['attempts'] + 1;
        $maxAttempts = (int) $task['max_attempts'];
        $handler = $this->handlers[$type] ?? null;
        // A failed owner-notification task must never itself trigger another owner
        // notification: requiresOwnerAttention=true is exactly what enqueues one
        // (ActivityLog::record()), and a notification task that keeps failing for any reason
        // -- a broken mail transport, a bug in the handler itself, a missing registration --
        // would otherwise recurse without bound. Its failure is still recorded and visible in
        // the activity log either way; it simply never re-triggers this same mechanism.
        $isOwnerNotification = str_starts_with($type, 'owner_notification.');

        if ($handler === null) {
            $this->queue->retryOrFail($id, $maxAttempts, $maxAttempts, "No handler registered for task type: {$type}");
            $this->activity->record(
                category: 'task',
                summary: "Task #{$id} ({$type}) has no registered handler and was marked failed.",
                subjectType: 'task',
                subjectId: (string) $id,
                level: 'error',
                requiresOwnerAttention: !$isOwnerNotification,
            );

            return false;
        }

        try {
            $payload = json_decode((string) $task['payload'], true, flags: JSON_THROW_ON_ERROR);
            $handler->handle($payload);
            $this->queue->markDone($id);

            return true;
        } catch (Throwable $error) {
            $willRetry = $this->queue->retryOrFail($id, $attempts, $maxAttempts, $error->getMessage());
            $this->activity->record(
                category: 'task',
                summary: $willRetry
                    ? "Task #{$id} ({$type}) failed attempt {$attempts}/{$maxAttempts}; retrying."
                    : "Task #{$id} ({$type}) failed permanently after {$attempts} attempt(s).",
                subjectType: 'task',
                subjectId: (string) $id,
                level: $willRetry ? 'warning' : 'error',
                detail: ['error' => $error->getMessage()],
                requiresOwnerAttention: !$willRetry && !$isOwnerNotification,
            );

            return false;
        }
    }
}
