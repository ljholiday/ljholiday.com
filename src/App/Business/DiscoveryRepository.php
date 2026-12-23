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
}
