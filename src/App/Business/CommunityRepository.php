<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

use DomainException;
use PDO;

/**
 * Persistent knowledge of communities and their participation requirements -- the registry
 * that lets the agent automatically respect a community's own rules rather than relying on its
 * own momentary judgment every time. Upsert-style: a community is identified by
 * (platform_key, community_key), and recording intelligence about one already on file merges
 * into it rather than creating a duplicate.
 */
final class CommunityRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @param list<string> $relevantSubjects */
    public function upsert(
        string $platformKey,
        string $communityKey,
        ?int $businessId,
        ?string $purpose = null,
        ?string $audience = null,
        ?string $rules = null,
        ?string $commercialParticipationRestrictions = null,
        ?string $designatedPromotionalOpportunities = null,
        array $relevantSubjects = [],
    ): int {
        $existing = $this->findByPlatformAndKey($platformKey, $communityKey);
        if ($existing !== null) {
            $statement = $this->db->prepare(
                'UPDATE communities SET business_id = COALESCE(?, business_id), purpose = COALESCE(?, purpose),
                 audience = COALESCE(?, audience), rules = COALESCE(?, rules),
                 commercial_participation_restrictions = COALESCE(?, commercial_participation_restrictions),
                 designated_promotional_opportunities = COALESCE(?, designated_promotional_opportunities),
                 relevant_subjects = COALESCE(?, relevant_subjects)
                 WHERE id = ?',
            );
            $statement->execute([
                $businessId, $purpose, $audience, $rules, $commercialParticipationRestrictions,
                $designatedPromotionalOpportunities,
                $relevantSubjects === [] ? null : json_encode($relevantSubjects, JSON_THROW_ON_ERROR),
                $existing['id'],
            ]);

            return (int) $existing['id'];
        }

        $statement = $this->db->prepare(
            'INSERT INTO communities (platform_key, community_key, business_id, purpose, audience, rules,
             commercial_participation_restrictions, designated_promotional_opportunities, relevant_subjects)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        );
        $statement->execute([
            $platformKey, $communityKey, $businessId, $purpose, $audience, $rules,
            $commercialParticipationRestrictions, $designatedPromotionalOpportunities,
            json_encode($relevantSubjects, JSON_THROW_ON_ERROR),
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function recordModeratorFeedback(int $id, string $feedback): void
    {
        $statement = $this->db->prepare('UPDATE communities SET last_moderator_feedback = ? WHERE id = ?');
        $statement->execute([$feedback, $id]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException("No community is registered with id: {$id}");
        }
    }

    public function setStatus(int $id, string $status): void
    {
        if (!in_array($status, ['active', 'avoid', 'archived'], true)) {
            throw new DomainException("Unknown community status: {$status}");
        }
        $statement = $this->db->prepare('UPDATE communities SET status = ? WHERE id = ?');
        $statement->execute([$status, $id]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException("No community is registered with id: {$id}");
        }
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->decode($this->row('SELECT * FROM communities WHERE id = ?', [$id]));
    }

    /** @return array<string, mixed>|null */
    public function findByPlatformAndKey(string $platformKey, string $communityKey): ?array
    {
        return $this->decode($this->row(
            'SELECT * FROM communities WHERE platform_key = ? AND community_key = ?',
            [$platformKey, $communityKey],
        ));
    }

    /** @return list<array<string, mixed>> */
    public function forBusiness(int $businessId): array
    {
        $statement = $this->db->prepare('SELECT * FROM communities WHERE business_id = ? ORDER BY platform_key, community_key');
        $statement->execute([$businessId]);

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
        $row['relevant_subjects'] = json_decode((string) $row['relevant_subjects'], true) ?? [];

        return $row;
    }
}
