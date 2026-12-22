<?php

declare(strict_types=1);

namespace LjHoliday\App\Admin;

use PDO;

/**
 * A sliding window of recent admin login attempts per address, for rate limiting. Self-bounding:
 * every record() call prunes attempts old enough that no rate-limit window could still depend
 * on them, so no separate scheduled housekeeping task is needed for a table this small.
 */
final class LoginAttemptRepository
{
    /** Comfortably longer than any real lockout window configured in practice. */
    private const PRUNE_AFTER_HOURS = 24;

    public function __construct(private readonly PDO $db)
    {
    }

    public function record(string $ipAddress, bool $succeeded): void
    {
        $this->db->prepare('INSERT INTO admin_login_attempts (ip_address, succeeded) VALUES (?, ?)')
            ->execute([$ipAddress, $succeeded ? 1 : 0]);

        $this->db->exec('DELETE FROM admin_login_attempts WHERE occurred_at < NOW() - INTERVAL ' . self::PRUNE_AFTER_HOURS . ' HOUR');
    }

    /** Failed attempts from this address within the trailing window -- a success does not reset it; the window itself does. */
    public function recentFailureCount(string $ipAddress, int $windowMinutes): int
    {
        $statement = $this->db->prepare(
            'SELECT COUNT(*) FROM admin_login_attempts
             WHERE ip_address = ? AND succeeded = 0 AND occurred_at >= NOW() - INTERVAL ? MINUTE',
        );
        $statement->bindValue(1, $ipAddress);
        $statement->bindValue(2, $windowMinutes, PDO::PARAM_INT);
        $statement->execute();

        return (int) $statement->fetchColumn();
    }
}
