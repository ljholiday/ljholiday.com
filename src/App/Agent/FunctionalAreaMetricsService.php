<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use DomainException;
use LjHoliday\App\Business\CampaignRepository;
use LjHoliday\App\Business\DiscoveryRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\PageViewRepository;
use PDO;

/**
 * What progress actually looks like, reusing only existing, already-deterministic queries
 * (never a new judgment of its own): real commercial funnel counts across the whole business,
 * and -- alongside AgentProposalRepository's own area/tier spend breakdowns -- the cheap tier's
 * own triage escalation rate. Fed to the admin dashboard's acquisition page and to
 * BusinessStrategyReasoningHandler's own reallocation judgment alike, so the owner and the
 * business strategy function see the same numbers.
 */
final class FunctionalAreaMetricsService
{
    public function __construct(
        private readonly PDO $db,
        private readonly PageViewRepository $pageViews,
        private readonly LedgerRepository $ledger,
        private readonly DiscoveryRepository $discoveries,
        private readonly CampaignRepository $campaigns,
    ) {
    }

    /**
     * @return array{
     *     discoveries_found: int, discoveries_qualified: int, open_conversations: int,
     *     acquisition_attempts_completed: int, product_visitors_last_7_days: int,
     *     product_visitors_all_time: int, checkout_sessions_initiated: int,
     *     sales_completed: int, net_profit_cents: int,
     * }
     */
    public function commercialFunnel(): array
    {
        $productViews = $this->pageViews->totalsForAllSlugs('product');

        return [
            'discoveries_found' => (int) $this->db->query('SELECT COUNT(*) FROM discoveries')->fetchColumn(),
            'discoveries_qualified' => (int) $this->db->query(
                "SELECT COUNT(*) FROM discoveries WHERE triage_status = 'promising' OR commercial_relevance IN ('medium', 'high')",
            )->fetchColumn(),
            'open_conversations' => (int) $this->db->query(
                "SELECT COUNT(*) FROM social_conversations WHERE status IN ('open', 'awaiting_reply')",
            )->fetchColumn(),
            'acquisition_attempts_completed' => (int) $this->db->query(
                "SELECT COUNT(*) FROM social_publications WHERE status = 'published'",
            )->fetchColumn(),
            'product_visitors_last_7_days' => array_sum(array_column($productViews, 'last_7_days')),
            'product_visitors_all_time' => array_sum(array_column($productViews, 'all_time')),
            'checkout_sessions_initiated' => (int) $this->db->query('SELECT COUNT(*) FROM orders')->fetchColumn(),
            'sales_completed' => (int) $this->db->query('SELECT COUNT(*) FROM orders WHERE paid_at IS NOT NULL')->fetchColumn(),
            'net_profit_cents' => $this->ledger->totals()['net_cents'],
        ];
    }

    /**
     * Issue #85 corrective action (#88): the single named figure a report_technical_limitation
     * (or a resolve_ticket re-measurement) actually points at, read fresh from this same
     * commercialFunnel() every time -- never a value the caller asserts in free text -- so a
     * ticket's own before/after comparison is checkable against a real number, not a claim.
     */
    public function metricValue(string $name): float
    {
        $funnel = $this->commercialFunnel();
        if (!array_key_exists($name, $funnel)) {
            throw new DomainException(
                "Unknown metric: {$name}. Must be one of: " . implode(', ', array_keys($funnel)),
            );
        }

        return (float) $funnel[$name];
    }

    /**
     * Issue #85 corrective action (#87): business_strategy's own objective_progress never
     * showed campaign existence, discovery count, or per-objective outcome at all -- only the
     * product's own revenue. This lets it distinguish, for one active objective: no acquisition
     * activity recorded at all (every count here zero) from activity recorded with zero outcome
     * (a campaign exists and has been evaluated, but latest_campaign_primary_metric_value and
     * consecutive_no_improvement_evaluations show it is not moving).
     *
     * @return array{
     *     discoveries_count: int, campaigns_count: int, campaigns_active_count: int,
     *     latest_campaign_status: ?string, latest_campaign_decision: ?string,
     *     latest_campaign_primary_metric_value: ?float, latest_campaign_consecutive_no_improvement_evaluations: ?int,
     * }
     */
    public function objectiveAcquisitionActivity(int $objectiveId): array
    {
        $campaigns = $this->campaigns->forObjective($objectiveId);
        $mostRecent = $campaigns[0] ?? null;
        $latestEvaluation = $mostRecent !== null ? ($this->campaigns->evaluationsFor((int) $mostRecent['id'])[0] ?? null) : null;

        return [
            'discoveries_count' => $this->discoveries->countForObjective($objectiveId),
            'campaigns_count' => count($campaigns),
            'campaigns_active_count' => count(array_filter($campaigns, static fn (array $c): bool => $c['status'] === 'active')),
            'latest_campaign_status' => $mostRecent['status'] ?? null,
            'latest_campaign_decision' => $latestEvaluation['decision'] ?? null,
            'latest_campaign_primary_metric_value' => $latestEvaluation !== null ? (float) $latestEvaluation['primary_metric_value'] : null,
            'latest_campaign_consecutive_no_improvement_evaluations' => $mostRecent !== null ? (int) $mostRecent['consecutive_no_improvement_evaluations'] : null,
        ];
    }
}
