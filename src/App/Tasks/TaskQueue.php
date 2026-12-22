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
     * Claims up to $limit due, pending tasks in the given categories using a compare-and-swap
     * per row, so this remains correct even if the caller's own serialization lock is ever removed.
     *
     * @param list<string> $categories
     * @return list<array<string, mixed>>
     */
    public function claimBatch(array $categories, int $limit): array
    {
        if ($categories === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($categories), '?'));
        $candidates = $this->db->prepare(
            "SELECT id FROM tasks WHERE status = 'pending' AND run_at <= NOW()
             AND category IN ({$placeholders}) ORDER BY run_at LIMIT ?",
        );
        foreach ($categories as $index => $category) {
            $candidates->bindValue($index + 1, $category);
        }
        $candidates->bindValue(count($categories) + 1, $limit, PDO::PARAM_INT);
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
}
