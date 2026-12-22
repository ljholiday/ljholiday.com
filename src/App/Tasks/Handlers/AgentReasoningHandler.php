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
use LjHoliday\App\Agent\ProspectRepository;
use LjHoliday\App\Agent\ResearchEvidenceRepository;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\AdministrativeExpenseRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\ProductRepository;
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
        private readonly ProspectRepository $prospects,
        private readonly ResearchEvidenceRepository $evidence,
        private readonly OperationalSettings $settings,
        private readonly AdministrativeExpenseRepository $administrativeExpenses,
        private readonly ArtifactGeneratorRegistry $artifactGenerators,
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
                $this->reasonAbout($objective);
                // The provider resolved and the call completed: any earlier unavailability
                // notice no longer describes the current state, so a future outage notifies
                // fresh rather than staying permanently suppressed by a one-time flag.
                $this->clearProviderUnavailableNotice();
                $this->objectives->recordReasoningSuccess((int) $objective['id']);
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
            + (float) $this->ledger->totalsExcludingSource('shelfpress')['expense_cents']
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
     * Automatically blocks an objective whose own reasoning attempts have now failed
     * MAX_CONSECUTIVE_REASONING_FAILURES times in a row -- the same 'blocked' status a human or
     * the model's own set_objective action can already set, so `all('active')` simply stops
     * iterating it from the next cycle on: no further spend is reserved or attempted for it
     * until the owner explicitly reactivates it (status back to 'active' via the admin
     * dashboard or agent:objective:set). Every other objective's own due/active state is
     * untouched, and so is every fulfillment task (replying to someone who already reached out,
     * delivering what was already sold) -- this only ever affects discretionary reasoning about
     * this one objective.
     */
    private function blockAfterRepeatedFailures(int $objectiveId, int $failureCount, string $lastReason): void
    {
        $this->objectives->block(
            $objectiveId,
            "Automatically blocked after {$failureCount} consecutive reasoning failures. Last reason: {$lastReason}",
        );
        $taskId = $this->activity->record(
            category: 'agent',
            summary: "Objective #{$objectiveId} was automatically blocked after {$failureCount} consecutive reasoning failures.",
            subjectType: 'objective',
            subjectId: (string) $objectiveId,
            level: 'error',
            detail: ['last_failure_reason' => $lastReason],
            requiresOwnerAttention: true,
        );
        $this->lastObjectiveBlockedNotificationTaskId = $taskId;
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

    /** @param array<string, mixed> $objective */
    private function reasonAbout(array $objective): void
    {
        $objectiveId = (int) $objective['id'];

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
            // decision needs the whole business's state, not a slice of it.
            'products' => array_map(
                static fn (array $p): array => [
                    'slug' => $p['slug'],
                    'status' => $p['status'],
                    'product_type' => $p['product_type'],
                    'amount_cents' => $p['metadata']['amount_cents'] ?? null,
                    'currency' => $p['metadata']['currency'] ?? null,
                    'has_deliverable' => isset($p['metadata']['download_path']),
                    'has_price' => isset($p['metadata']['stripe_price_id']) || $p['product_type'] !== 'digital',
                ],
                $this->products->all(),
            ),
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
            // The acquisition pipeline, by status, so the model can see what is already
            // discovered/qualified/contacted without having to rediscover it.
            'prospects' => [
                'discovered' => count($this->prospects->all('discovered')),
                'qualified' => count($this->prospects->all('qualified')),
                'contacted' => count($this->prospects->all('contacted')),
                'disqualified' => count($this->prospects->all('disqualified')),
            ],
            // Discovered prospects actually awaiting qualification, by id -- a count alone
            // cannot be acted on; qualify_prospect needs to name a real prospect_id, exactly
            // like discover_prospect needs a real research_evidence_id.
            'pending_qualification' => array_map(
                static fn (array $p): array => ['id' => (int) $p['id'], 'email' => $p['email'], 'rationale' => $p['rationale']],
                array_slice($this->prospects->all('discovered'), 0, 5),
            ),
            'recent_proposals' => array_map(
                static fn (array $p): array => [
                    'action_type' => $p['action_type'],
                    'status' => $p['status'],
                    'rationale' => $p['rationale'],
                ],
                $this->proposals->recent(8),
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
                ],
                $this->artifactGenerators->all(),
            ),
        ];

        // The next qualified, never-contacted prospect, if one exists: a deterministic
        // selection made here in code, not left to the model, exactly like 'reply''s
        // conversation_id -- the model may choose the outreach action, but never who it goes
        // to. Present only when one is actually available, so outreach is simply not an
        // authorized option otherwise.
        $nextProspect = $this->prospects->nextQualifiedUncontacted();
        if ($nextProspect !== null) {
            $context['identity'] = 'sales';
            $context['prospect_id'] = (int) $nextProspect['id'];
        }

        $prompt = 'Take the single next bounded action that advances this business objective, '
            . 'using the full context given -- every existing product and its pricing, research '
            . 'already on file, the acquisition pipeline, recent proposals and real financial '
            . 'performance -- to decide for yourself what that action is. Before proposing or '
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
            . 'format_key it actually needs (default markdown.text if the content is simply '
            . 'written prose, not a placeholder); price a draft product once it has a '
            . 'deliverable; publish a priced product only while activation.publication_enabled '
            . 'is true. To acquire a customer, first research_market (only while '
            . 'activation.research_enabled is true) for where real prospects for this product '
            . 'can be found, then discover_prospect naming the opportunity_id it is for and the '
            . 'research_evidence_id establishing why contact is appropriate -- that evidence '
            . 'must already be fetched and its own retrieved content must actually invite '
            . 'contact (something like "contact us" or "looking for"), or discovery is refused '
            . 'regardless of what you write as rationale -- then qualify_prospect; outreach is '
            . 'only ever authorized to the one qualified prospect this context names, if any. '
            . 'Use financial_performance to judge whether anything already published is '
            . 'working, and retire a poorly performing product, adjusting strategy with '
            . 'set_objective. If the objective is finished or cannot proceed, set_objective '
            . 'with status completed or blocked. Otherwise record a note explaining what you '
            . 'are waiting on.';

        $this->agent->act('objective.step', $prompt, $context);
    }
}
