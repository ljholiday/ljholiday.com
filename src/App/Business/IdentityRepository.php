<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

use DomainException;
use PDO;

/**
 * The identity registry: every person who may represent a business in public, autonomous
 * participation. A "test" identity may only be used against loopback fixtures and development
 * accounts; only a "business_representative" identity may ever be used to register a real
 * social account -- the `social:account:add` CLI command enforces this before calling
 * SocialAccountRepository::create(), not here, but the classification itself lives on this
 * record because it is a property of the person, not of any one account. `promote()` is the
 * only way a "test" identity becomes eligible: the owner must supply a real bio, never a
 * placeholder.
 */
final class IdentityRepository
{
    public const CLASSIFICATIONS = ['test', 'business_representative'];

    public function __construct(private readonly PDO $db)
    {
    }

    public function create(
        string $firstName,
        string $lastName,
        string $email,
        string $classification,
        ?string $bio = null,
    ): int {
        if (!in_array($classification, self::CLASSIFICATIONS, true)) {
            throw new DomainException("Unknown identity classification: {$classification}");
        }
        if ($this->findByEmail($email) !== null) {
            throw new DomainException("An identity is already registered at email: {$email}");
        }

        $statement = $this->db->prepare(
            'INSERT INTO identities (first_name, last_name, email, classification, bio) VALUES (?, ?, ?, ?, ?)',
        );
        $statement->execute([$firstName, $lastName, $email, $classification, $bio]);

        return (int) $this->db->lastInsertId();
    }

    public function affiliate(int $identityId, int $businessId, string $role): void
    {
        if ($this->findById($identityId) === null) {
            throw new DomainException("No identity is registered with id: {$identityId}");
        }

        $statement = $this->db->prepare(
            'INSERT INTO identity_business_affiliations (identity_id, business_id, role) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE role = VALUES(role)',
        );
        $statement->execute([$identityId, $businessId, $role]);
    }

    public function suspend(int $identityId): void
    {
        $statement = $this->db->prepare("UPDATE identities SET status = 'suspended' WHERE id = ?");
        $statement->execute([$identityId]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException("No identity is registered with id: {$identityId}");
        }
    }

    /** Marks a "test" identity eligible to register a real social account, with a real bio to match -- never a placeholder, and never reversed by this record (a promoted identity stays promoted; suspend() is how to stop using one). */
    public function promote(int $identityId, string $bio): void
    {
        if (trim($bio) === '') {
            throw new DomainException('A promoted identity needs a real bio, not an empty one.');
        }
        $identity = $this->findById($identityId);
        if ($identity === null) {
            throw new DomainException("No identity is registered with id: {$identityId}");
        }

        $statement = $this->db->prepare(
            "UPDATE identities SET classification = 'business_representative', bio = ? WHERE id = ?",
        );
        $statement->execute([$bio, $identityId]);
    }

    /** @return array<string, mixed>|null */
    public function findById(int $id): ?array
    {
        $statement = $this->db->prepare('SELECT * FROM identities WHERE id = ?');
        $statement->execute([$id]);
        $identity = $statement->fetch();

        return $identity === false ? null : $identity;
    }

    /** @return array<string, mixed>|null */
    public function findByEmail(string $email): ?array
    {
        $statement = $this->db->prepare('SELECT * FROM identities WHERE email = ?');
        $statement->execute([$email]);
        $identity = $statement->fetch();

        return $identity === false ? null : $identity;
    }

    /** @return list<array<string, mixed>> */
    public function forBusiness(int $businessId): array
    {
        $statement = $this->db->prepare(
            'SELECT i.*, a.role FROM identities i
             JOIN identity_business_affiliations a ON a.identity_id = i.id
             WHERE a.business_id = ? ORDER BY i.id',
        );
        $statement->execute([$businessId]);

        return $statement->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->db->query('SELECT * FROM identities ORDER BY id')->fetchAll();
    }
}
