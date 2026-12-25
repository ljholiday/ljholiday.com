<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

use DomainException;
use PDO;

/**
 * Persisted social-listening discoveries. record() is idempotent on (platform_key,
 * external_post_id) -- the same real post is never inserted twice, and recordMany() reports
 * exactly how many were genuinely new, so a listening run never re-evaluates what it already
 * found on an earlier sweep.
 */
final class DiscoveryRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * @param list<array{external_post_id: string, external_url: string, author_handle: string, body: string, published_at: string}> $posts
     * @return int how many of $posts were genuinely new (not already on file)
     */
    public function recordMany(int $businessId, ?int $objectiveId, string $platformKey, ?int $communityId, array $posts): int
    {
        $statement = $this->db->prepare(
            'INSERT IGNORE INTO discoveries
             (business_id, objective_id, platform_key, community_id, external_post_id, external_url, author_handle, published_at, expressed_problem)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        );

        $newCount = 0;
        foreach ($posts as $post) {
            $publishedAt = $post['published_at'] !== '' ? date('Y-m-d H:i:s', strtotime($post['published_at']) ?: time()) : null;
            $statement->execute([
                $businessId, $objectiveId, $platformKey, $communityId,
                $post['external_post_id'], $post['external_url'], $post['author_handle'] ?? '',
                $publishedAt, $post['body'] ?? '',
            ]);
            if ($statement->rowCount() > 0) {
                $newCount++;
            }
        }

        return $newCount;
    }

    public function evaluate(
        int $id,
        string $commercialRelevance,
        string $purchaseIntent,
        string $applicableRules,
        string $potentialResponse,
    ): void {
        if (!in_array($commercialRelevance, ['none', 'low', 'medium', 'high'], true)
            || !in_array($purchaseIntent, ['none', 'low', 'medium', 'high'], true)) {
            throw new DomainException('commercial_relevance and purchase_intent must each be none/low/medium/high.');
        }

        $statement = $this->db->prepare(
            "UPDATE discoveries SET commercial_relevance = ?, purchase_intent = ?, applicable_rules = ?,
             potential_response = ?, status = 'evaluated' WHERE id = ? AND status = 'new'",
        );
        $statement->execute([$commercialRelevance, $purchaseIntent, $applicableRules, $potentialResponse, $id]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException("No new discovery is registered with id: {$id}");
        }
    }

    public function markStatus(int $id, string $status): void
    {
        if (!in_array($status, ['responded', 'skipped', 'irrelevant'], true)) {
            throw new DomainException("Unknown discovery status transition: {$status}");
        }
        $statement = $this->db->prepare('UPDATE discoveries SET status = ? WHERE id = ?');
        $statement->execute([$status, $id]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException("No discovery is registered with id: {$id}");
        }
    }

    /**
     * Records a cheap-tier triage verdict: 'discarded' also moves status straight to
     * 'irrelevant' in the same statement, so a discarded discovery never reaches frontier's own
     * evaluate_discovery at all; 'promising' leaves status at 'new', simply marking it worth
     * that later, more expensive attention first.
     */
    public function triage(int $id, string $verdict): void
    {
        if (!in_array($verdict, ['promising', 'discarded'], true)) {
            throw new DomainException("Unknown triage verdict: {$verdict}");
        }
        $statement = $this->db->prepare(
            "UPDATE discoveries SET triage_status = ?, status = IF(? = 'discarded', 'irrelevant', status)
             WHERE id = ? AND status = 'new' AND triage_status = 'pending'",
        );
        $statement->execute([$verdict, $verdict, $id]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException("No new, untriaged discovery is registered with id: {$id}");
        }
    }

    /** @return list<array<string, mixed>> the oldest discoveries still awaiting cheap-tier triage, across every business */
    public function pendingTriage(int $limit = 20): array
    {
        $statement = $this->db->prepare(
            "SELECT * FROM discoveries WHERE status = 'new' AND triage_status = 'pending' ORDER BY created_at LIMIT " . max(1, $limit),
        );
        $statement->execute();

        return $statement->fetchAll();
    }

    /**
     * Across every business: how many discoveries are still awaiting cheap-tier triage,
     * how many it has judged promising or discarded, and -- of the promising ones -- how many
     * actually went on to frontier's own evaluate_discovery (status moves to 'evaluated') versus
     * sitting unaddressed. This escalation rate is the real check on whether cheap-tier triage
     * is judging well: a rate near zero means it is flagging promising discoveries frontier
     * never actually acts on.
     *
     * @return array{pending: int, promising: int, discarded: int, promising_and_evaluated: int}
     */
    public function triageStats(): array
    {
        $row = $this->db->query(
            "SELECT
                SUM(CASE WHEN triage_status = 'pending' THEN 1 ELSE 0 END) AS pending,
                SUM(CASE WHEN triage_status = 'promising' THEN 1 ELSE 0 END) AS promising,
                SUM(CASE WHEN triage_status = 'discarded' THEN 1 ELSE 0 END) AS discarded,
                SUM(CASE WHEN triage_status = 'promising' AND status = 'evaluated' THEN 1 ELSE 0 END) AS promising_and_evaluated
             FROM discoveries",
        )->fetch();

        return [
            'pending' => (int) ($row['pending'] ?? 0),
            'promising' => (int) ($row['promising'] ?? 0),
            'discarded' => (int) ($row['discarded'] ?? 0),
            'promising_and_evaluated' => (int) ($row['promising_and_evaluated'] ?? 0),
        ];
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $statement = $this->db->prepare('SELECT * FROM discoveries WHERE id = ?');
        $statement->execute([$id]);
        $discovery = $statement->fetch();

        return $discovery === false ? null : $discovery;
    }

    /** @return list<array<string, mixed>> */
    public function newForBusiness(int $businessId, int $limit = 20): array
    {
        $statement = $this->db->prepare(
            "SELECT * FROM discoveries WHERE business_id = ? AND status = 'new' ORDER BY created_at LIMIT " . max(1, $limit),
        );
        $statement->execute([$businessId]);

        return $statement->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    public function forBusiness(int $businessId, ?string $status = null): array
    {
        if ($status === null) {
            $statement = $this->db->prepare('SELECT * FROM discoveries WHERE business_id = ? ORDER BY created_at DESC');
            $statement->execute([$businessId]);
        } else {
            $statement = $this->db->prepare('SELECT * FROM discoveries WHERE business_id = ? AND status = ? ORDER BY created_at DESC');
            $statement->execute([$businessId, $status]);
        }

        return $statement->fetchAll();
    }

    /** Across every business: is there at least one discovery already triaged promising that acquisition has not yet acted on? Issue #81's hasBacklog() signal -- deliberately cheap, no row data needed, just whether any exists. */
    public function existsPromisingUntouched(): bool
    {
        $exists = $this->db->query(
            "SELECT 1 FROM discoveries WHERE triage_status = 'promising' AND status = 'new' LIMIT 1",
        )->fetchColumn();

        return $exists !== false;
    }

    /** Issue #85 corrective action (#86): has this specific business ever had a discovery of its own, any status, any time -- the per-business signal existsPromisingUntouched() cannot give, since that one is deliberately global. */
    public function existsForBusiness(int $businessId): bool
    {
        $statement = $this->db->prepare('SELECT 1 FROM discoveries WHERE business_id = ? LIMIT 1');
        $statement->execute([$businessId]);

        return $statement->fetchColumn() !== false;
    }

    /** Issue #85 corrective action (#87): how many discoveries, any status, were ever recorded directly against this objective -- discoveries.objective_id already carries this. */
    public function countForObjective(int $objectiveId): int
    {
        $statement = $this->db->prepare('SELECT COUNT(*) FROM discoveries WHERE objective_id = ?');
        $statement->execute([$objectiveId]);

        return (int) $statement->fetchColumn();
    }
}
