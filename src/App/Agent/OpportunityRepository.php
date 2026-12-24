<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use PDO;

/** Candidate business opportunities: proposed, evaluated, and optionally linked to the product created from one. */
final class OpportunityRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function propose(?int $objectiveId, string $description): int
    {
        $statement = $this->db->prepare('INSERT INTO opportunities (objective_id, description) VALUES (?, ?)');
        $statement->execute([$objectiveId, $description]);

        return (int) $this->db->lastInsertId();
    }

    /** @param list<int> $evidenceIds the research_evidence actually relied on for this evaluation, auditable independent of the rationale text */
    public function evaluate(int $id, int $score, string $rationale, string $status, array $evidenceIds = []): void
    {
        $statement = $this->db->prepare(
            'UPDATE opportunities SET evaluation_score = ?, evaluation_rationale = ?, status = ?, evidence_ids = ? WHERE id = ?',
        );
        $statement->execute([
            $score,
            $rationale,
            $status,
            $evidenceIds === [] ? null : json_encode(array_values($evidenceIds), JSON_THROW_ON_ERROR),
            $id,
        ]);
    }

    public function linkProduct(int $id, int $productId): void
    {
        $this->db->prepare('UPDATE opportunities SET product_id = ? WHERE id = ?')->execute([$productId, $id]);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $select = $this->db->prepare('SELECT * FROM opportunities WHERE id = ?');
        $select->execute([$id]);

        $opportunity = $select->fetch();

        return $opportunity === false ? null : $opportunity;
    }

    /** The opportunity a product was actually manufactured from, if any -- used to re-derive its own format claim independent of whoever calls publish_product. @return array<string, mixed>|null */
    public function findByProductId(int $productId): ?array
    {
        $select = $this->db->prepare('SELECT * FROM opportunities WHERE product_id = ?');
        $select->execute([$productId]);

        $opportunity = $select->fetch();

        return $opportunity === false ? null : $opportunity;
    }

    /** @return list<array<string, mixed>> */
    public function allForObjective(int $objectiveId): array
    {
        $statement = $this->db->prepare('SELECT * FROM opportunities WHERE objective_id = ? ORDER BY id DESC');
        $statement->execute([$objectiveId]);

        return $statement->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    public function all(?string $status = null): array
    {
        if ($status === null) {
            return $this->db->query('SELECT * FROM opportunities ORDER BY id DESC')->fetchAll();
        }

        $statement = $this->db->prepare('SELECT * FROM opportunities WHERE status = ? ORDER BY id DESC');
        $statement->execute([$status]);

        return $statement->fetchAll();
    }

    /** Issue #81's hasBacklog() signal for market_research: is there a proposed opportunity still awaiting a verdict? Cheap existence check, no row data needed. */
    public function existsAwaitingVerdict(): bool
    {
        return $this->db->query("SELECT 1 FROM opportunities WHERE status = 'proposed' LIMIT 1")->fetchColumn() !== false;
    }

    /** Issue #81's hasBacklog() signal for product_development: is there an approved opportunity with no product built from it yet? */
    public function existsApprovedWithoutProduct(): bool
    {
        return $this->db->query("SELECT 1 FROM opportunities WHERE status = 'approved' AND product_id IS NULL LIMIT 1")->fetchColumn() !== false;
    }
}
