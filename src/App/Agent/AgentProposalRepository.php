<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use PDO;

/** The cost/usage ledger and audit trail for every proposal the agent's provider has made. */
final class AgentProposalRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @param array<string, mixed> $context */
    public function record(string $taskType, array $context, string $provider, string $model): int
    {
        $statement = $this->db->prepare(
            'INSERT INTO agent_proposals (task_type, context, provider, model) VALUES (?, ?, ?, ?)',
        );
        $statement->execute([$taskType, json_encode($context, JSON_THROW_ON_ERROR), $provider, $model]);

        return (int) $this->db->lastInsertId();
    }

    /** @param array{action_type: string, action_payload: array<string, mixed>, rationale: string, model: string, prompt_tokens: int, completion_tokens: int, cost_cents: int} $proposal */
    public function fillProposal(int $id, array $proposal): void
    {
        $statement = $this->db->prepare(
            'UPDATE agent_proposals SET action_type = ?, action_payload = ?, rationale = ?,
                model = ?, prompt_tokens = ?, completion_tokens = ?, cost_cents = ? WHERE id = ?',
        );
        $statement->execute([
            $proposal['action_type'],
            json_encode($proposal['action_payload'], JSON_THROW_ON_ERROR),
            $proposal['rationale'],
            $proposal['model'],
            $proposal['prompt_tokens'],
            $proposal['completion_tokens'],
            $proposal['cost_cents'],
            $id,
        ]);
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

    /** Sum of executed proposals' cost today, in cents: what today's AI spending has already committed. */
    public function costTodayCents(): int
    {
        $statement = $this->db->query(
            "SELECT COALESCE(SUM(cost_cents), 0) FROM agent_proposals WHERE status = 'executed' AND DATE(created_at) = CURDATE()",
        );

        return (int) $statement->fetchColumn();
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
