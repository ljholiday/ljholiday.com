<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use LjHoliday\App\Tasks\TaskHandler;
use PDO;

/** Idempotent housekeeping: deleting already-deleted rows is a no-op, so retries are safe. */
final class PruneActivityLogHandler implements TaskHandler
{
    private const RETENTION_DAYS = 180;

    public function __construct(private readonly PDO $db)
    {
    }

    public function type(): string
    {
        return 'activity_log.prune';
    }

    public function handle(array $payload): void
    {
        $this->db->exec(
            'DELETE FROM activity_log WHERE requires_owner_attention = 0
             AND occurred_at < NOW() - INTERVAL ' . self::RETENTION_DAYS . ' DAY',
        );
    }
}
