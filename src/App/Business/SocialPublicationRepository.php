<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

use DomainException;
use PDO;

/**
 * Every publish/reply attempt, queued then delivered through the task queue exactly like
 * OutboundMessageService/SendOutboundMailHandler -- never sent synchronously from an agent
 * action. dedup_key's uniqueness (per social_account_id) is the structural guard against the
 * same drafted content being queued twice for the same account.
 */
final class SocialPublicationRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @throws DomainException if (social_account_id, dedup_key) is already on file */
    public function queue(
        ?int $campaignId,
        int $socialAccountId,
        ?int $discoveryId,
        string $contentType,
        string $body,
        string $dedupKey,
    ): int {
        if (!in_array($contentType, ['post', 'reply', 'media'], true)) {
            throw new DomainException("Unknown social publication content_type: {$contentType}");
        }

        $existing = $this->findByDedupKey($socialAccountId, $dedupKey);
        if ($existing !== null) {
            throw new DomainException("This content is already queued or sent for this account (publication #{$existing['id']}).");
        }

        $statement = $this->db->prepare(
            'INSERT INTO social_publications (campaign_id, social_account_id, discovery_id, content_type, body, dedup_key)
             VALUES (?, ?, ?, ?, ?, ?)',
        );
        $statement->execute([$campaignId, $socialAccountId, $discoveryId, $contentType, $body, $dedupKey]);

        return (int) $this->db->lastInsertId();
    }

    public function markPublished(int $id, string $externalPostId, string $externalUrl): void
    {
        $statement = $this->db->prepare(
            "UPDATE social_publications SET status = 'published', external_post_id = ?, external_url = ?, published_at = NOW()
             WHERE id = ?",
        );
        $statement->execute([$externalPostId, $externalUrl, $id]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException("No social publication is registered with id: {$id}");
        }
    }

    public function markFailed(int $id, string $error): void
    {
        $statement = $this->db->prepare("UPDATE social_publications SET status = 'failed', last_error = ? WHERE id = ?");
        $statement->execute([$error, $id]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException("No social publication is registered with id: {$id}");
        }
    }

    /** The outcome genuinely could not be determined (no response at all) -- left uncertain for a later sweep to resolve, exactly like AiProviderUncertainException leaves a proposal's cost reservation untouched. */
    public function markUncertain(int $id, string $note): void
    {
        $statement = $this->db->prepare("UPDATE social_publications SET status = 'uncertain', last_error = ? WHERE id = ?");
        $statement->execute([$note, $id]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException("No social publication is registered with id: {$id}");
        }
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->decode($this->row('SELECT * FROM social_publications WHERE id = ?', [$id]));
    }

    /** @return array<string, mixed>|null */
    public function findByDedupKey(int $socialAccountId, string $dedupKey): ?array
    {
        return $this->decode($this->row(
            'SELECT * FROM social_publications WHERE social_account_id = ? AND dedup_key = ?',
            [$socialAccountId, $dedupKey],
        ));
    }

    /** @return list<array<string, mixed>> */
    public function queued(int $limit = 20): array
    {
        $statement = $this->db->prepare("SELECT * FROM social_publications WHERE status = 'queued' ORDER BY created_at LIMIT " . max(1, $limit));
        $statement->execute();

        return array_map([$this, 'decode'], $statement->fetchAll());
    }

    /** @return list<array<string, mixed>> */
    public function forCampaign(int $campaignId): array
    {
        $statement = $this->db->prepare('SELECT * FROM social_publications WHERE campaign_id = ? ORDER BY created_at DESC');
        $statement->execute([$campaignId]);

        return array_map([$this, 'decode'], $statement->fetchAll());
    }

    /** @param list<mixed> $parameters */
    private function row(string $sql, array $parameters): array|false
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($parameters);

        return $statement->fetch();
    }

    /** @param array<string, mixed>|false $row @return array<string, mixed>|null */
    private function decode(array|false $row): ?array
    {
        if ($row === false) {
            return null;
        }
        $row['media_refs'] = $row['media_refs'] !== null ? json_decode((string) $row['media_refs'], true) : null;

        return $row;
    }
}
