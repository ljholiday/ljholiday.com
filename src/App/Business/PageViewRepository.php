<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

use PDO;

/**
 * Aggregate, day-bucketed view counts for a product or agent-created site page -- the raw
 * signal the business agent needs to tell "no visitors" apart from "visitors, no sales" (Section
 * 13 of the owner's mandate), without recording anything that identifies a visitor: no IP
 * address, no session id, no cookie, one incrementing counter per subject per calendar day.
 */
final class PageViewRepository
{
    private const SUBJECT_TYPES = ['product', 'site'];

    public function __construct(private readonly PDO $db)
    {
    }

    public function record(string $subjectType, string $subjectSlug): void
    {
        if (!in_array($subjectType, self::SUBJECT_TYPES, true)) {
            return;
        }

        $statement = $this->db->prepare(
            'INSERT INTO page_views (subject_type, subject_slug, view_date, view_count)
             VALUES (?, ?, CURDATE(), 1)
             ON DUPLICATE KEY UPDATE view_count = view_count + 1',
        );
        $statement->execute([$subjectType, $subjectSlug]);
    }

    /** @return array{last_7_days: int, all_time: int} */
    public function totalsForSlug(string $subjectType, string $subjectSlug): array
    {
        $recent = $this->db->prepare(
            "SELECT COALESCE(SUM(view_count), 0) FROM page_views
             WHERE subject_type = ? AND subject_slug = ? AND view_date >= CURDATE() - INTERVAL 7 DAY",
        );
        $recent->execute([$subjectType, $subjectSlug]);

        $allTime = $this->db->prepare(
            'SELECT COALESCE(SUM(view_count), 0) FROM page_views WHERE subject_type = ? AND subject_slug = ?',
        );
        $allTime->execute([$subjectType, $subjectSlug]);

        return ['last_7_days' => (int) $recent->fetchColumn(), 'all_time' => (int) $allTime->fetchColumn()];
    }

    /** @return array<string, array{last_7_days: int, all_time: int}> keyed by subject_slug */
    public function totalsForAllSlugs(string $subjectType): array
    {
        $statement = $this->db->prepare(
            "SELECT subject_slug,
                    SUM(CASE WHEN view_date >= CURDATE() - INTERVAL 7 DAY THEN view_count ELSE 0 END) AS last_7_days,
                    SUM(view_count) AS all_time
             FROM page_views WHERE subject_type = ? GROUP BY subject_slug",
        );
        $statement->execute([$subjectType]);

        $totals = [];
        foreach ($statement->fetchAll() as $row) {
            $totals[$row['subject_slug']] = ['last_7_days' => (int) $row['last_7_days'], 'all_time' => (int) $row['all_time']];
        }

        return $totals;
    }
}
