<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use DomainException;
use PDO;

/**
 * The six independent business functions (Phase 13) and each one's own reasoning schedule,
 * failure streak and share of the daily AI budget -- replacing the single cross-objective
 * reasoning loop's "whatever the model picks" allocation with one the business can see and,
 * through reallocate_resources, adjust for itself based on measured results.
 */
final class FunctionalAreaRepository
{
    public const AREA_KEYS = ['acquisition', 'market_research', 'product_development', 'business_strategy', 'site_maintenance', 'engineering'];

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
        return $this->db->query('SELECT * FROM functional_areas ORDER BY weight_percent DESC, area_key')->fetchAll();
    }

    /**
     * One round of Smooth Weighted Round Robin (the same algorithm nginx uses for weighted
     * upstream selection) among exactly the areas named in $backloggedAreaKeys: every one of
     * them gains its own weight_percent in current_weight, the highest afterward is picked and
     * has the backlogged set's total weight subtracted back off, and that area_key is
     * returned. An area left out of $backloggedAreaKeys (no real work waiting, or blocked) is
     * left completely untouched -- its current_weight neither grows nor shrinks this round,
     * which is what lets it bank a fair share while idle and rejoin at full strength the
     * moment it has backlog again, with no separate "idle" bookkeeping needed.
     *
     * Verified by direct simulation (10,000 rounds) to reproduce the owner's 45/20/20/10/5
     * weights exactly, and to redistribute exactly among whichever areas are actually
     * backlogged when others are not -- see the Issue #81 plan for the full simulation.
     *
     * @param list<string> $backloggedAreaKeys
     */
    public function applySwrrRound(array $backloggedAreaKeys): ?string
    {
        if ($backloggedAreaKeys === []) {
            return null;
        }

        return $this->transact(function () use ($backloggedAreaKeys): ?string {
            $placeholders = implode(',', array_fill(0, count($backloggedAreaKeys), '?'));
            $statement = $this->db->prepare(
                "SELECT area_key, weight_percent, current_weight FROM functional_areas WHERE area_key IN ({$placeholders}) FOR UPDATE",
            );
            $statement->execute($backloggedAreaKeys);
            $rows = $statement->fetchAll();
            if ($rows === []) {
                return null;
            }

            $totalWeight = 0.0;
            $current = [];
            foreach ($rows as $row) {
                $current[$row['area_key']] = (float) $row['current_weight'] + (float) $row['weight_percent'];
                $totalWeight += (float) $row['weight_percent'];
            }

            $winner = array_keys($current, max($current), true)[0];
            $current[$winner] -= $totalWeight;

            $update = $this->db->prepare('UPDATE functional_areas SET current_weight = ? WHERE area_key = ?');
            foreach ($current as $areaKey => $value) {
                $update->execute([$value, $areaKey]);
            }

            return $winner;
        });
    }

    /** @template T @param callable(): T $callback @return T */
    private function transact(callable $callback): mixed
    {
        $this->db->beginTransaction();
        try {
            $result = $callback();
            $this->db->commit();

            return $result;
        } catch (\Throwable $error) {
            $this->db->rollBack();

            throw $error;
        }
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
     * Changes every area's scheduling weight at once, as one decision with one rationale --
     * never one area at a time, which could leave the set not summing to 100 between calls.
     * Validates all six known keys are present and sum to exactly 100.00 before writing
     * anything. This is a scheduling priority now (Issue #81), not a dollar split: it changes
     * how often an area's own backlog wins FunctionalAreaRepository::applySwrrRound(), never a
     * per-area spending ceiling -- the only dollar ceilings left are the two global ones
     * AgentService::act() itself enforces, unaffected by this call.
     *
     * @param array<string, float> $percentages area_key => weight_percent, all six required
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
                'UPDATE functional_areas SET weight_percent = ?, last_reallocated_at = NOW(), last_reallocation_rationale = ? WHERE area_key = ?',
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
