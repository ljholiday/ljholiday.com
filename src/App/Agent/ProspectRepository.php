<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use PDO;

/**
 * Prospective customers, one row per email address -- never per product. Acquisition history
 * is coordinated across every product by construction: a prospect discovered, qualified or
 * contacted while working one opportunity is the very row a different opportunity's research
 * would otherwise rediscover, and a unique index on email makes a second insert for the same
 * address a safe no-op rather than a duplicate.
 */
final class ProspectRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * First discovery wins: a later rediscovery of an email already on file never regresses
     * its status or evidence. opportunity_id, source_url and contact_invitation_signal are the
     * authorization record itself -- the permitted purpose, the source and the actual
     * contact-invitation text that justified this discovery, checked in code before this is
     * ever called, not derived from $rationale.
     */
    public function discover(
        string $email,
        string $channel,
        int $researchEvidenceId,
        string $rationale,
        int $opportunityId,
        string $sourceUrl,
        string $contactInvitationSignal,
    ): int {
        $statement = $this->db->prepare(
            'INSERT IGNORE INTO prospects
                (email, channel, research_evidence_id, rationale, opportunity_id, source_url, contact_invitation_signal)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
        );
        $statement->execute([strtolower($email), $channel, $researchEvidenceId, $rationale, $opportunityId, $sourceUrl, $contactInvitationSignal]);

        $existing = $this->findByEmail($email);

        return (int) $existing['id'];
    }

    public function qualify(int $id, string $rationale): void
    {
        $this->db->prepare("UPDATE prospects SET status = 'qualified', qualification_rationale = ? WHERE id = ?")
            ->execute([$rationale, $id]);
    }

    public function disqualify(int $id, string $rationale): void
    {
        $this->db->prepare("UPDATE prospects SET status = 'disqualified', qualification_rationale = ? WHERE id = ?")
            ->execute([$rationale, $id]);
    }

    public function markContacted(int $id): void
    {
        $this->db->prepare("UPDATE prospects SET status = 'contacted', contacted_at = NOW() WHERE id = ?")->execute([$id]);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $statement = $this->db->prepare('SELECT * FROM prospects WHERE id = ?');
        $statement->execute([$id]);

        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    public function findByEmail(string $email): ?array
    {
        $statement = $this->db->prepare('SELECT * FROM prospects WHERE email = ?');
        $statement->execute([strtolower($email)]);

        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array<string, mixed>> */
    public function all(?string $status = null): array
    {
        if ($status === null) {
            return $this->db->query('SELECT * FROM prospects ORDER BY id DESC')->fetchAll();
        }

        $statement = $this->db->prepare('SELECT * FROM prospects WHERE status = ? ORDER BY id DESC');
        $statement->execute([$status]);

        return $statement->fetchAll();
    }

    /** The next qualified, never-contacted prospect available for outreach -- the deterministic selection the reasoning step hands to the agent as context, never left to the model to invent. */
    public function nextQualifiedUncontacted(): ?array
    {
        $statement = $this->db->query(
            "SELECT * FROM prospects WHERE status = 'qualified' ORDER BY id LIMIT 1",
        );
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }
}
