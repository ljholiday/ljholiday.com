<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use DomainException;
use PDO;

/**
 * The five independent business functions (Phase 13) and each one's own reasoning schedule,
 * failure streak and share of the daily AI budget -- replacing the single cross-objective
 * reasoning loop's "whatever the model picks" allocation with one the business can see and,
 * through reallocate_resources, adjust for itself based on measured results.
 */
final class FunctionalAreaRepository
{
    public const AREA_KEYS = ['acquisition', 'market_research', 'product_development', 'business_strategy', 'site_maintenance'];

    public function __construct(private readonly PDO $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function find(string $areaKey): ?array
    {
        $statement = $this->db->prepare('SELECT * FROM functional_areas WHERE area_key = ?');
        $statement->execute([$areaKey]);
        $area = $statement->fetch();

        return $area === false ? null : $area;
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->db->query('SELECT * FROM functional_areas ORDER BY allocation_percent DESC, area_key')->fetchAll();
    }

    public function markReasonedNow(string $areaKey): void
    {
        $this->db->prepare('UPDATE functional_areas SET last_reasoned_at = NOW() WHERE area_key = ?')->execute([$areaKey]);
    }

    /** A reasoning cycle actually succeeded for this area: its failure streak no longer describes the current state. */
    public function recordReasoningSuccess(string $areaKey): void
    {
        $this->db->prepare('UPDATE functional_areas SET consecutive_failure_count = 0 WHERE area_key = ?')->execute([$areaKey]);
    }

    /**
     * A reasoning cycle failed for this area specifically. Increments the streak and records
     * the real reason, returning the new count so the caller can decide whether it has crossed
     * a threshold without a second round trip -- the exact same shape as
     * ObjectiveRepository::recordReasoningFailure(), rehomed from objectives to areas because
     * scheduling and failure tracking are now per-function, not per-objective.
     */
    public function recordReasoningFailure(string $areaKey, string $reason): int
    {
        $this->db->prepare(
            'UPDATE functional_areas SET consecutive_failure_count = consecutive_failure_count + 1, last_failure_reason = ? WHERE area_key = ?',
        )->execute([$reason, $areaKey]);

        $area = $this->find($areaKey);

        return $area !== null ? (int) $area['consecutive_failure_count'] : 0;
    }

    /**
     * Blocks an area outright, the same way three consecutive thrown reasoning failures do, but
     * for the other trigger that can reach this state: three consecutive equivalent rejections,
     * which never throw and so never reach recordReasoningFailure() on their own. Shared ground
     * for both triggers is this one column -- GREATEST() only raises it, never lowers a streak
     * a concurrent failure may already have advanced further.
     */
    public function block(string $areaKey, int $atLeastFailureCount, string $reason): void
    {
        $this->db->prepare(
            'UPDATE functional_areas SET consecutive_failure_count = GREATEST(consecutive_failure_count, ?), last_failure_reason = ? WHERE area_key = ?',
        )->execute([$atLeastFailureCount, $reason, $areaKey]);
    }

    /** The most recent reasoning cycle across every area, or null if none has ever reasoned yet -- the admin dashboard's "last cycle" display. */
    public function lastReasonedAt(): ?string
    {
        $lastReasonedAt = $this->db->query('SELECT MAX(last_reasoned_at) FROM functional_areas')->fetchColumn();

        return $lastReasonedAt === false ? null : $lastReasonedAt;
    }

    /**
     * Changes every area's allocation at once, as one decision with one rationale -- never one
     * area at a time, which could leave the set not summing to 100 between calls. Validates
     * all five known keys are present and sum to exactly 100.00 before writing anything.
     *
     * @param array<string, float> $percentages area_key => allocation_percent, all five required
     */
    public function reallocate(array $percentages, string $rationale): void
    {
        $missing = array_diff(self::AREA_KEYS, array_keys($percentages));
        if ($missing !== []) {
            throw new DomainException('reallocate_resources is missing percentages for: ' . implode(', ', $missing));
        }
        $unknown = array_diff(array_keys($percentages), self::AREA_KEYS);
        if ($unknown !== []) {
            throw new DomainException('reallocate_resources named unknown area(s): ' . implode(', ', $unknown));
        }

        $sum = round(array_sum($percentages), 2);
        if ($sum !== 100.00) {
            throw new DomainException("reallocate_resources percentages must sum to exactly 100, got {$sum}.");
        }
        if (trim($rationale) === '') {
            throw new DomainException('reallocate_resources needs a non-empty rationale.');
        }

        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'UPDATE functional_areas SET allocation_percent = ?, last_reallocated_at = NOW(), last_reallocation_rationale = ? WHERE area_key = ?',
            );
            foreach ($percentages as $areaKey => $percent) {
                $statement->execute([$percent, $rationale, $areaKey]);
            }
            $this->db->commit();
        } catch (\Throwable $error) {
            $this->db->rollBack();

            throw $error;
        }
    }
}
