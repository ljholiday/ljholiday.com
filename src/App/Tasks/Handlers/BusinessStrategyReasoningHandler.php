<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use LjHoliday\App\Agent\OpportunityRepository;
use LjHoliday\App\Business\EngineeringTicketRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\ProductRepository;

/**
 * Business strategy: the function that sets and revises the objectives every other area reads,
 * routes a genuine capability gap to engineering, and -- through reallocate_resources -- is the
 * only one permitted to change how much of the daily AI budget each of the other four areas
 * gets, based on their own real spend-vs-outcome data, not a fixed formula. The lowest-trust
 * surface of the five in one sense (it can move money between the others) and the smallest in
 * another (10% of the budget), reasoning least often and with the broadest view.
 */
final class BusinessStrategyReasoningHandler extends FunctionalAreaReasoningHandler
{
    public function __construct(
        \LjHoliday\App\Agent\FunctionalAreaRepository $areas,
        \LjHoliday\App\Agent\ObjectiveRepository $objectives,
        \LjHoliday\App\Agent\AgentProposalRepository $proposals,
        \LjHoliday\App\Agent\AgentService $agent,
        \LjHoliday\App\Tasks\TaskQueue $queue,
        \LjHoliday\App\Business\ActivityLog $activity,
        \LjHoliday\App\Agent\FunctionalAreaBudget $budget,
        \LjHoliday\App\Agent\AgentReasoningGuard $guard,
        private readonly EngineeringTicketRepository $engineeringTickets,
        private readonly OpportunityRepository $opportunities,
        private readonly ProductRepository $products,
        private readonly LedgerRepository $ledger,
    ) {
        parent::__construct($areas, $objectives, $proposals, $agent, $queue, $activity, $budget, $guard);
    }

    public function areaKey(): string
    {
        return 'business_strategy';
    }

    public function allowedActions(): array
    {
        return ['set_objective', 'report_technical_limitation', 'reallocate_resources', 'note'];
    }

    protected function buildContext(array $activeObjectives): array
    {
        $areaBreakdown = $this->proposals->areaBreakdown();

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
                    'allocation_percent' => (float) $a['allocation_percent'],
                    'consecutive_failure_count' => (int) $a['consecutive_failure_count'],
                    'last_failure_reason' => $a['last_failure_reason'],
                    'last_reallocated_at' => $a['last_reallocated_at'],
                    'last_reallocation_rationale' => $a['last_reallocation_rationale'],
                    'today_cost_cents' => $areaBreakdown[$a['area_key']]['today_cost_cents'] ?? 0.0,
                    'all_time_cost_cents' => $areaBreakdown[$a['area_key']]['all_time_cost_cents'] ?? 0.0,
                    'today_calls' => $areaBreakdown[$a['area_key']]['today_calls'] ?? 0,
                    'all_time_calls' => $areaBreakdown[$a['area_key']]['all_time_calls'] ?? 0,
                ],
                $this->areas->all(),
            ),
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
            . 'each reason on their own separate schedule against their own share of the daily '
            . 'AI budget. Take the single next bounded action that sets direction for the whole '
            . 'business, using functional_areas\' own real spend-vs-call-count history, not '
            . 'impression. set_objective creates, revises or closes what every other area reads '
            . 'as active_objectives -- mark one completed or blocked once it genuinely is, using '
            . 'objective_progress\'s own real opportunity/product lifecycle for that objective '
            . '(a product_status of retired with real product_revenue_cents is a completed run), '
            . 'never a guess about work the other areas have not yet reported through it. '
            . 'reallocate_resources changes every area\'s allocation_percent at once (they must '
            . 'sum to exactly 100) with a real rationale grounded in functional_areas\' own data '
            . '-- an area with a repeated consecutive_failure_count or that is clearly spending '
            . 'its share without producing anything is a reason to reduce it; one that is '
            . 'producing results worth more attention is a reason to grow it. Do not reallocate '
            . 'on a whim with no evidence behind it; this is the one action in the whole business '
            . 'that moves money between every other function, not just this one\'s own budget. '
            . 'report_technical_limitation routes a genuine capability gap (not a commercial '
            . 'choice) to engineering -- check engineering_tickets.open before repeating a report '
            . 'already on file, and recently_resolved for a capability that may now exist. If '
            . 'nothing here currently needs your attention, record a brief note saying so, rather '
            . 'than reallocating or changing an objective without real cause.';
    }
}
