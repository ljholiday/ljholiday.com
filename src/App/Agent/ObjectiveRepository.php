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

    public function create(string $description, int $priority = 0): int
    {
        $statement = $this->db->prepare('INSERT INTO objectives (description, priority) VALUES (?, ?)');
        $statement->execute([$description, $priority]);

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
}
