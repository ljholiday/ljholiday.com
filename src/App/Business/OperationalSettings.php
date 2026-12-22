<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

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
}
