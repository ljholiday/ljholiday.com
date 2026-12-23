<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

use DomainException;
use PDO;

/**
 * The platform-independent social account registry: metadata and operational state only.
 * credential_env_ref names an .env variable; the secret itself is never read, stored or
 * returned by this repository -- callers that actually need it (a PlatformAdapter call) read
 * it from environment configuration themselves, keyed by that name.
 */
final class SocialAccountRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function create(
        int $identityId,
        int $businessId,
        string $platformKey,
        string $displayHandle,
        ?string $platformBaseUrl = null,
        ?string $credentialEnvRef = null,
    ): int {
        $statement = $this->db->prepare(
            'INSERT INTO social_accounts (identity_id, business_id, platform_key, display_handle, platform_base_url, credential_env_ref)
             VALUES (?, ?, ?, ?, ?, ?)',
        );
        $statement->execute([$identityId, $businessId, $platformKey, $displayHandle, $platformBaseUrl, $credentialEnvRef]);

        return (int) $this->db->lastInsertId();
    }

    public function markVerified(int $id): void
    {
        $statement = $this->db->prepare(
            "UPDATE social_accounts SET status = 'active', last_verified_at = NOW(), last_error = NULL WHERE id = ?",
        );
        $statement->execute([$id]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException("No social account is registered with id: {$id}");
        }
    }

    public function markFailed(int $id, string $status, string $error): void
    {
        if (!in_array($status, ['needs_reauth', 'rate_limited', 'suspended'], true)) {
            throw new DomainException("Unknown failure status for a social account: {$status}");
        }

        $statement = $this->db->prepare('UPDATE social_accounts SET status = ?, last_error = ? WHERE id = ?');
        $statement->execute([$status, $error, $id]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException("No social account is registered with id: {$id}");
        }
    }

    public function disable(int $id): void
    {
        $statement = $this->db->prepare("UPDATE social_accounts SET status = 'disabled' WHERE id = ?");
        $statement->execute([$id]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException("No social account is registered with id: {$id}");
        }
    }

    public function resume(int $id): void
    {
        $statement = $this->db->prepare("UPDATE social_accounts SET status = 'needs_reauth' WHERE id = ? AND status = 'disabled'");
        $statement->execute([$id]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException("No disabled social account is registered with id: {$id}");
        }
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $statement = $this->db->prepare('SELECT * FROM social_accounts WHERE id = ?');
        $statement->execute([$id]);
        $account = $statement->fetch();

        return $account === false ? null : $account;
    }

    /** Every account a business can actually act through right now -- the only status an adapter call should ever be attempted against. */
    public function activeForBusiness(int $businessId): array
    {
        $statement = $this->db->prepare("SELECT * FROM social_accounts WHERE business_id = ? AND status = 'active' ORDER BY platform_key");
        $statement->execute([$businessId]);

        return $statement->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->db->query('SELECT * FROM social_accounts ORDER BY business_id, platform_key')->fetchAll();
    }
}
