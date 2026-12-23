<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use PDO;

/** The business objectives the agent (or the owner) is actually operating against. */
final class ObjectiveRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * $businessId defaults to the LJHoliday business itself -- every objective before
     * multi-business support existed was always LJHoliday's own, so every call site that does
     * not yet name a business (every one of them before Phase 12) keeps that exact behavior
     * unchanged.
     */
    public function create(string $description, int $priority = 0, ?int $businessId = null): int
    {
        $statement = $this->db->prepare(
            "INSERT INTO objectives (description, priority, business_id)
             VALUES (?, ?, COALESCE(?, (SELECT id FROM businesses WHERE slug = 'ljholiday')))",
        );
        $statement->execute([$description, $priority, $businessId]);

        return (int) $this->db->lastInsertId();
    }

    public function update(int $id, string $description, string $status, int $priority): void
    {
        $statement = $this->db->prepare(
            'UPDATE objectives SET description = ?, status = ?, priority = ? WHERE id = ?',
        );
        $statement->execute([$description, $status, $priority, $id]);
    }

    public function markReasonedNow(int $id): void
    {
        $this->db->prepare('UPDATE objectives SET last_reasoned_at = NOW() WHERE id = ?')->execute([$id]);
    }

    /** A reasoning cycle actually succeeded for this objective: its failure streak no longer describes the current state. */
    public function recordReasoningSuccess(int $id): void
    {
        $this->db->prepare('UPDATE objectives SET consecutive_failure_count = 0 WHERE id = ?')->execute([$id]);
    }

    /**
     * A reasoning cycle failed for this objective specifically (not a global condition like
     * suspension or depleted capital, which every objective would hit identically). Increments
     * the streak and records the real reason, and returns the new count so the caller can
     * decide whether it has now crossed a threshold without a second round trip.
     */
    public function recordReasoningFailure(int $id, string $reason): int
    {
        $this->db->prepare(
            'UPDATE objectives SET consecutive_failure_count = consecutive_failure_count + 1, last_failure_reason = ? WHERE id = ?',
        )->execute([$reason, $id]);

        $objective = $this->find($id);

        return $objective !== null ? (int) $objective['consecutive_failure_count'] : 0;
    }

    /** Blocks an objective -- the same status a human or the model's own set_objective can set -- so `all('active')` stops iterating it and no further expenditure is made on it, until it is explicitly reactivated. */
    public function block(int $id, string $reason): void
    {
        $this->db->prepare("UPDATE objectives SET status = 'blocked', last_failure_reason = ? WHERE id = ?")
            ->execute([$reason, $id]);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $select = $this->db->prepare('SELECT * FROM objectives WHERE id = ?');
        $select->execute([$id]);

        $objective = $select->fetch();

        return $objective === false ? null : $objective;
    }

    /** @return list<array<string, mixed>> */
    public function all(?string $status = null): array
    {
        if ($status === null) {
            return $this->db->query('SELECT * FROM objectives ORDER BY priority DESC, id')->fetchAll();
        }

        $statement = $this->db->prepare('SELECT * FROM objectives WHERE status = ? ORDER BY priority DESC, id');
        $statement->execute([$status]);

        return $statement->fetchAll();
    }

    /** The most recent reasoning cycle across every objective, or null if none has ever reasoned yet. */
    public function lastReasonedAt(): ?string
    {
        $lastReasonedAt = $this->db->query('SELECT MAX(last_reasoned_at) FROM objectives')->fetchColumn();

        return $lastReasonedAt === false ? null : $lastReasonedAt;
    }
}
