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
                "INSERT INTO agent_proposals (task_type, context, provider, model, cost_cents, status)
                 VALUES (?, ?, ?, '', ?, 'proposed')",
            );
            $insert->execute([$taskType, json_encode($context, JSON_THROW_ON_ERROR), $provider, $estimatedMaxCostCents]);

            return (int) $this->db->lastInsertId();
        } finally {
            $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([self::BUDGET_LOCK_NAME]);
        }
    }

    /** Settles a reservation with the real outcome: the actual cost replaces the worst-case estimate. */
    public function settle(int $id, string $actionType, array $actionPayload, string $rationale, string $model, int $promptTokens, int $completionTokens, float $costCents): void
    {
        $statement = $this->db->prepare(
            'UPDATE agent_proposals SET action_type = ?, action_payload = ?, rationale = ?,
                model = ?, prompt_tokens = ?, completion_tokens = ?, cost_cents = ? WHERE id = ?',
        );
        $statement->execute([
            $actionType,
            json_encode($actionPayload, JSON_THROW_ON_ERROR),
            $rationale,
            $model,
            $promptTokens,
            $completionTokens,
            $costCents,
            $id,
        ]);
    }

    /** Settles a reservation to its real incurred cost when the provider call itself failed (0 if nothing was actually charged). */
    public function settleFailedCall(int $id, float $incurredCostCents): void
    {
        $this->db->prepare('UPDATE agent_proposals SET cost_cents = ? WHERE id = ?')->execute([$incurredCostCents, $id]);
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
}
