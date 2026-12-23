<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

use PDO;

/**
 * Persists a WebsiteInspector call's result. reviewed_at marks once a reasoning cycle has
 * actually attached this row's screenshot to a call for the model to see, so the same image's
 * token cost is never paid twice and an old inspection is never re-surfaced indefinitely.
 */
final class WebsiteInspectionRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @param ?array<string, int> $scores @param ?list<string> $issues */
    public function record(
        ?int $objectiveId,
        string $url,
        string $target,
        string $status,
        ?array $scores,
        ?array $issues,
        ?string $screenshotDataUri,
    ): int {
        $statement = $this->db->prepare(
            'INSERT INTO website_inspections (objective_id, url, target, status, scores, issues, screenshot_data_uri)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
        );
        $statement->execute([
            $objectiveId,
            $url,
            $target,
            $status,
            $scores !== null ? json_encode($scores, JSON_THROW_ON_ERROR) : null,
            $issues !== null ? json_encode($issues, JSON_THROW_ON_ERROR) : null,
            $screenshotDataUri,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** @return list<array<string, mixed>> */
    public function recentUnreviewed(int $limit): array
    {
        $statement = $this->db->prepare(
            "SELECT * FROM website_inspections WHERE status = 'fetched' AND reviewed_at IS NULL
             ORDER BY created_at DESC LIMIT " . max(1, $limit),
        );
        $statement->execute();

        return array_map(static function (array $row): array {
            $row['scores'] = $row['scores'] !== null ? json_decode((string) $row['scores'], true, flags: JSON_THROW_ON_ERROR) : null;
            $row['issues'] = $row['issues'] !== null ? json_decode((string) $row['issues'], true, flags: JSON_THROW_ON_ERROR) : null;

            return $row;
        }, $statement->fetchAll());
    }

    public function markReviewed(int $id): void
    {
        $statement = $this->db->prepare('UPDATE website_inspections SET reviewed_at = NOW() WHERE id = ?');
        $statement->execute([$id]);
    }
}
