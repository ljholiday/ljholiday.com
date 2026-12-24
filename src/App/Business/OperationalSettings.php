<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

use DateTimeZone;
use DomainException;
use PDO;

/** Runtime-mutable business settings, distinct from deployment configuration in .env. */
final class OperationalSettings
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function get(string $key, ?string $default = null): ?string
    {
        $statement = $this->db->prepare('SELECT setting_value FROM operational_settings WHERE setting_key = ?');
        $statement->execute([$key]);
        $value = $statement->fetchColumn();

        return $value === false ? $default : $value;
    }

    public function set(string $key, string $value): void
    {
        $statement = $this->db->prepare(
            'INSERT INTO operational_settings (setting_key, setting_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
        );
        $statement->execute([$key, $value]);
    }

    public function isSuspended(): bool
    {
        return $this->get('suspended', 'false') === 'true';
    }

    public function suspend(): void
    {
        $this->set('suspended', 'true');
    }

    public function resume(): void
    {
        $this->set('suspended', 'false');
    }

    /**
     * Independent of suspension and of every other activation control: resuming discretionary
     * activity alone never authorizes research, which the owner must separately enable.
     */
    public function isResearchEnabled(): bool
    {
        return $this->get('research_enabled', 'false') === 'true';
    }

    /** Independent of suspension and of every other activation control, for the same reason. */
    public function isPublicationEnabled(): bool
    {
        return $this->get('publication_enabled', 'false') === 'true';
    }

    /**
     * Independent of suspension and of every other activation control, for the same reason.
     * Shelfpress is a standalone business LJHoliday does not require; reconciling its Stripe
     * transactions is read-only and makes no Shelfpress change, but it is still a recurring
     * external request LJHoliday has no need to make until the owner opts in.
     */
    public function isShelfpressReconciliationEnabled(): bool
    {
        return $this->get('shelfpress_reconciliation_enabled', 'false') === 'true';
    }

    /** Independent of suspension and of every other activation control, for the same reason. Gates SocialListeningService's own search activity, never publication. */
    public function isSocialListeningEnabled(): bool
    {
        return $this->get('social_listening_enabled', 'false') === 'true';
    }

    /** Independent of suspension and of every other activation control, for the same reason. Gates actually publishing or replying on a social platform; listening works independently of this. */
    public function isSocialPublicationEnabled(): bool
    {
        return $this->get('social_publication_enabled', 'false') === 'true';
    }

    /**
     * Independent of suspension and of every other activation control, for the same reason as
     * isShelfpressReconciliationEnabled(): Provenance Disclosure is a standalone business
     * LJHoliday does not require; reconciling its Stripe transactions is read-only, but it is
     * still a recurring external request LJHoliday has no need to make until the owner opts in.
     */
    public function isProvenanceDisclosureReconciliationEnabled(): bool
    {
        return $this->get('provenance_disclosure_reconciliation_enabled', 'false') === 'true';
    }

    /** Display only -- every stored timestamp stays UTC regardless of this setting; it only changes how the admin dashboard renders one for the owner to read. Defaults to UTC, never guessed from the server's own clock. */
    public function ownerTimezone(): string
    {
        return $this->get('owner_timezone', 'UTC') ?? 'UTC';
    }

    public function setOwnerTimezone(string $timezone): void
    {
        if (!in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw new DomainException("Unknown timezone identifier: {$timezone}");
        }
        $this->set('owner_timezone', $timezone);
    }
}
