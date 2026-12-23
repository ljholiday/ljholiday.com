<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use DomainException;
use LjHoliday\App\Agent\AgentProposalRepository;
use LjHoliday\App\Agent\AgentService;
use LjHoliday\App\Agent\Artifacts\ArtifactGeneratorRegistry;
use LjHoliday\App\Agent\Artifacts\ArtifactGeneratorSpec;
use LjHoliday\App\Agent\ObjectiveRepository;
use LjHoliday\App\Agent\OpportunityRepository;
use LjHoliday\App\Agent\ResearchEvidenceRepository;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\AdministrativeExpenseRepository;
use LjHoliday\App\Business\BusinessRepository;
use LjHoliday\App\Business\CampaignRepository;
use LjHoliday\App\Business\CommunityRepository;
use LjHoliday\App\Business\DiscoveryRepository;
use LjHoliday\App\Business\EngineeringTicketRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\PageViewRepository;
use LjHoliday\App\Business\ProductPresentationRepository;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\App\Business\ReferralRepository;
use LjHoliday\App\Business\SiteRepository;
use LjHoliday\App\Business\SocialAccountRepository;
use LjHoliday\App\Business\WebsiteInspectionRepository;
use LjHoliday\App\Commerce\OrderRepository;
use LjHoliday\App\Tasks\TaskHandler;
use LjHoliday\App\Tasks\TaskQueue;
use RuntimeException;
use Throwable;

/**
 * The actual autonomy: without this running on a schedule, the agent only ever acts when a
 * human types a CLI command. Each run takes one bounded step on every active objective that is
 * due, through the same AgentService::act() authorization path CLI use goes through -- nothing
 * here bypasses suspension or either budget ceiling. Self-perpetuating, same pattern as
 * orders.reconcile and email.ingest.
 *
 * The context it builds is meant to be sufficient on its own for the model to determine its
 * next action independently: not just this objective's own opportunities, but every existing
 * product and its price, acquisition channels and prospect pipeline, and real financial
 * outcomes -- the whole state of the business, not a hand-picked slice of it.
 */
final class AgentReasoningHandler implements TaskHandler
{
    /** Objectives are not re-reasoned about more often than this, so a growing objective list can't multiply spend per cycle. */
    private const COOLDOWN_MINUTES = 30;

    private const NEXT_RUN_DELAY_SECONDS = 1800;

    /**
     * An objective is automatically blocked once its own reasoning attempts have failed this
     * many cycles in a row -- a global condition (suspension, depleted capital, no provider
     * configured) never counts toward this, since every other objective would hit the exact
     * same wall; only a failure specific to this objective's own call does.
     */
    private const MAX_CONSECUTIVE_REASONING_FAILURES = 3;

    /** Most recent unreviewed inspection screenshots attached to one reasoning call, bounding image-token cost regardless of how many are waiting. */
    private const MAX_IMAGES_PER_CALL = 1;

    /**
     * The id of the owner_notification.immediate task the most recent handle() call actually
     * enqueued for each condition, or null if that call did not enqueue one (nothing due,
     * dedup-suppressed, or the other condition fired instead) -- reset at the start of every
     * call. Read by a caller that needs to identify precisely which task row a given call
     * created, never by when it happened to appear, or by content a genuinely separate real
     * occurrence of the same condition could equally produce, which an id can never collide
     * with. Kept separate per condition rather than one merged list so a caller proving both
     * fire independently in the same cycle can tell them apart without relying on count alone.
     */
    private ?int $lastCapitalDepletedNotificationTaskId = null;

    private ?int $lastProviderUnavailableNotificationTaskId = null;

    /** Same discipline as the two above, for the one objective (at most) a given handle() call auto-blocked. */
    private ?int $lastObjectiveBlockedNotificationTaskId = null;

    public function __construct(
        private readonly ObjectiveRepository $objectives,
        private readonly OpportunityRepository $opportunities,
        private readonly AgentProposalRepository $proposals,
        private readonly AgentService $agent,
        private readonly TaskQueue $queue,
        private readonly ActivityLog $activity,
        private readonly LedgerRepository $ledger,
        private readonly ProductRepository $products,
        private readonly ResearchEvidenceRepository $evidence,
        private readonly OperationalSettings $settings,
        private readonly AdministrativeExpenseRepository $administrativeExpenses,
        private readonly ArtifactGeneratorRegistry $artifactGenerators,
        private readonly SiteRepository $sites,
        private readonly WebsiteInspectionRepository $inspections,
        private readonly ProductPresentationRepository $productPresentations,
        private readonly EngineeringTicketRepository $engineeringTickets,
        private readonly PageViewRepository $pageViews,
        private readonly OrderRepository $orders,
        private readonly BusinessRepository $businesses,
        private readonly SocialAccountRepository $socialAccounts,
        private readonly DiscoveryRepository $discoveries,
        private readonly CampaignRepository $campaigns,
        private readonly CommunityRepository $communities,
        private readonly ReferralRepository $referrals,
    ) {
    }

    public function type(): string
    {
        return 'agent.reason';
    }

    public function lastCapitalDepletedNotificationTaskId(): ?int
    {
        return $this->lastCapitalDepletedNotificationTaskId;
    }

    public function lastProviderUnavailableNotificationTaskId(): ?int
    {
        return $this->lastProviderUnavailableNotificationTaskId;
    }

    public function lastObjectiveBlockedNotificationTaskId(): ?int
    {
        return $this->lastObjectiveBlockedNotificationTaskId;
    }

    public function handle(array $payload): void
    {
        $this->lastCapitalDepletedNotificationTaskId = null;
        $this->lastProviderUnavailableNotificationTaskId = null;
        $this->lastObjectiveBlockedNotificationTaskId = null;

        // Checked once per cycle, independent of whether any objective is even due and
        // independent of whether a provider can be resolved at all: this is the same sum
        // reserve() checks against the total-capital ceiling, but without estimating any call's
        // cost first, so it can detect depletion in exactly the cycle a provider is also
        // unavailable, rather than only when reserve() happens to be reached.
        $this->checkCapitalIndependently();

        foreach ($this->objectives->all('active') as $objective) {
            if (!$this->isDue($objective)) {
                continue;
            }

            try {
                $proposal = $this->reasonAbout($objective);
                // The provider resolved and the call completed: any earlier unavailability
                // notice no longer describes the current state, so a future outage notifies
                // fresh rather than staying permanently suppressed by a one-time flag.
                $this->clearProviderUnavailableNotice();
                $this->objectives->recordReasoningSuccess((int) $objective['id']);

                // A rejection never throws (AgentService::act() settles it and returns
                // normally -- a valid proposal correctly refused is not an infrastructure
                // failure), so it is invisible to recordReasoningFailure()'s streak above.
                // Checked here instead, from this objective's own real history, so repeating
                // the exact same refused action is caught on its own terms.
                if ($proposal['status'] === 'rejected') {
                    $this->checkRejectionStreak((int) $objective['id']);
                }
            } catch (DomainException $error) {
                // Suspended, or a budget ceiling reached: nothing else will succeed this cycle either.
                if (str_contains($error->getMessage(), 'total authorized operating capital')) {
                    $this->notifyCapitalDepletedOnce();
                }

                break;
            } catch (Throwable $error) {
                // UnavailableAiProvider::estimateMaxCostCents() throws this RuntimeException
                // when no provider is configured for the tier -- before AgentService::act()
                // ever reaches reserve()'s budget check. This is a problem at least as serious
                // as depleted capital (the agent cannot act at all, on any objective, until it
                // is fixed), so it is detected and notified in its own right rather than left
                // to the generic branch below. checkCapitalIndependently() above already covers
                // capital depletion regardless of whether the provider resolves, so the two
                // conditions are identified independently even when both are true at once.
                // Deduplicated and breaks for the same reason the capital check does: every
                // other due objective this cycle would hit the exact same wall.
                if ($error instanceof RuntimeException && str_contains($error->getMessage(), 'No reasoning provider is configured')) {
                    $this->notifyProviderUnavailableOnce();

                    break;
                }

                $this->activity->record(
                    category: 'agent',
                    summary: "Scheduled reasoning about objective #{$objective['id']} failed.",
                    subjectType: 'objective',
                    subjectId: (string) $objective['id'],
                    level: 'warning',
                    detail: ['error' => $error->getMessage()],
                );

                $objectiveId = (int) $objective['id'];
                $failureCount = $this->objectives->recordReasoningFailure($objectiveId, $error->getMessage());
                if ($failureCount >= self::MAX_CONSECUTIVE_REASONING_FAILURES) {
                    $this->blockAfterRepeatedFailures($objectiveId, $failureCount, $error->getMessage());
                }
            } finally {
                $this->objectives->markReasonedNow((int) $objective['id']);
            }
        }

        $this->queue->enqueue($this->type(), [], 'discretionary', gmdate('Y-m-d H:i:s', time() + self::NEXT_RUN_DELAY_SECONDS));
    }

    /**
     * Notifies the owner the first time the total operating capital ceiling is found exhausted
     * at its current value, not on every later reasoning cycle that hits the same wall --
     * deduped by remembering which ceiling value was last notified about, which self-resets the
     * moment the owner raises (or lowers) total_operating_capital_cents to anything else, with
     * no separate reset step required anywhere a budget can be changed.
     */
    private function notifyCapitalDepletedOnce(): void
    {
        $currentCeiling = $this->settings->get('total_operating_capital_cents', '0');
        if ($this->settings->get('capital_depleted_notified_for') === $currentCeiling) {
            return;
        }

        $this->settings->set('capital_depleted_notified_for', (string) $currentCeiling);
        $taskId = $this->activity->record(
            category: 'system',
            summary: "Operating capital is depleted at the current ceiling of {$currentCeiling} cents.",
            level: 'error',
            requiresOwnerAttention: true,
        );
        $this->lastCapitalDepletedNotificationTaskId = $taskId;
    }

    /**
     * Whether there is already no headroom at all against the total-capital ceiling, checked
     * directly against the ledger/administrative/proposal totals -- the same sum reserve()
     * compares, but for a hypothetical zero-cost call, so it needs no provider and no cost
     * estimate. This only detects depletion that already exists before any call this cycle; a
     * specific call's own estimated cost tipping the ceiling over is still caught, exactly as
     * before, by reserve() itself via the DomainException branch below.
     */
    private function checkCapitalIndependently(): void
    {
        $totalCapitalCents = (float) $this->settings->get('total_operating_capital_cents', '0');
        $committedTotal = $this->proposals->committedTotalCents()
            + (float) $this->ledger->totalsExcludingSources(['shelfpress', 'provenance_disclosure'])['expense_cents']
            + $this->administrativeExpenses->totalCents();

        if ($committedTotal >= $totalCapitalCents) {
            $this->notifyCapitalDepletedOnce();
        }
    }

    /**
     * Notifies the owner the first time a reasoning cycle finds no AI provider configured for
     * the tier, not on every due objective in that same cycle or every later cycle that finds
     * the same outage -- deduplicated by a plain flag rather than a changing value (there is no
     * configuration value to key on the way the capital ceiling has one), cleared the moment
     * any objective's reasoning actually succeeds again.
     */
    private function notifyProviderUnavailableOnce(): void
    {
        if ($this->settings->get('provider_unavailable_notified', '0') === '1') {
            return;
        }

        $this->settings->set('provider_unavailable_notified', '1');
        $taskId = $this->activity->record(
            category: 'system',
            summary: 'No AI reasoning provider is configured for the frontier tier; scheduled reasoning cannot proceed.',
            level: 'error',
            requiresOwnerAttention: true,
        );
        $this->lastProviderUnavailableNotificationTaskId = $taskId;
    }

    /**
     * Automatically blocks an objective -- the same 'blocked' status a human or the model's own
     * set_objective action can already set, so `all('active')` simply stops iterating it from
     * the next cycle on: no further spend is reserved or attempted for it until the owner
     * explicitly reactivates it (status back to 'active' via the admin dashboard or
     * agent:objective:set). Every other objective's own due/active state is untouched, and so
     * is every fulfillment task (replying to someone who already reached out, delivering what
     * was already sold) -- this only ever affects discretionary reasoning about this one
     * objective. Shared by both triggers that can reach this state -- repeated infrastructure
     * failure and repeated equivalent rejection -- so there is exactly one block-and-notify path.
     *
     * @param array<string, mixed> $detail
     */
    private function autoBlockObjective(int $objectiveId, string $reason, array $detail): void
    {
        $this->objectives->block($objectiveId, $reason);
        $taskId = $this->activity->record(
            category: 'agent',
            summary: "Objective #{$objectiveId} was automatically blocked: {$reason}",
            subjectType: 'objective',
            subjectId: (string) $objectiveId,
            level: 'error',
            detail: $detail,
            requiresOwnerAttention: true,
        );
        $this->lastObjectiveBlockedNotificationTaskId = $taskId;
    }

    private function blockAfterRepeatedFailures(int $objectiveId, int $failureCount, string $lastReason): void
    {
        $this->autoBlockObjective(
            $objectiveId,
            "Automatically blocked after {$failureCount} consecutive reasoning failures. Last reason: {$lastReason}",
            ['last_failure_reason' => $lastReason],
        );
    }

    /**
     * An objective whose last MAX_CONSECUTIVE_REASONING_FAILURES (or more) proposals were all
     * rejections of the exact same action_type for the exact same rejection_reason is not
     * learning from the feedback in its own recent_proposals -- it is proposing the same
     * refused action again unchanged. Detected by walking this objective's own real history
     * from most recent, never a separately maintained counter: a derived value can never desync
     * from what agent_proposals actually recorded. Independent of, and never touching,
     * recordReasoningFailure()'s own consecutive_failure_count -- a rejection never throws, so
     * it never reaches that mechanism, and a thrown failure never reaches this one.
     */
    private function checkRejectionStreak(int $objectiveId): void
    {
        $recent = $this->proposals->recentForObjective($objectiveId, self::MAX_CONSECUTIVE_REASONING_FAILURES);
        if (count($recent) < self::MAX_CONSECUTIVE_REASONING_FAILURES) {
            return;
        }

        $actionType = $recent[0]['action_type'];
        $reason = $recent[0]['rejection_reason'];

        foreach ($recent as $proposal) {
            if ($proposal['status'] !== 'rejected' || $proposal['action_type'] !== $actionType || $proposal['rejection_reason'] !== $reason) {
                return;
            }
        }

        $this->autoBlockObjective(
            $objectiveId,
            'Automatically blocked after ' . count($recent) . " consecutive rejections of "
                . "{$actionType} for the same reason: {$reason}",
            ['action_type' => $actionType, 'rejection_reason' => $reason],
        );
    }

    private function clearProviderUnavailableNotice(): void
    {
        if ($this->settings->get('provider_unavailable_notified', '0') !== '0') {
            $this->settings->set('provider_unavailable_notified', '0');
        }
    }

    /** @param array<string, mixed> $objective */
    private function isDue(array $objective): bool
    {
        if ($objective['last_reasoned_at'] === null) {
            return true;
        }

        return strtotime((string) $objective['last_reasoned_at']) <= time() - self::COOLDOWN_MINUTES * 60;
    }

    /**
     * @param array<string, mixed> $objective
     * @return array<string, mixed> the settled proposal, so handle() can check whether a valid
     *     proposal was cleanly rejected (never thrown) and act on its own rejection streak
     */
    private function reasonAbout(array $objective): array
    {
        $objectiveId = (int) $objective['id'];
        $unreviewedInspections = $this->inspections->recentUnreviewed(self::MAX_IMAGES_PER_CALL);

        $context = [
            'objective' => [
                'id' => $objectiveId,
                'description' => $objective['description'],
                'status' => $objective['status'],
                'priority' => (int) $objective['priority'],
            ],
            'open_opportunities' => array_map(
                static fn (array $o): array => [
                    'id' => (int) $o['id'],
                    'description' => $o['description'],
                    'status' => $o['status'],
                    'evaluation_score' => $o['evaluation_score'] !== null ? (int) $o['evaluation_score'] : null,
                    'product_id' => $o['product_id'] !== null ? (int) $o['product_id'] : null,
                ],
                $this->opportunities->allForObjective($objectiveId),
            ),
            // Every existing product, not only ones created under this objective: a strategy
            // decision needs the whole business's state, not a slice of it. Includes the
            // product's own name and, when one has ever been written, its current commercial
            // presentation -- what a real visitor actually reads -- so a reasoning cycle that
            // never itself created this product can still fully evaluate and revise what it
            // says, rather than knowing only a slug and a price.
            'products' => (function () {
                $paidCounts = $this->orders->paidCountsByProduct();
                $viewTotals = $this->pageViews->totalsForAllSlugs('product');

                return array_map(
                    function (array $p) use ($paidCounts, $viewTotals): array {
                        $presentation = $this->productPresentations->currentVersion((int) $p['id']);
                        $views = $viewTotals[$p['slug']] ?? ['last_7_days' => 0, 'all_time' => 0];
                        $paid = $paidCounts[$p['slug']] ?? 0;

                        return [
                            'slug' => $p['slug'],
                            'name' => $p['name'],
                            'status' => $p['status'],
                            'product_type' => $p['product_type'],
                            'amount_cents' => $p['metadata']['amount_cents'] ?? null,
                            'currency' => $p['metadata']['currency'] ?? null,
                            'has_deliverable' => isset($p['metadata']['download_path']),
                            'has_price' => isset($p['metadata']['stripe_price_id']) || $p['product_type'] !== 'digital',
                            // A published product with no presentation set yet shows only its
                            // name, price and a buy button on its real public page -- never, by
                            // itself, an adequate commercial presentation.
                            'presentation' => $presentation !== null ? [
                                'version' => (int) $presentation['version_number'],
                                'headline' => $presentation['spec']['headline'],
                                'description' => $presentation['spec']['description'],
                                'highlights' => $presentation['spec']['highlights'],
                            ] : null,
                            // The real acquisition signal (Section 13): views with zero paid
                            // orders is a distribution or presentation problem; zero views at
                            // all is a distribution problem specifically, before presentation
                            // can even matter. Conversion is null, not 0, when there is no
                            // traffic to divide by -- a missing rate is not the same as a
                            // measured zero.
                            'acquisition' => [
                                'views_last_7_days' => $views['last_7_days'],
                                'views_all_time' => $views['all_time'],
                                'paid_orders_all_time' => $paid,
                                'conversion_rate' => $views['all_time'] > 0 ? round($paid / $views['all_time'], 4) : null,
                            ],
                        ];
                    },
                    $this->products->all(),
                );
            })(),
            // Research already on file for this objective: what has actually been found
            // about real demand, not what the model might otherwise invent.
            'research_evidence' => array_map(
                static fn (array $e): array => [
                    'id' => (int) $e['id'],
                    'query' => $e['query'],
                    'title' => $e['title'],
                    'source_url' => $e['source_url'],
                    'snippet' => $e['snippet'],
                    // Whether the source page itself was actually retrieved, not just the
                    // search engine's own claim about it -- only 'fetched' evidence can be
                    // cited to approve an opportunity or authorize discovering a prospect.
                    'retrieval_status' => $e['retrieval_status'],
                ],
                $this->evidence->recentForObjective($objectiveId, 10),
            ),
            // This objective's own recent proposal history, not the business's global one: a
            // rejection or failure's real reason and the exact payload that drew it, so the
            // model can see precisely what it must address rather than repeat -- the only
            // source the auto-block-after-three-equivalent-rejections check below also reads.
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
                $this->proposals->recentForObjective($objectiveId, 10),
            ),
            // Financial performance evaluation: real revenue/expense, overall and per product,
            // so the model can judge whether an already-published product is working and
            // whether this objective's strategy needs to change.
            'financial_performance' => [
                'overall' => $this->ledger->totals(),
                'by_product' => $this->ledger->totalsByProduct(),
            ],
            // Independent activation controls, separate from each other and from suspension:
            // research_market and publish_product are refused even while this objective's
            // reasoning otherwise runs, until the owner separately enables each one.
            'activation' => [
                'research_enabled' => $this->settings->isResearchEnabled(),
                'publication_enabled' => $this->settings->isPublicationEnabled(),
            ],
            // What this business can actually manufacture, read before any opportunity
            // decision below -- a format not listed here has no real generator behind it at
            // all, regardless of what create_product's own payload might claim.
            'manufacturing_capabilities' => array_map(
                static fn (ArtifactGeneratorSpec $g): array => [
                    'format_key' => $g->key,
                    'description' => $g->description,
                    'limitations' => $g->limitations,
                    // The exact same instructions ProposalContract::systemPrompt() itself was
                    // built from -- how to actually construct a valid spec for this format, not
                    // just that it exists -- so this and the reasoning contract can never
                    // disagree about what a valid spec looks like.
                    'spec_instructions' => $g->generator->promptInstructions(),
                ],
                $this->artifactGenerators->all(),
            ),
            // Every site the agent has itself created or is managing, including the permanent
            // storefront -- what public presence already exists, before proposing another one.
            'published_sites' => (function () {
                $viewTotals = $this->pageViews->totalsForAllSlugs('site');

                return array_map(
                    static fn (array $s): array => [
                        'slug' => $s['slug'],
                        'name' => $s['name'],
                        'status' => $s['status'],
                        'theme_key' => $s['theme_key'],
                        'is_permanent' => (bool) $s['is_permanent'],
                        'acquisition' => $viewTotals[$s['slug']] ?? ['last_7_days' => 0, 'all_time' => 0],
                    ],
                    $this->sites->all(),
                );
            })(),
            // Structured findings (scores, specific issues) from the agent's own inspect_website
            // calls not yet shown to a reasoning cycle -- a screenshot, when one of these has
            // one, is attached as an actual image below, not just described in text.
            'recent_inspections' => array_map(
                static fn (array $i): array => [
                    'url' => $i['url'],
                    'target' => $i['target'],
                    'scores' => $i['scores'],
                    'issues' => $i['issues'],
                    'has_screenshot' => $i['screenshot_data_uri'] !== null,
                ],
                $unreviewedInspections,
            ),
            // The engineering side of report_technical_limitation's channel: what is still
            // unresolved (do not keep reporting the same thing; it is already on file), and
            // what was recently fixed (a capability may now exist that did not before), so the
            // owner is never the one relaying either direction between agents.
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
            // Organic customer acquisition (Phase 12): read into the same single reasoning
            // cycle, never a second, parallel loop. Connected-account health, open discoveries
            // still awaiting a decision, and active campaigns with their latest evaluation are
            // this objective's own business's state -- an acquisition action proposed here is
            // authorized and budget-checked through exactly the same AgentService::act() call
            // as every other action type, nothing here grants it a separate path.
            'acquisition' => (function () use ($objective): array {
                $businessId = (int) $objective['business_id'];
                $business = $this->businesses->findById($businessId);

                return [
                    'business' => $business !== null ? [
                        'slug' => $business['slug'],
                        'name' => $business['name'],
                        'value_proposition' => $business['value_proposition'],
                    ] : null,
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
                    // post content, the evidence evaluate_discovery must act on.
                    'open_discoveries' => array_map(
                        static fn (array $d): array => [
                            'id' => (int) $d['id'],
                            'platform_key' => $d['platform_key'],
                            'external_url' => $d['external_url'],
                            'author_handle' => $d['author_handle'],
                            'expressed_problem' => $d['expressed_problem'],
                        ],
                        $this->discoveries->forBusiness($businessId, 'new'),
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
                    // Generated by an earlier create_referral_link action, not this one -- the
                    // exact URL (with its own attribution token already embedded) to use when
                    // drafting a future publish_social_content/respond_to_discovery body that
                    // links to this business's own site.
                    'referral_links' => array_map(
                        static fn (array $r): array => ['id' => (int) $r['id'], 'url' => $r['url'], 'target_path' => $r['target_path']],
                        $this->referrals->recentForBusiness($businessId, 10),
                    ),
                ];
            })(),
        ];

        // Marked reviewed now, at the point its content actually enters a reasoning call's
        // context -- never shown a second time, so the same screenshot's image-token cost is
        // never paid twice regardless of how this call's own outcome settles.
        $images = [];
        foreach ($unreviewedInspections as $inspection) {
            $this->inspections->markReviewed((int) $inspection['id']);
            if ($inspection['screenshot_data_uri'] !== null) {
                $images[] = $inspection['screenshot_data_uri'];
            }
        }

        $prompt = 'Take the single next bounded action that advances this business objective, '
            . 'using the full context given -- every existing product and its pricing, research '
            . 'already on file, recent proposals and real financial performance -- to decide for '
            . 'yourself what that action is. Before proposing or '
            . 'approving an opportunity whose value depends on a specific deliverable format '
            . '(a spreadsheet, a particular file type), confirm that format_key actually appears '
            . 'in manufacturing_capabilities and that the opportunity fits within its '
            . 'limitations -- do not propose, approve or describe selling something this '
            . 'business cannot actually produce; a format not listed there has no real generator '
            . 'behind it, regardless of what create_product itself might otherwise accept. As a '
            . 'guide: an opportunity should be grounded in research_market before you propose or '
            . 'evaluate it if real-world demand actually matters to the decision, and approving '
            . 'one (evaluate_opportunity with status approved) requires citing evidence_ids whose '
            . 'research_evidence entries have retrieval_status fetched -- a search result whose '
            . 'own source page was never actually retrieved cannot support that decision. Once '
            . 'an opportunity is approved, create a product naming the manufacturing_capabilities '
            . 'format_key its deliverable actually needs (default markdown.text for simple '
            . 'written prose, not a placeholder) as "format", and a "spec" built exactly to that '
            . "format's own spec_instructions -- every registered format's spec_instructions "
            . 'describes its required shape, real constraints and a worked example; a format not '
            . 'listed in manufacturing_capabilities cannot be used regardless of what the '
            . 'opportunity itself describes. If recent_proposals shows a rejected or failed '
            . 'attempt for this same objective, address its specific rejection_reason before '
            . 'retrying the same or a similar action -- do not repeat an action_payload that was '
            . 'already refused for a reason you have not corrected. Price a draft product once it has a '
            . 'deliverable; publish a priced product only while activation.publication_enabled '
            . 'is true. There is no agent-initiated outreach of any kind -- once published, a '
            . 'product is discoverable and purchasable directly through the public site; '
            . 'research_market is for understanding real demand, never for identifying people or '
            . 'businesses to contact. Take full responsibility for the quality and commercial '
            . 'effectiveness of everything you publish. Inspect your public-facing work as a '
            . 'prospective customer would, using inspect_website on your own pages (recent '
            . 'inspection scores and issues are in recent_inspections; when one has a '
            . 'screenshot it is attached to this very call as an actual image -- look at it, not '
            . 'just the scores) and on real competitors; never assume that successful execution '
            . 'constitutes a satisfactory result. A product whose own presentation in products '
            . 'is null, or whose headline/description/highlights are generic rather than specific '
            . 'to what that product actually is and who it actually serves, is not finished work '
            . 'regardless of whether it technically functions -- a real page showing only a name, '
            . 'a price and a buy button is never, by itself, an adequate commercial presentation '
            . 'for any product. Use update_product_presentation to write or revise that specific '
            . 'product\'s own headline, description and highlights (revert_product_presentation to '
            . 'restore an earlier version); this is distinct from update_product_price, which '
            . 'only sets what a customer pays, never what they are told. Correct a deficiency you '
            . 'can actually fix: update_site_page changes a page\'s theme, copy or sections '
            . '(including the permanent storefront\'s own pages -- "index", "calculator", '
            . '"product", "buy", "order" -- as a presentation skin over their existing, working '
            . 'logic); create_site starts a genuinely new public presence under its own directory '
            . 'when one is warranted, with published_sites showing what already exists. When '
            . 'something you need to fix this is a technical limitation rather than a commercial '
            . 'choice -- a missing field, action or capability, not a decision only you can make '
            . '-- report it via report_technical_limitation instead of note, so an engineering '
            . 'process can act on it without the owner relaying it by hand; check '
            . 'engineering_tickets.open before repeating a report already on file, and '
            . 'engineering_tickets.recently_resolved for a capability that may now exist. Use note '
            . 'only for ordinary commentary, never for a capability gap. Continuously evaluate your business against '
            . 'real competitors and customer expectations, using research_market and '
            . 'inspect_website for this when real-world comparison actually matters to the '
            . 'judgment. Exercise independent judgment; your responsibility extends through the '
            . 'actual customer experience and resulting financial performance, not merely to '
            . 'having taken an action. Use financial_performance to judge whether anything already '
            . 'published is working. Customer acquisition is a permanent responsibility, not a '
            . 'one-time step: each product\'s acquisition.views_last_7_days, views_all_time, '
            . 'paid_orders_all_time and conversion_rate (null, not zero, when there have been no '
            . 'views at all) tell you which real condition you actually face. Zero views on a '
            . 'published product is a distribution and discoverability problem -- investigate '
            . 'via create_site/update_site_page (a genuine public presence, useful content, '
            . 'discoverability) and research_market (where the people who need this actually '
            . 'are), not via presentation changes a page nobody reaches cannot fix. Views with a '
            . 'conversion_rate of zero or near it is a presentation, positioning, credibility or '
            . 'pricing problem -- investigate via update_product_presentation, inspect_website, '
            . 'and update_product_price, in that order of what you have actual evidence points '
            . 'to. Do not create another product as a substitute for solving an existing one\'s '
            . 'acquisition problem; retire a poorly performing product only once you have '
            . 'actually investigated why it underperformed and recorded what you learned, '
            . 'adjusting strategy with set_objective. If the objective is finished or cannot '
            . 'proceed, set_objective with status completed or blocked. Otherwise record a note '
            . 'explaining what you are waiting on.';

        return $this->agent->act('objective.step', $prompt, $context, objectiveId: $objectiveId, images: $images);
    }
}
