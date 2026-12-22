<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

use PDO;

/** Durable, structured history of what the business did and why, including decisions awaiting the owner. */
final class ActivityLog
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @param array<string, mixed>|null $detail */
    public function record(
        string $category,
        string $summary,
        ?string $subjectType = null,
        ?string $subjectId = null,
        string $level = 'info',
        ?array $detail = null,
        bool $requiresOwnerAttention = false,
    ): void {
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
