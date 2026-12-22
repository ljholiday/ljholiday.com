<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

use DomainException;
use PDO;

/**
 * Records a billable provider call made outside any agent_proposals task -- a manual or
 * diagnostic verification against a real AI or search provider. Never a substitute for
 * agent_proposals (a real task's proposal belongs there, settled through AgentService) or for
 * ledger_entries (a real commerce transaction belongs there, in whole cents); this exists
 * specifically for the gap between the two: fractional-cent provider spend that was never
 * part of a task.
 */
final class AdministrativeExpenseRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * A worst-case figure reserved before a diagnostic call is made, or before its real
     * outcome is known. Returns the new row's id, to confirm() once the real cost is known.
     */
    public function recordEstimated(string $provider, ?string $model, string $description, float $costCents): int
    {
        $this->insert($provider, $model, $description, $costCents, 0, 0, 'estimated', null);

        return (int) $this->db->lastInsertId();
    }

    /** Settles a reservation with the real outcome: the actual cost replaces the worst-case estimate. */
    public function confirm(int $id, float $costCents, int $promptTokens = 0, int $completionTokens = 0): void
    {
        $statement = $this->db->prepare(
            "UPDATE administrative_expenses SET status = 'confirmed', cost_cents = ?,
                prompt_tokens = ?, completion_tokens = ? WHERE id = ?",
        );
        $statement->execute([$costCents, $promptTokens, $completionTokens, $id]);
        if ($statement->rowCount() === 0) {
            throw new DomainException("Administrative expense #{$id} does not exist.");
        }
    }

    /**
     * Records a call whose real cost is already known in full, with no separate estimate
     * phase -- reconciling a charge that already happened, rather than one this process is
     * about to make.
     */
    public function recordConfirmed(
        string $provider,
        ?string $model,
        string $description,
        float $costCents,
        int $promptTokens = 0,
        int $completionTokens = 0,
        ?string $occurredAt = null,
    ): int {
        $this->insert($provider, $model, $description, $costCents, $promptTokens, $completionTokens, 'confirmed', $occurredAt);

        return (int) $this->db->lastInsertId();
    }

    /**
     * Sum of every recorded call, estimated or confirmed, all-time: both represent real money
     * that either will be or already has been spent, the same discipline
     * AgentProposalRepository::costAllTimeCents() already applies to an unsettled reservation.
     */
    public function totalCents(): float
    {
        return (float) $this->db->query('SELECT COALESCE(SUM(cost_cents), 0) FROM administrative_expenses')->fetchColumn();
    }

    /** @return array{estimated_count: int, confirmed_count: int, total_cents: float} */
    public function summary(): array
    {
        $row = $this->db->query(
            "SELECT
                SUM(CASE WHEN status = 'estimated' THEN 1 ELSE 0 END) AS estimated_count,
                SUM(CASE WHEN status = 'confirmed' THEN 1 ELSE 0 END) AS confirmed_count,
                COALESCE(SUM(cost_cents), 0) AS total_cents
             FROM administrative_expenses",
        )->fetch();

        return [
            'estimated_count' => (int) ($row['estimated_count'] ?? 0),
            'confirmed_count' => (int) ($row['confirmed_count'] ?? 0),
            'total_cents' => (float) ($row['total_cents'] ?? 0),
        ];
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $statement = $this->db->prepare('SELECT * FROM administrative_expenses WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array<string, mixed>> */
    public function recent(int $limit = 25): array
    {
        $statement = $this->db->prepare('SELECT * FROM administrative_expenses ORDER BY id DESC LIMIT ?');
        $statement->bindValue(1, $limit, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    private function insert(
        string $provider,
        ?string $model,
        string $description,
        float $costCents,
        int $promptTokens,
        int $completionTokens,
        string $status,
        ?string $occurredAt,
    ): void {
        $statement = $this->db->prepare(
            'INSERT INTO administrative_expenses
                (provider, model, description, prompt_tokens, completion_tokens, status, cost_cents, occurred_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, COALESCE(?, NOW()))',
        );
        $statement->execute([$provider, $model, $description, $promptTokens, $completionTokens, $status, $costCents, $occurredAt]);
    }
}
