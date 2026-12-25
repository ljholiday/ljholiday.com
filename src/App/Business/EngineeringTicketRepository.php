<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

use PDO;

/**
 * The durable queue through which the business agent reports a technical limitation directly,
 * so an engineering process can receive, prioritize and resolve it without the owner copying
 * diagnostic text between agents. A ticket is deduplicated against any other still-open ticket
 * with the same normalized description -- a recurring failure must inform the next decision
 * (the agent should stop retrying what is already known to be blocked and report once, not
 * generate a fresh ticket every reasoning cycle it recurs in), but it is never silently merged
 * away: each report's own evidence is appended, not discarded.
 */
final class EngineeringTicketRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * $expectedMetricName/$baselineMetricValue are Issue #85 corrective action (#88): the
     * specific commercial_funnel figure this limitation is expected to move, and its real
     * value at the moment of report -- captured by the caller from
     * FunctionalAreaMetricsService::metricValue(), never asserted here, so resolve() can later
     * check against a real before/after pair instead of a free-text claim. Both stay null for a
     * limitation with no single commercial figure to point at; such a ticket can still be
     * resolved, just never verified.
     *
     * @return array{id: int, created: bool} the matched or newly created ticket id, and whether this call actually created it
     */
    public function report(string $description, ?string $evidence, ?int $objectiveId, ?string $expectedMetricName = null, ?float $baselineMetricValue = null): array
    {
        $dedupKey = hash('sha256', mb_strtolower(trim($description)));

        $existing = $this->db->prepare(
            "SELECT id FROM engineering_tickets WHERE dedup_key = ? AND status = 'open' LIMIT 1",
        );
        $existing->execute([$dedupKey]);
        $existingId = $existing->fetchColumn();
        if ($existingId !== false) {
            return ['id' => (int) $existingId, 'created' => false];
        }

        $statement = $this->db->prepare(
            'INSERT INTO engineering_tickets
             (objective_id, description, evidence, expected_metric_name, baseline_metric_value, baseline_captured_at, dedup_key, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        );
        $statement->execute([
            $objectiveId, $description, $evidence, $expectedMetricName, $baselineMetricValue,
            $baselineMetricValue !== null ? date('Y-m-d H:i:s') : null, $dedupKey, 'open',
        ]);

        return ['id' => (int) $this->db->lastInsertId(), 'created' => true];
    }

    /** @return list<array<string, mixed>> */
    public function open(int $limit = 50): array
    {
        $statement = $this->db->prepare('SELECT * FROM engineering_tickets WHERE status = \'open\' ORDER BY created_at LIMIT ' . max(1, $limit));
        $statement->execute();

        return $statement->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    public function recentlyResolved(int $limit = 10): array
    {
        $statement = $this->db->prepare('SELECT * FROM engineering_tickets WHERE status = \'resolved\' ORDER BY resolved_at DESC LIMIT ' . max(1, $limit));
        $statement->execute();

        return $statement->fetchAll();
    }

    /**
     * $verifiedMetricValue is Issue #85 corrective action (#88): the same expected_metric_name
     * re-measured right now by the caller (FunctionalAreaMetricsService::metricValue()), never
     * asserted in $resolutionSummary's free text. When this ticket has a baseline_metric_value
     * on file, verification_outcome is set here from the real comparison -- 'effective' only if
     * the re-measured value is strictly better than the baseline, 'ineffective' otherwise
     * (including unchanged) -- so a resolution that did not actually move the thing it claimed
     * to fix is never indistinguishable from one that did. Null when this ticket was never
     * given a metric to verify against; such a ticket resolves exactly as before, with no
     * verification claim either way.
     */
    public function resolve(int $id, string $resolutionSummary, ?float $verifiedMetricValue = null): void
    {
        $ticket = $this->find($id);
        $outcome = null;
        if ($ticket !== null && $verifiedMetricValue !== null && $ticket['baseline_metric_value'] !== null) {
            $outcome = $verifiedMetricValue > (float) $ticket['baseline_metric_value'] ? 'effective' : 'ineffective';
        }

        $statement = $this->db->prepare(
            "UPDATE engineering_tickets SET status = 'resolved', resolution_summary = ?, resolved_at = NOW(),
             verified_metric_value = ?, verified_at = ?, verification_outcome = ?
             WHERE id = ? AND status = 'open'",
        );
        $statement->execute([
            $resolutionSummary, $verifiedMetricValue, $verifiedMetricValue !== null ? date('Y-m-d H:i:s') : null, $outcome, $id,
        ]);
    }

    /**
     * Records which engineering-registry job is now the one outstanding for this ticket, and
     * the stage that submitting it moves the ticket to -- the job's own live status is never
     * stored here, only read fresh from the registry when EngineeringReasoningHandler next
     * builds its context. sandbox_job_id and deploy_job_id are independent columns (a ticket
     * can have a sandbox job and a deploy job outstanding at different points, never both
     * meaningfully at once in the current workflow, but neither overwrites unrelated state).
     */
    public function recordSandboxJob(int $id, int $jobId, string $stage): void
    {
        $statement = $this->db->prepare(
            'UPDATE engineering_tickets SET sandbox_job_id = ?, stage = ? WHERE id = ?',
        );
        $statement->execute([$jobId, $stage, $id]);
    }

    public function recordDeployJob(int $id, int $jobId, string $stage, ?int $prNumber = null): void
    {
        if ($prNumber !== null) {
            $statement = $this->db->prepare(
                'UPDATE engineering_tickets SET deploy_job_id = ?, stage = ?, pr_number = ? WHERE id = ?',
            );
            $statement->execute([$jobId, $stage, $prNumber, $id]);

            return;
        }

        $statement = $this->db->prepare(
            'UPDATE engineering_tickets SET deploy_job_id = ?, stage = ? WHERE id = ?',
        );
        $statement->execute([$jobId, $stage, $id]);
    }

    public function updateStage(int $id, string $stage, ?string $note = null): void
    {
        $statement = $this->db->prepare(
            'UPDATE engineering_tickets SET stage = ?, last_job_note = ? WHERE id = ?',
        );
        $statement->execute([$stage, $note, $id]);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $statement = $this->db->prepare('SELECT * FROM engineering_tickets WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }
}
