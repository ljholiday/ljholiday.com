<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

use DomainException;
use PDO;

/**
 * Campaign lifecycle: draft -> active -> paused/completed/terminated, mirroring the product
 * lifecycle's explicit-verb style (publish/retire, never one generic "update"). A campaign is
 * always scoped to one business and one of that business's own objectives.
 */
final class CampaignRepository
{
    /**
     * Issue #85 corrective action (#88): how many consecutive 'adjust' evaluations with no
     * measurable improvement in primary_metric_value a campaign may accumulate before
     * recordEvaluation() refuses a further identical 'adjust' and forces a genuinely different
     * decision (continue, expand or terminate) instead -- the same auto-block threshold used
     * elsewhere in this codebase (FunctionalAreaReasoningHandler::MAX_CONSECUTIVE_REASONING_FAILURES),
     * so one campaign cannot accumulate indefinitely many unproductive rounds.
     */
    private const MAX_CONSECUTIVE_NO_IMPROVEMENT_ADJUSTMENTS = 3;

    public function __construct(private readonly PDO $db)
    {
    }

    /** @param list<string> $channels platform_keys @param array<string, mixed> $schedule */
    public function create(
        int $businessId,
        int $objectiveId,
        ?int $productId,
        string $name,
        string $acquisitionHypothesis,
        ?string $audience,
        array $channels,
        ?string $contentStrategy,
        array $schedule,
        int $resourceAllocationCents,
        ?string $successCriteria,
    ): int {
        $statement = $this->db->prepare(
            'INSERT INTO campaigns (business_id, objective_id, product_id, name, acquisition_hypothesis, audience,
             channels, content_strategy, schedule, resource_allocation_cents, success_criteria)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        );
        $statement->execute([
            $businessId, $objectiveId, $productId, $name, $acquisitionHypothesis, $audience,
            json_encode($channels, JSON_THROW_ON_ERROR), $contentStrategy,
            json_encode($schedule, JSON_THROW_ON_ERROR), $resourceAllocationCents, $successCriteria,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function updateStrategy(int $id, ?string $contentStrategy, ?string $acquisitionHypothesis, ?string $audience): void
    {
        $statement = $this->db->prepare(
            'UPDATE campaigns SET content_strategy = COALESCE(?, content_strategy),
             acquisition_hypothesis = COALESCE(?, acquisition_hypothesis), audience = COALESCE(?, audience) WHERE id = ?',
        );
        $statement->execute([$contentStrategy, $acquisitionHypothesis, $audience, $id]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException("No campaign is registered with id: {$id}");
        }
    }

    public function activate(int $id): void
    {
        $this->transition($id, ['draft', 'paused'], 'active');
    }

    public function pause(int $id): void
    {
        $this->transition($id, ['active'], 'paused');
    }

    public function complete(int $id): void
    {
        $this->transition($id, ['active', 'paused'], 'completed');
    }

    public function terminate(int $id): void
    {
        $this->transition($id, ['draft', 'active', 'paused'], 'terminated');
    }

    public function linkAccount(int $campaignId, int $socialAccountId): void
    {
        $statement = $this->db->prepare(
            'INSERT IGNORE INTO campaign_social_accounts (campaign_id, social_account_id) VALUES (?, ?)',
        );
        $statement->execute([$campaignId, $socialAccountId]);
    }

    /**
     * $primaryMetricValue is the one number the evaluator is actually judging this campaign
     * against -- whatever success_criteria names (conversions, signups, replies, ...) -- kept
     * separate from the freeform $metrics blob precisely so it can be compared cycle over
     * cycle without parsing arbitrary keys. Issue #85 corrective action (#88): refuses a fourth
     * (or later) consecutive 'adjust' decision that still shows no improvement over the
     * previous recorded value, the same way every other structural refusal in this codebase
     * throws DomainException for AgentService::act() to settle as a rejection -- recent_proposals
     * then carries this exact reason back to the next reasoning cycle.
     *
     * @param array<string, mixed> $metrics
     */
    public function recordEvaluation(int $campaignId, array $metrics, string $narrative, string $decision, float $primaryMetricValue): int
    {
        if (!in_array($decision, ['continue', 'adjust', 'expand', 'terminate'], true)) {
            throw new DomainException("Unknown campaign evaluation decision: {$decision}");
        }
        $campaign = $this->find($campaignId);
        if ($campaign === null) {
            throw new DomainException("No campaign is registered with id: {$campaignId}");
        }

        $priorStreak = (int) $campaign['consecutive_no_improvement_evaluations'];
        $previous = $this->evaluationsFor($campaignId)[0] ?? null;
        $previousValue = $previous !== null ? (float) $previous['primary_metric_value'] : null;
        $isNoImprovement = $previousValue === null ? $primaryMetricValue <= 0.0 : $primaryMetricValue <= $previousValue;

        if ($decision === 'adjust' && $isNoImprovement && $priorStreak >= self::MAX_CONSECUTIVE_NO_IMPROVEMENT_ADJUSTMENTS) {
            throw new DomainException(
                "Campaign {$campaignId} has had {$priorStreak} consecutive 'adjust' evaluations with no "
                . "improvement in its primary metric (now {$primaryMetricValue}, no better than the last "
                . 'recorded ' . ($previousValue ?? 0.0) . '). Choose expand, terminate, or a materially '
                . 'different next step instead of another adjust.',
            );
        }

        $statement = $this->db->prepare(
            'INSERT INTO campaign_evaluations (campaign_id, metrics, narrative, decision, primary_metric_value) VALUES (?, ?, ?, ?, ?)',
        );
        $statement->execute([$campaignId, json_encode($metrics, JSON_THROW_ON_ERROR), $narrative, $decision, $primaryMetricValue]);
        $evaluationId = (int) $this->db->lastInsertId();

        $newStreak = ($decision === 'adjust' && $isNoImprovement) ? $priorStreak + 1 : 0;
        $this->db->prepare('UPDATE campaigns SET consecutive_no_improvement_evaluations = ? WHERE id = ?')
            ->execute([$newStreak, $campaignId]);

        return $evaluationId;
    }

    /** @return list<array<string, mixed>> */
    public function evaluationsFor(int $campaignId): array
    {
        $statement = $this->db->prepare('SELECT * FROM campaign_evaluations WHERE campaign_id = ? ORDER BY evaluated_at DESC');
        $statement->execute([$campaignId]);

        return array_map(static function (array $row): array {
            $row['metrics'] = json_decode((string) $row['metrics'], true);

            return $row;
        }, $statement->fetchAll());
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $statement = $this->db->prepare('SELECT * FROM campaigns WHERE id = ?');
        $statement->execute([$id]);
        $campaign = $statement->fetch();
        if ($campaign === false) {
            return null;
        }
        $campaign['channels'] = json_decode((string) $campaign['channels'], true);
        $campaign['schedule'] = json_decode((string) $campaign['schedule'], true);

        return $campaign;
    }

    /** @return list<int> social_account ids linked to this campaign */
    public function accountIdsFor(int $campaignId): array
    {
        $statement = $this->db->prepare('SELECT social_account_id FROM campaign_social_accounts WHERE campaign_id = ?');
        $statement->execute([$campaignId]);

        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<array<string, mixed>> */
    public function forBusiness(int $businessId, ?string $status = null): array
    {
        if ($status === null) {
            $statement = $this->db->prepare('SELECT * FROM campaigns WHERE business_id = ? ORDER BY id DESC');
            $statement->execute([$businessId]);
        } else {
            $statement = $this->db->prepare('SELECT * FROM campaigns WHERE business_id = ? AND status = ? ORDER BY id DESC');
            $statement->execute([$businessId, $status]);
        }

        return array_map(static function (array $row): array {
            $row['channels'] = json_decode((string) $row['channels'], true);
            $row['schedule'] = json_decode((string) $row['schedule'], true);

            return $row;
        }, $statement->fetchAll());
    }

    /** @param list<string> $fromStatuses */
    private function transition(int $id, array $fromStatuses, string $toStatus): void
    {
        $placeholders = implode(',', array_fill(0, count($fromStatuses), '?'));
        $statement = $this->db->prepare("UPDATE campaigns SET status = ? WHERE id = ? AND status IN ({$placeholders})");
        $statement->execute([$toStatus, $id, ...$fromStatuses]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException("Campaign {$id} cannot transition to {$toStatus} from its current status.");
        }
    }

    /** Issue #81's hasBacklog() signal for acquisition: is there an active campaign anywhere that still needs evaluating/steering? */
    public function existsActive(): bool
    {
        return $this->db->query("SELECT 1 FROM campaigns WHERE status = 'active' LIMIT 1")->fetchColumn() !== false;
    }

    /** Issue #85 corrective action (#86): has this specific business ever had a campaign of its own, any status, any time. */
    public function existsForBusiness(int $businessId): bool
    {
        $statement = $this->db->prepare('SELECT 1 FROM campaigns WHERE business_id = ? LIMIT 1');
        $statement->execute([$businessId]);

        return $statement->fetchColumn() !== false;
    }

    /** Issue #85 corrective action (#87): every campaign created against this specific objective, any status, any time -- campaigns.objective_id already carries this directly. @return list<array<string, mixed>> */
    public function forObjective(int $objectiveId): array
    {
        $statement = $this->db->prepare('SELECT * FROM campaigns WHERE objective_id = ? ORDER BY id DESC');
        $statement->execute([$objectiveId]);

        return array_map(static function (array $row): array {
            $row['channels'] = json_decode((string) $row['channels'], true);
            $row['schedule'] = json_decode((string) $row['schedule'], true);

            return $row;
        }, $statement->fetchAll());
    }
}
