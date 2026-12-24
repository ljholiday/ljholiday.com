<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use DomainException;
use PDO;
use RuntimeException;

/**
 * The cost/usage ledger and audit trail for every proposal the agent's provider has made.
 *
 * Budget enforcement is a reservation, not a before-the-fact read followed by an after-the-fact
 * write: reserve() takes a MariaDB named lock, sums already-committed cost (executed rows, plus
 * any other reservation still within its window) against both ceilings, and only if the
 * worst-case cost of this call still fits does it insert a placeholder row and release the
 * lock -- all before the slow provider call ever starts. Two concurrent calls can never both
 * pass the check for more than the remaining budget allows, because the first reservation is
 * visible to the second's sum before the second's check runs.
 */
final class AgentProposalRepository
{
    /** How long an unsettled reservation still counts against the budget; past this it is treated as abandoned. */
    private const RESERVATION_WINDOW_MINUTES = 5;

    private const BUDGET_LOCK_NAME = 'ljholiday:agent-budget';

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * @param array<string, mixed> $context
     * @throws DomainException if the reservation would exceed either ceiling
     */
    public function reserve(
        string $taskType,
        array $context,
        string $provider,
        float $estimatedMaxCostCents,
        float $dailyBudgetCents,
        float $totalCapitalCents,
        float $otherCommittedTotalCents,
        ?int $objectiveId = null,
        ?string $functionalArea = null,
        ?string $modelTier = null,
    ): int {
        $lock = $this->db->prepare('SELECT GET_LOCK(?, 5)');
        $lock->execute([self::BUDGET_LOCK_NAME]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new RuntimeException('Could not acquire the agent budget lock; refusing to proceed unserialized.');
        }

        try {
            $committedToday = (float) $this->db->query(
                "SELECT COALESCE(SUM(cost_cents), 0) FROM agent_proposals
                 WHERE DATE(created_at) = CURDATE()
                   AND (status != 'proposed' OR created_at >= NOW() - INTERVAL " . self::RESERVATION_WINDOW_MINUTES . ' MINUTE)',
            )->fetchColumn();

            if ($committedToday + $estimatedMaxCostCents > $dailyBudgetCents) {
                throw new DomainException("Reserving this call (up to {$estimatedMaxCostCents}\u{a2}) would exceed today's AI budget.");
            }

            $committedTotal = (float) $this->db->query(
                "SELECT COALESCE(SUM(cost_cents), 0) FROM agent_proposals
                 WHERE status != 'proposed' OR created_at >= NOW() - INTERVAL " . self::RESERVATION_WINDOW_MINUTES . ' MINUTE',
            )->fetchColumn();

            if ($committedTotal + $otherCommittedTotalCents + $estimatedMaxCostCents > $totalCapitalCents) {
                throw new DomainException(
                    "Reserving this call (up to {$estimatedMaxCostCents}\u{a2}) would exceed the total authorized operating capital.",
                );
            }

            $insert = $this->db->prepare(
                "INSERT INTO agent_proposals (task_type, functional_area, objective_id, context, provider, model_tier, model, cost_cents, status)
                 VALUES (?, ?, ?, ?, ?, ?, '', ?, 'proposed')",
            );
            $insert->execute([$taskType, $functionalArea, $objectiveId, json_encode($context, JSON_THROW_ON_ERROR), $provider, $modelTier, $estimatedMaxCostCents]);

            return (int) $this->db->lastInsertId();
        } finally {
            $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([self::BUDGET_LOCK_NAME]);
        }
    }

    /** Settles a reservation with the real outcome: the actual cost replaces the worst-case estimate. */
    public function settle(int $id, string $actionType, array $actionPayload, string $rationale, string $model, int $promptTokens, int $completionTokens, float $costCents, int $cachedTokens = 0, int $durationMs = 0): void
    {
        $statement = $this->db->prepare(
            'UPDATE agent_proposals SET action_type = ?, action_payload = ?, rationale = ?,
                model = ?, prompt_tokens = ?, completion_tokens = ?, cached_tokens = ?, cost_cents = ?, duration_ms = ? WHERE id = ?',
        );
        $statement->execute([
            $actionType,
            json_encode($actionPayload, JSON_THROW_ON_ERROR),
            $rationale,
            $model,
            $promptTokens,
            $completionTokens,
            $cachedTokens,
            $costCents,
            $durationMs,
            $id,
        ]);
    }

    /**
     * Settles a reservation to its real incurred cost when the provider call itself failed (0
     * if nothing was actually charged), preserving whatever of the real model/token detail the
     * caller already has in hand -- a null argument leaves the corresponding column exactly as
     * reserve() set it (never overwritten with a guessed or blanked-out value) rather than
     * implying "none of this was ever available" when it simply was not captured by this
     * particular failure path (e.g. a generic Throwable with no response of its own to report).
     */
    public function settleFailedCall(
        int $id,
        float $incurredCostCents,
        ?string $model = null,
        ?int $promptTokens = null,
        ?int $completionTokens = null,
        ?int $cachedTokens = null,
    ): void {
        $this->db->prepare(
            'UPDATE agent_proposals SET cost_cents = ?,
                model = COALESCE(?, model),
                prompt_tokens = COALESCE(?, prompt_tokens),
                completion_tokens = COALESCE(?, completion_tokens),
                cached_tokens = COALESCE(?, cached_tokens)
             WHERE id = ?',
        )->execute([$incurredCostCents, $model, $promptTokens, $completionTokens, $cachedTokens, $id]);
    }

    public function markExecuted(int $id): void
    {
        $this->db->prepare("UPDATE agent_proposals SET status = 'executed', decided_at = NOW() WHERE id = ?")->execute([$id]);
    }

    public function markRejected(int $id, string $reason): void
    {
        $this->db->prepare("UPDATE agent_proposals SET status = 'rejected', rejection_reason = ?, decided_at = NOW() WHERE id = ?")
            ->execute([$reason, $id]);
    }

    public function markFailed(int $id, string $reason): void
    {
        $this->db->prepare("UPDATE agent_proposals SET status = 'failed', rejection_reason = ?, decided_at = NOW() WHERE id = ?")
            ->execute([$reason, $id]);
    }

    /**
     * Marks a proposal whose provider call produced no response at all: billing is genuinely
     * unknown, so cost_cents is deliberately left untouched at reserve()'s worst-case estimate
     * rather than settled to any value -- it must keep counting against both budget ceilings
     * exactly as reserved until resolveUncertain() reconciles it against the provider's own
     * billing record.
     */
    public function markUncertain(int $id, string $reason): void
    {
        $this->db->prepare("UPDATE agent_proposals SET status = 'uncertain', rejection_reason = ? WHERE id = ?")
            ->execute([$reason, $id]);
    }

    /** The owner's reconciliation of an uncertain proposal against the provider's own billing record: its real cost is now known, and the call itself produced nothing usable, so it settles as failed. */
    public function resolveUncertain(int $id, float $costCents): void
    {
        $proposal = $this->find($id);
        if ($proposal === null || $proposal['status'] !== 'uncertain') {
            throw new DomainException("Proposal #{$id} is not awaiting reconciliation.");
        }

        $this->db->prepare(
            "UPDATE agent_proposals SET status = 'failed', cost_cents = ?,
                rejection_reason = CONCAT(COALESCE(rejection_reason, ''), ' (reconciled)'),
                decided_at = NOW() WHERE id = ?",
        )->execute([$costCents, $id]);
    }

    /** @return list<array<string, mixed>> */
    public function uncertain(): array
    {
        return $this->db->query("SELECT * FROM agent_proposals WHERE status = 'uncertain' ORDER BY id")->fetchAll();
    }

    /**
     * Sum of today's settled proposal cost, in cents: whatever was actually charged, whether
     * the proposed action was executed, rejected or failed -- a rejected action does not refund
     * the inference call that produced it.
     */
    public function costTodayCents(): float
    {
        $statement = $this->db->query(
            "SELECT COALESCE(SUM(cost_cents), 0) FROM agent_proposals WHERE status != 'proposed' AND DATE(created_at) = CURDATE()",
        );

        return (float) $statement->fetchColumn();
    }

    /** Sum of every settled proposal's actual cost, all-time: the AI side of the total operating-capital ceiling. */
    public function costAllTimeCents(): float
    {
        return (float) $this->db->query("SELECT COALESCE(SUM(cost_cents), 0) FROM agent_proposals WHERE status != 'proposed'")->fetchColumn();
    }

    /**
     * The exact committed-total sum reserve() checks against the total-capital ceiling, exposed
     * standalone so depletion can be detected without ever resolving a provider or estimating a
     * call's cost: reserve() cannot run until both have already happened, since estimating a
     * call's cost is itself provider-specific, so a check that depends on reaching reserve() can
     * never fire while the provider itself is unresolvable -- exactly the gap that let the two
     * conditions mask each other.
     */
    public function committedTotalCents(): float
    {
        return (float) $this->db->query(
            "SELECT COALESCE(SUM(cost_cents), 0) FROM agent_proposals
             WHERE status != 'proposed' OR created_at >= NOW() - INTERVAL " . self::RESERVATION_WINDOW_MINUTES . ' MINUTE',
        )->fetchColumn();
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $select = $this->db->prepare('SELECT * FROM agent_proposals WHERE id = ?');
        $select->execute([$id]);

        $proposal = $select->fetch();

        return $proposal === false ? null : $proposal;
    }

    /** @return list<array<string, mixed>> */
    public function recent(int $limit = 25): array
    {
        $statement = $this->db->prepare('SELECT * FROM agent_proposals ORDER BY id DESC LIMIT ?');
        $statement->bindValue(1, $limit, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    /**
     * This objective's own proposal history, most recent first, never mixed with another
     * objective's: what a reasoning cycle needs to see its own prior rejections, failures and
     * action details, and the sole source used to detect repeated equivalent rejections --
     * each independent objective's repetition streak is only ever computed from its own rows.
     *
     * @return list<array<string, mixed>>
     */
    public function recentForObjective(int $objectiveId, int $limit = 10): array
    {
        $statement = $this->db->prepare('SELECT * FROM agent_proposals WHERE objective_id = ? ORDER BY id DESC LIMIT ?');
        $statement->bindValue(1, $objectiveId, PDO::PARAM_INT);
        $statement->bindValue(2, $limit, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    /**
     * This functional area's own proposal history, most recent first -- what a per-area
     * reasoning handler needs to see its own prior rejections and failures, and the sole
     * source used to detect that area's own repeated equivalent rejections, exactly as
     * recentForObjective() already does for objectives.
     *
     * @return list<array<string, mixed>>
     */
    public function recentForArea(string $areaKey, int $limit = 10): array
    {
        $statement = $this->db->prepare('SELECT * FROM agent_proposals WHERE functional_area = ? ORDER BY id DESC LIMIT ?');
        $statement->bindValue(1, $areaKey, PDO::PARAM_STR);
        $statement->bindValue(2, $limit, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    /** Sum of today's settled proposal cost for one functional area, in cents -- reporting only; no per-area ceiling reads this. */
    public function costTodayCentsForArea(string $areaKey): float
    {
        $statement = $this->db->prepare(
            "SELECT COALESCE(SUM(cost_cents), 0) FROM agent_proposals
             WHERE functional_area = ? AND status != 'proposed' AND DATE(created_at) = CURDATE()",
        );
        $statement->execute([$areaKey]);

        return (float) $statement->fetchColumn();
    }

    /**
     * Today's and all-time settled cost and call counts broken down by functional_area -- the
     * real spend-vs-allocation data business_strategy's own reallocate_resources decision is
     * based on, and what the admin dashboard's per-area table shows the owner.
     *
     * Also carries tokens and wall-clock duration, Issue #81's "measure computational effort
     * independently of expenditure": a free or heavily-cached call still shows real,
     * non-zero effort here even when cost_cents reads near zero.
     *
     * @return array<string, array{today_cost_cents: float, all_time_cost_cents: float, today_calls: int, all_time_calls: int, today_tokens: int, all_time_tokens: int, today_duration_ms: int, all_time_duration_ms: int}>
     */
    public function areaBreakdown(): array
    {
        $statement = $this->db->query(
            "SELECT
                functional_area AS area,
                SUM(CASE WHEN status != 'proposed' AND DATE(created_at) = CURDATE() THEN cost_cents ELSE 0 END) AS today_cost_cents,
                SUM(CASE WHEN status != 'proposed' THEN cost_cents ELSE 0 END) AS all_time_cost_cents,
                SUM(CASE WHEN status != 'proposed' AND DATE(created_at) = CURDATE() THEN 1 ELSE 0 END) AS today_calls,
                SUM(CASE WHEN status != 'proposed' THEN 1 ELSE 0 END) AS all_time_calls,
                SUM(CASE WHEN status != 'proposed' AND DATE(created_at) = CURDATE() THEN prompt_tokens + completion_tokens ELSE 0 END) AS today_tokens,
                SUM(CASE WHEN status != 'proposed' THEN prompt_tokens + completion_tokens ELSE 0 END) AS all_time_tokens,
                SUM(CASE WHEN status != 'proposed' AND DATE(created_at) = CURDATE() THEN duration_ms ELSE 0 END) AS today_duration_ms,
                SUM(CASE WHEN status != 'proposed' THEN duration_ms ELSE 0 END) AS all_time_duration_ms
             FROM agent_proposals
             WHERE functional_area IS NOT NULL
             GROUP BY area",
        );

        $breakdown = [];
        foreach ($statement->fetchAll() as $row) {
            $breakdown[$row['area']] = [
                'today_cost_cents' => (float) $row['today_cost_cents'],
                'all_time_cost_cents' => (float) $row['all_time_cost_cents'],
                'today_calls' => (int) $row['today_calls'],
                'all_time_calls' => (int) $row['all_time_calls'],
                'today_tokens' => (int) $row['today_tokens'],
                'all_time_tokens' => (int) $row['all_time_tokens'],
                'today_duration_ms' => (int) $row['today_duration_ms'],
                'all_time_duration_ms' => (int) $row['all_time_duration_ms'],
            ];
        }

        return $breakdown;
    }

    /**
     * Today's and all-time settled cost and call counts broken down by model_tier
     * (frontier/cheap/in_house), plus, for the cheap tier specifically, how many of its calls
     * failed -- the per-tier consumption/throughput/failure reporting the owner asked for.
     *
     * Also carries tokens and wall-clock duration per tier -- the in_house tier in particular
     * is expected to settle at cost_cents near zero while still doing real, measurable work.
     *
     * @return array<string, array{today_cost_cents: float, all_time_cost_cents: float, today_calls: int, all_time_calls: int, all_time_failed_calls: int, today_tokens: int, all_time_tokens: int, today_duration_ms: int, all_time_duration_ms: int}>
     */
    public function tierBreakdown(): array
    {
        $statement = $this->db->query(
            "SELECT
                COALESCE(model_tier, 'unknown') AS tier,
                SUM(CASE WHEN status != 'proposed' AND DATE(created_at) = CURDATE() THEN cost_cents ELSE 0 END) AS today_cost_cents,
                SUM(CASE WHEN status != 'proposed' THEN cost_cents ELSE 0 END) AS all_time_cost_cents,
                SUM(CASE WHEN status != 'proposed' AND DATE(created_at) = CURDATE() THEN 1 ELSE 0 END) AS today_calls,
                SUM(CASE WHEN status != 'proposed' THEN 1 ELSE 0 END) AS all_time_calls,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS all_time_failed_calls,
                SUM(CASE WHEN status != 'proposed' AND DATE(created_at) = CURDATE() THEN prompt_tokens + completion_tokens ELSE 0 END) AS today_tokens,
                SUM(CASE WHEN status != 'proposed' THEN prompt_tokens + completion_tokens ELSE 0 END) AS all_time_tokens,
                SUM(CASE WHEN status != 'proposed' AND DATE(created_at) = CURDATE() THEN duration_ms ELSE 0 END) AS today_duration_ms,
                SUM(CASE WHEN status != 'proposed' THEN duration_ms ELSE 0 END) AS all_time_duration_ms
             FROM agent_proposals
             WHERE model_tier IS NOT NULL
             GROUP BY tier",
        );

        $breakdown = [];
        foreach ($statement->fetchAll() as $row) {
            $breakdown[$row['tier']] = [
                'today_cost_cents' => (float) $row['today_cost_cents'],
                'all_time_cost_cents' => (float) $row['all_time_cost_cents'],
                'today_calls' => (int) $row['today_calls'],
                'all_time_calls' => (int) $row['all_time_calls'],
                'all_time_failed_calls' => (int) $row['all_time_failed_calls'],
                'today_tokens' => (int) $row['today_tokens'],
                'all_time_tokens' => (int) $row['all_time_tokens'],
                'today_duration_ms' => (int) $row['today_duration_ms'],
                'all_time_duration_ms' => (int) $row['all_time_duration_ms'],
            ];
        }

        return $breakdown;
    }
}
