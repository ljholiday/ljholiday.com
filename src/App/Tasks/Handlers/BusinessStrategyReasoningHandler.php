<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use LjHoliday\App\Agent\FunctionalAreaMetricsService;
use LjHoliday\App\Agent\OpportunityRepository;
use LjHoliday\App\Business\DiscoveryRepository;
use LjHoliday\App\Business\EngineeringTicketRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\ProductRepository;

/**
 * Business strategy: the function that sets and revises the objectives every other area reads,
 * routes a genuine capability gap to engineering (one of the other five areas this reweights),
 * and -- through reallocate_resources -- is the only one permitted to change each of the
 * other five areas' own scheduling weight (Issue #81: a relative share of
 * FunctionalAreaScheduler's workload-driven turns, not a dollar budget), based on their own
 * real spend/token/duration-vs-outcome data, not a fixed formula. The lowest-trust surface of
 * the six in one sense (it can reweight the others) and one of the smallest in another (10% of
 * the weight), reasoning least often and with the broadest view.
 */
final class BusinessStrategyReasoningHandler extends FunctionalAreaReasoningHandler
{
    public function __construct(
        \LjHoliday\App\Agent\FunctionalAreaRepository $areas,
        \LjHoliday\App\Agent\ObjectiveRepository $objectives,
        \LjHoliday\App\Agent\AgentProposalRepository $proposals,
        \LjHoliday\App\Agent\AgentService $agent,
        \LjHoliday\App\Business\ActivityLog $activity,
        \LjHoliday\App\Agent\AgentReasoningGuard $guard,
        private readonly EngineeringTicketRepository $engineeringTickets,
        private readonly OpportunityRepository $opportunities,
        private readonly ProductRepository $products,
        private readonly LedgerRepository $ledger,
        private readonly FunctionalAreaMetricsService $metrics,
        private readonly DiscoveryRepository $discoveries,
    ) {
        parent::__construct($areas, $objectives, $proposals, $agent, $activity, $guard);
    }

    public function areaKey(): string
    {
        return 'business_strategy';
    }

    /**
     * Unconditionally true, same reasoning as MarketResearchReasoningHandler::hasBacklog():
     * there is always something strategic to check (objectives, engineering gaps,
     * spend-vs-outcome across the other four areas). This area's own weight (10%), not
     * backlog scarcity, is what paces how often it actually reasons.
     */
    public function hasBacklog(): bool
    {
        return true;
    }

    public function allowedActions(): array
    {
        return ['set_objective', 'report_technical_limitation', 'reallocate_resources', 'note'];
    }

    protected function buildContext(array $activeObjectives): array
    {
        $areaBreakdown = $this->proposals->areaBreakdown();
        $tierBreakdown = $this->proposals->tierBreakdown();
        $triageStats = $this->discoveries->triageStats();

        $productTotals = [];
        foreach ($this->ledger->totalsByProduct() as $row) {
            $productTotals[$row['slug']] = $row['revenue_cents'];
        }

        return [
            'active_objectives' => $activeObjectives,
            // Each active objective's own real opportunity/product lifecycle -- the one piece
            // of visibility this area needs to judge when an objective genuinely is done, since
            // set_objective is exclusively this area's own action and no other area's context
            // carries objective status at all.
            'objective_progress' => array_map(
                fn (array $o): array => [
                    'objective_id' => (int) $o['id'],
                    'opportunities' => array_map(
                        function (array $opp) use ($productTotals): array {
                            $product = $opp['product_id'] !== null ? $this->products->findById((int) $opp['product_id']) : null;

                            return [
                                'opportunity_id' => (int) $opp['id'],
                                'opportunity_status' => $opp['status'],
                                'product_slug' => $product['slug'] ?? null,
                                'product_status' => $product['status'] ?? null,
                                'product_revenue_cents' => $product !== null ? (int) ($productTotals[$product['slug']] ?? 0) : null,
                            ];
                        },
                        $this->opportunities->allForObjective((int) $o['id']),
                    ),
                ],
                $activeObjectives,
            ),
            'functional_areas' => array_map(
                static fn (array $a): array => [
                    'area_key' => $a['area_key'],
                    'label' => $a['label'],
                    'weight_percent' => (float) $a['weight_percent'],
                    'consecutive_failure_count' => (int) $a['consecutive_failure_count'],
                    'last_failure_reason' => $a['last_failure_reason'],
                    'last_reallocated_at' => $a['last_reallocated_at'],
                    'last_reallocation_rationale' => $a['last_reallocation_rationale'],
                    'today_cost_cents' => $areaBreakdown[$a['area_key']]['today_cost_cents'] ?? 0.0,
                    'all_time_cost_cents' => $areaBreakdown[$a['area_key']]['all_time_cost_cents'] ?? 0.0,
                    'today_calls' => $areaBreakdown[$a['area_key']]['today_calls'] ?? 0,
                    'all_time_calls' => $areaBreakdown[$a['area_key']]['all_time_calls'] ?? 0,
                    // Issue #81's measured-effort figures, independent of expenditure: still
                    // real and non-zero for an area whose calls settle near $0 (the in_house
                    // tier in particular).
                    'today_tokens' => $areaBreakdown[$a['area_key']]['today_tokens'] ?? 0,
                    'all_time_tokens' => $areaBreakdown[$a['area_key']]['all_time_tokens'] ?? 0,
                    'today_duration_ms' => $areaBreakdown[$a['area_key']]['today_duration_ms'] ?? 0,
                    'all_time_duration_ms' => $areaBreakdown[$a['area_key']]['all_time_duration_ms'] ?? 0,
                ],
                $this->areas->all(),
            ),
            // How well the cheap tier's own triage judgment is actually working: a promising
            // verdict that frontier goes on to evaluate is the escalation this is meant to
            // produce; a near-zero rate among many promising verdicts means triage is flagging
            // discoveries frontier never actually acts on.
            'model_tier_performance' => array_map(
                static fn (string $tier): array => [
                    'tier' => $tier,
                    'today_cost_cents' => $tierBreakdown[$tier]['today_cost_cents'] ?? 0.0,
                    'all_time_cost_cents' => $tierBreakdown[$tier]['all_time_cost_cents'] ?? 0.0,
                    'today_calls' => $tierBreakdown[$tier]['today_calls'] ?? 0,
                    'all_time_calls' => $tierBreakdown[$tier]['all_time_calls'] ?? 0,
                    'all_time_failed_calls' => $tierBreakdown[$tier]['all_time_failed_calls'] ?? 0,
                    'today_tokens' => $tierBreakdown[$tier]['today_tokens'] ?? 0,
                    'all_time_tokens' => $tierBreakdown[$tier]['all_time_tokens'] ?? 0,
                    'today_duration_ms' => $tierBreakdown[$tier]['today_duration_ms'] ?? 0,
                    'all_time_duration_ms' => $tierBreakdown[$tier]['all_time_duration_ms'] ?? 0,
                ],
                array_map(static fn (\LjHoliday\App\Agent\ModelTier $t): string => $t->key(), \LjHoliday\App\Agent\ModelTier::cases()),
            ),
            'discovery_triage' => [
                'pending' => $triageStats['pending'],
                'promising' => $triageStats['promising'],
                'discarded' => $triageStats['discarded'],
                'promising_escalated_to_frontier' => $triageStats['promising_and_evaluated'],
            ],
            'commercial_funnel' => $this->metrics->commercialFunnel(),
            'engineering_tickets' => [
                'open' => array_map(
                    static fn (array $t): array => ['id' => (int) $t['id'], 'description' => $t['description']],
                    $this->engineeringTickets->open(20),
                ),
                'recently_resolved' => array_map(
                    static fn (array $t): array => ['id' => (int) $t['id'], 'description' => $t['description'], 'resolution_summary' => $t['resolution_summary']],
                    $this->engineeringTickets->recentlyResolved(5),
                ),
            ],
            'recent_proposals' => array_map(
                static fn (array $p): array => [
                    'action_type' => $p['action_type'],
                    'status' => $p['status'],
                    'rationale' => $p['rationale'],
                    'rejection_reason' => $p['rejection_reason'],
                    'action_payload' => $p['action_payload'] !== null
                        ? json_decode((string) $p['action_payload'], true)
                        : null,
                ],
                $this->proposals->recentForArea($this->areaKey(), 10),
            ),
        ];
    }

    protected function promptText(): string
    {
        return 'You are this business\'s strategy function, acting independently of customer '
            . 'acquisition, market research, product development and site maintenance, which '
            . 'each reason on their own schedule, driven by their own real workload and their '
            . 'own weight_percent share of FunctionalAreaScheduler\'s turns -- never a fixed '
            . 'daily dollar budget any more. Take the single next bounded action that sets '
            . 'direction for the whole business, using functional_areas\' own real '
            . 'spend/token/duration-vs-call-count history, not impression. set_objective '
            . 'creates, revises or closes what every other area reads as active_objectives -- '
            . 'mark one completed or blocked once it genuinely is, using objective_progress\'s '
            . 'own real opportunity/product lifecycle for that objective (a product_status of '
            . 'retired with real product_revenue_cents is a completed run), never a guess about '
            . 'work the other areas have not yet reported through it. reallocate_resources '
            . 'changes every area\'s own weight_percent at once (they must sum to exactly 100) '
            . 'with a real rationale grounded in functional_areas\' own data -- an area with a '
            . 'repeated consecutive_failure_count, or that is clearly spending or computing '
            . 'without producing anything, is a reason to reduce its weight; one producing '
            . 'results worth more attention is a reason to grow it, since a higher weight means '
            . 'it wins more of FunctionalAreaScheduler\'s turns, not a bigger budget. '
            . 'model_tier_performance and discovery_triage are a second, independent lens on '
            . 'the same effort -- which model class, not which function -- and a near-zero '
            . 'promising_escalated_to_frontier against many promising verdicts means the cheap '
            . 'or in_house tier\'s own triage judgment is miscalibrated, worth a '
            . 'report_technical_limitation rather than a reallocation, since no weight_percent '
            . 'change fixes a bad classifier. commercial_funnel is the whole business\'s real '
            . 'outcome -- discoveries, conversations, completed acquisition attempts, product '
            . 'visitors, checkout starts, sales and net_profit_cents -- the actual measure of '
            . 'whether the current weighting is working, not the spend or token figures alone. '
            . 'Do not reallocate on a whim with no evidence behind it; this is the one action in '
            . 'the whole business that changes how every other function\'s own turns are weighted. '
            . 'report_technical_limitation routes a genuine capability gap (not a commercial '
            . 'choice) to engineering -- check engineering_tickets.open before repeating a report '
            . 'already on file, and recently_resolved for a capability that may now exist. If '
            . 'nothing here currently needs your attention, record a brief note saying so, rather '
            . 'than reallocating or changing an objective without real cause.';
    }
}
