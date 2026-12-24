<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use LjHoliday\App\Agent\OpportunityRepository;
use LjHoliday\App\Agent\ResearchEvidenceRepository;
use LjHoliday\App\Business\ProductRepository;

/**
 * Market research: real-world demand evidence and the commercial opportunities it supports or
 * refutes -- grounding product_development's own decisions in research_market's actual
 * findings rather than invention, and judging competitors via inspect_website(target:
 * competitor). Never proposes or publishes a product itself; that is product_development's own
 * function, reading this area's approved opportunities as its own input.
 */
final class MarketResearchReasoningHandler extends FunctionalAreaReasoningHandler
{
    public function __construct(
        \LjHoliday\App\Agent\FunctionalAreaRepository $areas,
        \LjHoliday\App\Agent\ObjectiveRepository $objectives,
        \LjHoliday\App\Agent\AgentProposalRepository $proposals,
        \LjHoliday\App\Agent\AgentService $agent,
        \LjHoliday\App\Business\ActivityLog $activity,
        \LjHoliday\App\Agent\AgentReasoningGuard $guard,
        private readonly OpportunityRepository $opportunities,
        private readonly ResearchEvidenceRepository $evidence,
        private readonly ProductRepository $products,
    ) {
        parent::__construct($areas, $objectives, $proposals, $agent, $activity, $guard);
    }

    public function areaKey(): string
    {
        return 'market_research';
    }

    /**
     * Unconditionally true: Issue #81's "autonomous work origination, including research when
     * no opportunities currently exist" -- an empty opportunity pipeline is not this area's
     * own idle state, it is the reason to originate new research. This area's own weight
     * (20%), not an artificially narrow backlog gate, is what paces how often that happens
     * relative to the other four.
     */
    public function hasBacklog(): bool
    {
        return true;
    }

    public function allowedActions(): array
    {
        return ['research_market', 'propose_opportunity', 'evaluate_opportunity', 'inspect_website', 'note'];
    }

    protected function buildContext(array $activeObjectives): array
    {
        return [
            'active_objectives' => $activeObjectives,
            'proposed_opportunities' => array_map(
                static fn (array $o): array => [
                    'id' => (int) $o['id'],
                    'objective_id' => $o['objective_id'] !== null ? (int) $o['objective_id'] : null,
                    'description' => $o['description'],
                    'status' => $o['status'],
                ],
                $this->opportunities->all('proposed'),
            ),
            // Every approved opportunity, whether or not product_development has since created
            // a product for it -- an approved opportunity that already has a product_id is no
            // longer this area's to act on, but it still means this objective already has a
            // candidate in motion, and proposing a second one for the same objective would be a
            // duplicate.
            'approved_opportunities' => array_map(
                static fn (array $o): array => [
                    'id' => (int) $o['id'],
                    'objective_id' => $o['objective_id'] !== null ? (int) $o['objective_id'] : null,
                    'description' => $o['description'],
                    'product_id' => $o['product_id'] !== null ? (int) $o['product_id'] : null,
                ],
                $this->opportunities->all('approved'),
            ),
            'existing_products' => array_map(
                static fn (array $p): array => ['slug' => $p['slug'], 'name' => $p['name'], 'status' => $p['status']],
                $this->products->all(),
            ),
            'recent_research_evidence' => array_map(
                static fn (array $e): array => [
                    'id' => (int) $e['id'],
                    'objective_id' => $e['objective_id'] !== null ? (int) $e['objective_id'] : null,
                    'query' => $e['query'],
                    'title' => $e['title'],
                    'source_url' => $e['source_url'],
                    'snippet' => $e['snippet'],
                    'retrieval_status' => $e['retrieval_status'],
                ],
                $this->evidence->recent(15),
            ),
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
        return 'You are this business\'s market research function, acting independently of '
            . 'customer acquisition, product development, site maintenance and business '
            . 'strategy, which each reason on their own separate schedule. Take the single next '
            . 'bounded action that grounds a commercial decision in real-world evidence: '
            . 'research_market before proposing or evaluating an opportunity whose value depends '
            . 'on real demand; evaluate_opportunity (status approved) requires citing '
            . 'evidence_ids whose research_evidence entries have retrieval_status fetched -- a '
            . 'search result whose own source page was never actually retrieved cannot support '
            . 'that decision. existing_products is here so you never propose an opportunity that '
            . 'duplicates something already built, and an objective that already has a proposed '
            . 'or approved_opportunities entry -- with or without a product_id yet -- already has '
            . 'a candidate in motion; propose a new one for that same objective only once its '
            . 'only prior opportunity was rejected. inspect_website(target: competitor) is for '
            . 'understanding a real competitor, never your own site, which is site_maintenance\'s '
            . 'own function. You never create, price or publish a product yourself -- an '
            . 'approved opportunity with no product_id yet is ready for product_development to '
            . 'act on next, on its own schedule. If recent_proposals shows a rejected or failed '
            . 'attempt, address its specific rejection_reason before repeating a similar action. '
            . 'If nothing here is currently actionable, record a brief note explaining what you '
            . 'are waiting on, rather than inventing busywork.';
    }
}
