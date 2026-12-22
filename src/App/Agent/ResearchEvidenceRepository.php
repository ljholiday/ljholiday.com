<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use PDO;

/** Persisted web search results: the grounding behind an opportunity or a prospect, not the model's invention. */
final class ResearchEvidenceRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function record(?int $objectiveId, string $query, string $provider, string $sourceUrl, string $title, string $snippet): int
    {
        $statement = $this->db->prepare(
            'INSERT INTO research_evidence (objective_id, query, provider, source_url, title, snippet, retrieved_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW())',
        );
        $statement->execute([$objectiveId, $query, $provider, $sourceUrl, $title, $snippet]);

        return (int) $this->db->lastInsertId();
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $statement = $this->db->prepare('SELECT * FROM research_evidence WHERE id = ?');
        $statement->execute([$id]);

        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array<string, mixed>> */
    public function recentForObjective(int $objectiveId, int $limit = 10): array
    {
        $statement = $this->db->prepare('SELECT * FROM research_evidence WHERE objective_id = ? ORDER BY id DESC LIMIT ?');
        $statement->bindValue(1, $objectiveId, PDO::PARAM_INT);
        $statement->bindValue(2, $limit, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }
}
