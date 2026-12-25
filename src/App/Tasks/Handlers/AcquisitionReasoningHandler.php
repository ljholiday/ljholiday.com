<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use LjHoliday\App\Business\BusinessRepository;
use LjHoliday\App\Business\CampaignRepository;
use LjHoliday\App\Business\CommunityRepository;
use LjHoliday\App\Business\DiscoveryRepository;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\App\Business\ReferralRepository;
use LjHoliday\App\Business\SocialAccountRepository;
use LjHoliday\App\Business\SocialConversationRepository;

/**
 * Customer acquisition: the business's largest functional allocation, judging connected-account
 * health, promising discoveries, campaigns and the content that actually reaches a prospect.
 * run_social_listening is still here for a deliberate, specific search; the routine baseline
 * sweep runs for free on its own schedule (SocialListeningSweepHandler), never through this
 * paid call.
 */
final class AcquisitionReasoningHandler extends FunctionalAreaReasoningHandler
{
    public function __construct(
        \LjHoliday\App\Agent\FunctionalAreaRepository $areas,
        \LjHoliday\App\Agent\ObjectiveRepository $objectives,
        \LjHoliday\App\Agent\AgentProposalRepository $proposals,
        \LjHoliday\App\Agent\AgentService $agent,
        \LjHoliday\App\Business\ActivityLog $activity,
        \LjHoliday\App\Agent\AgentReasoningGuard $guard,
        private readonly BusinessRepository $businesses,
        private readonly SocialAccountRepository $socialAccounts,
        private readonly DiscoveryRepository $discoveries,
        private readonly CampaignRepository $campaigns,
        private readonly CommunityRepository $communities,
        private readonly ReferralRepository $referrals,
        private readonly SocialConversationRepository $conversations,
        private readonly ProductRepository $products,
    ) {
        parent::__construct($areas, $objectives, $proposals, $agent, $activity, $guard);
    }

    public function areaKey(): string
    {
        return 'acquisition';
    }

    public function hasBacklog(): bool
    {
        return $this->discoveries->existsPromisingUntouched()
            || $this->conversations->existsAwaitingReply()
            || $this->campaigns->existsActive()
            || $this->existsColdObjectiveNeedingAttention();
    }

    /**
     * Issue #85 corrective action (#86): the three reactive signals above all require some
     * activity to already exist somewhere in the whole portfolio before this area ever gets a
     * turn -- a business with a published product and an active objective, but genuinely zero
     * discoveries, campaigns, conversations or connected social accounts of its own, could
     * otherwise never surface here, for as long as that state held, regardless of every other
     * business's own activity. This is the proactive counterpart: true the moment any active
     * objective's own business has nothing of its own to react to yet, so acquisition still
     * gets a turn and can judge, from the full businesses context buildContext() already
     * assembles for every active objective's business, whether run_social_listening or a fresh
     * create_campaign is the right first move.
     */
    private function existsColdObjectiveNeedingAttention(): bool
    {
        foreach ($this->objectives->all('active') as $objective) {
            $businessId = (int) $objective['business_id'];

            if ($this->discoveries->existsForBusiness($businessId)
                || $this->campaigns->existsForBusiness($businessId)
                || $this->conversations->existsForBusiness($businessId)
                || $this->socialAccounts->activeForBusiness($businessId) !== []
            ) {
                continue;
            }

            if ($this->products->existsPublishedForBusiness($businessId)) {
                return true;
            }
        }

        return false;
    }

    public function allowedActions(): array
    {
        return [
            'evaluate_discovery', 'record_community_intelligence', 'create_referral_link',
            'create_campaign', 'update_campaign_strategy', 'activate_campaign', 'pause_campaign',
            'terminate_campaign', 'evaluate_campaign', 'publish_social_content',
            'respond_to_discovery', 'run_social_listening', 'reply', 'note',
        ];
    }

    protected function buildContext(array $activeObjectives): array
    {
        $businessIds = array_unique(array_column($activeObjectives, 'business_id'));

        return [
            'active_objectives' => $activeObjectives,
            'businesses' => array_map(
                function (int $businessId): array {
                    $business = $this->businesses->findById($businessId);

                    return [
                        'id' => $businessId,
                        'slug' => $business['slug'] ?? null,
                        'name' => $business['name'] ?? null,
                        'value_proposition' => $business['value_proposition'] ?? null,
                        // Issue #85 corrective action (#86): true the moment this business has a
                        // published product and no discovery, campaign, conversation or active
                        // social account of its own -- the exact condition
                        // existsColdObjectiveNeedingAttention() checks across the whole
                        // portfolio to decide whether this area gets a turn at all, surfaced
                        // here per business so the model can tell which of several active
                        // objectives' businesses is the one that actually woke it up.
                        'no_acquisition_activity_of_its_own' => !$this->discoveries->existsForBusiness($businessId)
                            && !$this->campaigns->existsForBusiness($businessId)
                            && !$this->conversations->existsForBusiness($businessId)
                            && $this->socialAccounts->activeForBusiness($businessId) === [],
                        'connected_accounts' => array_map(
                            static fn (array $a): array => [
                                'id' => (int) $a['id'],
                                'platform_key' => $a['platform_key'],
                                'display_handle' => $a['display_handle'],
                                'status' => $a['status'],
                            ],
                            array_filter($this->socialAccounts->all(), static fn (array $a): bool => (int) $a['business_id'] === $businessId),
                        ),
                        // Not yet evaluated -- expressed_problem is the discovery's own captured
                        // post content, the evidence evaluate_discovery must act on. Already
                        // pre-qualified for promise once discovery triage (Phase 13e) runs.
                        'open_discoveries' => array_map(
                            static fn (array $d): array => [
                                'id' => (int) $d['id'],
                                'platform_key' => $d['platform_key'],
                                'external_url' => $d['external_url'],
                                'author_handle' => $d['author_handle'],
                                'expressed_problem' => $d['expressed_problem'],
                                'triage_status' => $d['triage_status'],
                            ],
                            array_values(array_filter(
                                $this->discoveries->forBusiness($businessId, 'new'),
                                static fn (array $d): bool => $d['triage_status'] !== 'discarded',
                            )),
                        ),
                        'active_campaigns' => array_map(
                            function (array $c): array {
                                $evaluations = $this->campaigns->evaluationsFor((int) $c['id']);

                                return [
                                    'id' => (int) $c['id'],
                                    'name' => $c['name'],
                                    'channels' => $c['channels'],
                                    'content_strategy' => $c['content_strategy'],
                                    'latest_evaluation' => $evaluations[0] ?? null,
                                    // Issue #85 corrective action (#88): how many consecutive
                                    // 'adjust' evaluations in a row showed no improvement in
                                    // primary_metric_value -- evaluate_campaign is refused once
                                    // this reaches 3 and the next decision is still 'adjust'
                                    // with no improvement, so this is visible before that
                                    // happens, not only discovered through a rejection.
                                    'consecutive_no_improvement_evaluations' => (int) $c['consecutive_no_improvement_evaluations'],
                                ];
                            },
                            $this->campaigns->forBusiness($businessId, 'active'),
                        ),
                        'community_intelligence' => array_map(
                            static fn (array $c): array => [
                                'platform_key' => $c['platform_key'],
                                'community_key' => $c['community_key'],
                                'status' => $c['status'],
                                'rules' => $c['rules'],
                                'commercial_participation_restrictions' => $c['commercial_participation_restrictions'],
                            ],
                            $this->communities->forBusiness($businessId),
                        ),
                        'referral_links' => array_map(
                            static fn (array $r): array => ['id' => (int) $r['id'], 'url' => $r['url'], 'target_path' => $r['target_path']],
                            $this->referrals->recentForBusiness($businessId, 10),
                        ),
                    ];
                },
                array_values($businessIds),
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
        return 'You are this business\'s customer acquisition function, acting independently of '
            . 'market research, product development, site maintenance and business strategy, '
            . 'which each reason on their own separate schedule. Take the single next bounded '
            . 'action that actually moves a real prospect toward becoming a customer, using the '
            . 'businesses context -- connected accounts, open discoveries, active campaigns and '
            . 'their latest evaluation, community rules, and referral links already generated. '
            . 'An open discovery with triage_status "promising" is worth your attention first; '
            . 'one still "pending" has not yet been triaged by the cheap classification pass and '
            . 'may not be worth evaluating yet. evaluate_discovery judges a discovery\'s own '
            . 'captured content; respond_to_discovery is the only way this engine may address '
            . 'someone who has not already reached out, and only to an already-evaluated '
            . 'discovery whose community is not marked avoid. A campaign needs an '
            . 'acquisition_hypothesis grounded in where real prospects actually are, not a guess; '
            . 'evaluate_campaign with a real decision (continue/adjust/expand/terminate) and a '
            . 'primary_metric_value -- the one number success_criteria is actually judged '
            . 'against -- once a campaign has run long enough to show something; a campaign '
            . 'whose consecutive_no_improvement_evaluations is already 3 will have a further '
            . 'identical \'adjust\' refused, so pick expand, terminate, or a materially '
            . 'different change instead. publish_social_content and respond_to_discovery are '
            . 'refused unless publication is separately enabled, exactly like every other '
            . 'publish action in this business. A business whose no_acquisition_activity_of_its_own '
            . 'is true has a published product and an active objective naming it, but nothing '
            . 'of its own yet -- that is exactly why you were given a turn; run_social_listening '
            . 'or a first create_campaign grounded in its own value_proposition is the right '
            . 'move, not waiting for a signal from an unrelated business. If recent_proposals '
            . 'shows a rejected or failed attempt, address its specific rejection_reason before '
            . 'repeating a similar action. If nothing here is currently actionable, record a '
            . 'brief note explaining what you are waiting on, rather than inventing busywork.';
    }
}
