<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks;

use DomainException;
use PDO;

/** Durable, lockable storage for scheduled work. */
final class TaskQueue
{
    public const CATEGORIES = ['fulfillment', 'discretionary'];

    public function __construct(private readonly PDO $db)
    {
    }

    /** @param array<string, mixed> $payload */
    public function enqueue(string $taskType, array $payload, string $category = 'discretionary', ?string $runAt = null): int
    {
        if (!in_array($category, self::CATEGORIES, true)) {
            throw new DomainException("Unknown task category: {$category}");
        }

        $statement = $this->db->prepare(
            'INSERT INTO tasks (task_type, category, payload, run_at) VALUES (?, ?, ?, COALESCE(?, NOW()))',
        );
        $statement->execute([$taskType, $category, json_encode($payload, JSON_THROW_ON_ERROR), $runAt]);

        return (int) $this->db->lastInsertId();
    }

    /** Returns tasks left stuck in 'running' by a crashed or killed process to pending. */
    public function reclaimStale(int $staleMinutes = 10): int
    {
        $statement = $this->db->prepare(
            "UPDATE tasks SET status = 'pending', locked_at = NULL
             WHERE status = 'running' AND locked_at <= NOW() - INTERVAL ? MINUTE",
        );
        $statement->execute([$staleMinutes]);

        return $statement->rowCount();
    }

    /**
     * Claims up to $limit due, pending tasks in the given categories whose type is one of
     * $taskTypes, using a compare-and-swap per row, so this remains correct even if the
     * caller's own serialization lock is ever removed.
     *
     * $taskTypes always restricts the claim to types the caller actually has a handler for --
     * never every type in the category, regardless of caller. Without this, a caller
     * constructed with only a subset of handlers (every test does this, registering only the
     * handlers its own scenario needs) could claim a real, unrelated recurring task of some
     * other type sharing the same database and queue, find it has no handler, and permanently
     * fail it (Dispatcher::runOne()'s "no handler registered" path never retries) -- breaking
     * that task's self-perpetuating chain for good, with nothing left to re-enqueue it. Leaving
     * an unclaimable task type's row untouched, for a later run that does have its handler, is
     * always correct; claiming and killing it never is.
     *
     * @param list<string> $categories
     * @param list<string> $taskTypes
     * @return list<array<string, mixed>>
     */
    public function claimBatch(array $categories, array $taskTypes, int $limit): array
    {
        if ($categories === [] || $taskTypes === []) {
            return [];
        }

        $categoryPlaceholders = implode(',', array_fill(0, count($categories), '?'));
        $typePlaceholders = implode(',', array_fill(0, count($taskTypes), '?'));
        $candidates = $this->db->prepare(
            "SELECT id FROM tasks WHERE status = 'pending' AND run_at <= NOW()
             AND category IN ({$categoryPlaceholders}) AND task_type IN ({$typePlaceholders})
             ORDER BY run_at LIMIT ?",
        );
        $position = 1;
        foreach ($categories as $category) {
            $candidates->bindValue($position++, $category);
        }
        foreach ($taskTypes as $taskType) {
            $candidates->bindValue($position++, $taskType);
        }
        $candidates->bindValue($position, $limit, PDO::PARAM_INT);
        $candidates->execute();

        $claim = $this->db->prepare("UPDATE tasks SET status = 'running', locked_at = NOW() WHERE id = ? AND status = 'pending'");
        $fetch = $this->db->prepare('SELECT * FROM tasks WHERE id = ?');

        $claimed = [];
        foreach ($candidates->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $claim->execute([$id]);
            if ($claim->rowCount() !== 1) {
                continue;
            }
            $fetch->execute([$id]);
            $claimed[] = $fetch->fetch();
        }

        return $claimed;
    }

    public function markDone(int $id): void
    {
        $this->db->prepare("UPDATE tasks SET status = 'done', locked_at = NULL WHERE id = ?")->execute([$id]);
    }

    public function retryOrFail(int $id, int $attempts, int $maxAttempts, string $error): bool
    {
        if ($attempts < $maxAttempts) {
            $delaySeconds = min(3600, 60 * (4 ** $attempts));
            $statement = $this->db->prepare(
                "UPDATE tasks SET status = 'pending', attempts = ?, locked_at = NULL,
                    last_error = ?, run_at = NOW() + INTERVAL ? SECOND WHERE id = ?",
            );
            $statement->execute([$attempts, $error, $delaySeconds, $id]);

            return true;
        }

        $this->db->prepare("UPDATE tasks SET status = 'failed', attempts = ?, locked_at = NULL, last_error = ? WHERE id = ?")
            ->execute([$attempts, $error, $id]);

        return false;
    }

    /** @return list<array<string, mixed>> */
    public function all(?string $status = null): array
    {
        if ($status === null) {
            return $this->db->query('SELECT * FROM tasks ORDER BY id DESC')->fetchAll();
        }

        $statement = $this->db->prepare('SELECT * FROM tasks WHERE status = ? ORDER BY id DESC');
        $statement->execute([$status]);

        return $statement->fetchAll();
    }

    /** Counts only, for a health summary -- never loads every row just to total them. @return array<string, int> */
    public function countsByStatus(): array
    {
        $counts = ['pending' => 0, 'running' => 0, 'done' => 0, 'failed' => 0];
        foreach ($this->db->query('SELECT status, COUNT(*) AS n FROM tasks GROUP BY status')->fetchAll() as $row) {
            $counts[$row['status']] = (int) $row['n'];
        }

        return $counts;
    }

    /** When this self-perpetuating task type is next due to run, or null if none is pending (it has stalled, or this task type was never seeded). */
    public function nextRunAt(string $taskType): ?string
    {
        $statement = $this->db->prepare(
            "SELECT run_at FROM tasks WHERE task_type = ? AND status = 'pending' ORDER BY run_at ASC LIMIT 1",
        );
        $statement->execute([$taskType]);
        $runAt = $statement->fetchColumn();

        return $runAt === false ? null : $runAt;
    }

    /**
     * The earliest pending run_at across several task types at once -- Phase 13's five
     * functional-area reasoning tasks are independently scheduled, so "when does the agent
     * next reason about anything" is a minimum across all five, not one single value.
     *
     * @param list<string> $taskTypes
     */
    public function nextRunAtForTypes(array $taskTypes): ?string
    {
        if ($taskTypes === []) {
            return null;
        }

        $placeholders = implode(',', array_fill(0, count($taskTypes), '?'));
        $statement = $this->db->prepare(
            "SELECT run_at FROM tasks WHERE task_type IN ({$placeholders}) AND status = 'pending' ORDER BY run_at ASC LIMIT 1",
        );
        $statement->execute($taskTypes);
        $runAt = $statement->fetchColumn();

        return $runAt === false ? null : $runAt;
    }

    /** @return list<array<string, mixed>> */
    public function recentFailed(int $limit = 10): array
    {
        $statement = $this->db->prepare("SELECT * FROM tasks WHERE status = 'failed' ORDER BY updated_at DESC LIMIT ?");
        $statement->bindValue(1, $limit, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }
}
