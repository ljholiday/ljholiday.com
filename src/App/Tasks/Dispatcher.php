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
    private const LOCK_NAME = 'ljholiday:dispatcher';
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
        $lock = $this->db->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([self::LOCK_NAME]);
        if ((int) $lock->fetchColumn() !== 1) {
            return ['ran' => 0, 'failed' => 0, 'skipped_suspended' => false];
        }

        try {
            $this->queue->reclaimStale(self::STALE_MINUTES);

            $suspended = $this->settings->isSuspended();
            $categories = $suspended ? ['fulfillment'] : TaskQueue::CATEGORIES;
            $tasks = $this->queue->claimBatch($categories, self::BATCH_LIMIT);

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
        } finally {
            $release = $this->db->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([self::LOCK_NAME]);
        }
    }

    /** @param array<string, mixed> $task */
    private function runOne(array $task): bool
    {
        $id = (int) $task['id'];
        $type = (string) $task['task_type'];
        $attempts = (int) $task['attempts'] + 1;
        $maxAttempts = (int) $task['max_attempts'];
        $handler = $this->handlers[$type] ?? null;

        if ($handler === null) {
            $this->queue->retryOrFail($id, $maxAttempts, $maxAttempts, "No handler registered for task type: {$type}");
            $this->activity->record(
                category: 'task',
                summary: "Task #{$id} ({$type}) has no registered handler and was marked failed.",
                subjectType: 'task',
                subjectId: (string) $id,
                level: 'error',
                requiresOwnerAttention: true,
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
                requiresOwnerAttention: !$willRetry,
            );

            return false;
        }
    }
}
