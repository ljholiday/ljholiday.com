<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

use LjHoliday\App\Tasks\TaskQueue;
use PDO;

/** Durable, structured history of what the business did and why, including decisions awaiting the owner. */
final class ActivityLog
{
    public function __construct(
        private readonly PDO $db,
        private readonly TaskQueue $queue,
    ) {
    }

    /**
     * requiresOwnerAttention also enqueues an immediate owner-notification email
     * (owner_notification.immediate, category 'fulfillment' so it sends even while suspended)
     * -- every existing call site that already marks something as needing owner attention
     * (a failed task, an uncertain provider call, a rejected webhook, ...) notifies the owner
     * for free, with no change of its own required.
     *
     * Returns the id of that enqueued task, or null when requiresOwnerAttention was false and
     * nothing was enqueued -- the one way a caller can identify exactly which task row its own
     * call produced, rather than inferring it from timing or id order.
     *
     * @param array<string, mixed>|null $detail
     */
    public function record(
        string $category,
        string $summary,
        ?string $subjectType = null,
        ?string $subjectId = null,
        string $level = 'info',
        ?array $detail = null,
        bool $requiresOwnerAttention = false,
    ): ?int {
        $statement = $this->db->prepare(
            'INSERT INTO activity_log (category, subject_type, subject_id, level, summary, detail, requires_owner_attention)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
        );
        $statement->execute([
            $category,
            $subjectType,
            $subjectId,
            $level,
            $summary,
            $detail === null ? null : json_encode($detail, JSON_THROW_ON_ERROR),
            $requiresOwnerAttention ? 1 : 0,
        ]);

        if (!$requiresOwnerAttention) {
            return null;
        }

        return $this->queue->enqueue('owner_notification.immediate', [
            'category' => $category,
            'summary' => $summary,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'level' => $level,
            'detail' => $detail,
        ], 'fulfillment');
    }

    /** @return list<array<string, mixed>> */
    public function pendingOwnerAttention(int $limit = 25): array
    {
        $statement = $this->db->prepare(
            'SELECT * FROM activity_log WHERE requires_owner_attention = 1 ORDER BY occurred_at DESC LIMIT ?',
        );
        $statement->bindValue(1, $limit, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    public function recent(int $limit = 25): array
    {
        $statement = $this->db->prepare('SELECT * FROM activity_log ORDER BY occurred_at DESC LIMIT ?');
        $statement->bindValue(1, $limit, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }
}
