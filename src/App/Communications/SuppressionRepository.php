<?php

declare(strict_types=1);

namespace LjHoliday\App\Communications;

use PDO;

/** Addresses that must never receive outbound mail again: unsubscribed, bounced, or manual. */
final class SuppressionRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function isSuppressed(string $email): bool
    {
        $statement = $this->db->prepare('SELECT 1 FROM suppressions WHERE email = ?');
        $statement->execute([strtolower($email)]);

        return $statement->fetchColumn() !== false;
    }

    public function suppress(string $email, string $reason): void
    {
        $this->db->prepare('INSERT IGNORE INTO suppressions (email, reason) VALUES (?, ?)')
            ->execute([strtolower($email), $reason]);
    }

    public function remove(string $email): void
    {
        $this->db->prepare('DELETE FROM suppressions WHERE email = ?')->execute([strtolower($email)]);
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->db->query('SELECT * FROM suppressions ORDER BY created_at DESC')->fetchAll();
    }
}
