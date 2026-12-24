<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use DomainException;
use LjHoliday\App\Agent\AgentProposalRepository;
use LjHoliday\App\Agent\AgentReasoningGuard;
use LjHoliday\App\Agent\AgentService;
use LjHoliday\App\Agent\FunctionalAreaBudget;
use LjHoliday\App\Agent\FunctionalAreaRepository;
use LjHoliday\App\Agent\ModelTier;
use LjHoliday\App\Agent\ObjectiveRepository;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Tasks\TaskHandler;
use LjHoliday\App\Tasks\TaskQueue;
use RuntimeException;
use Throwable;

/**
 * The shared mechanics every one of the five functional-area reasoning handlers uses: its own
 * cooldown, its own share of today's AI budget, its own failure streak with auto-block after
 * repeated failure, and the two global guard conditions (depleted capital, no provider
 * configured), implemented once rather than once per area. A concrete subclass supplies only
 * what is genuinely area-specific: which actions it may choose from, what context it needs,
 * and its own prompt.
 *
 * One call to AgentService::act() per due cycle, not one per active objective: a functional
 * area is a persistent workload belonging to the business as a whole, not a per-objective
 * loop -- an action whose payload needs a specific objective_id (propose_opportunity,
 * create_campaign, ...) already carries that as its own field, chosen by the model from the
 * objectives list this handler's context shows it.
 */
abstract class FunctionalAreaReasoningHandler implements TaskHandler
{
    /** An area is not re-reasoned about more often than this, so a growing objective or action list can't multiply spend per cycle. */
    private const COOLDOWN_MINUTES = 30;

    private const NEXT_RUN_DELAY_SECONDS = 1800;

    /**
     * An area is automatically blocked once its own reasoning attempts have failed this many
     * cycles in a row: handle() stops attempting to reason about it at all once its own
     * consecutive_failure_count reaches this, so the streak freezes here rather than climbing
     * further, and the owner is notified exactly once, at the cycle that crosses it.
     */
    private const MAX_CONSECUTIVE_REASONING_FAILURES = 3;

    public function __construct(
        protected readonly FunctionalAreaRepository $areas,
        protected readonly ObjectiveRepository $objectives,
        protected readonly AgentProposalRepository $proposals,
        protected readonly AgentService $agent,
        protected readonly TaskQueue $queue,
        protected readonly ActivityLog $activity,
        protected readonly FunctionalAreaBudget $budget,
        protected readonly AgentReasoningGuard $guard,
    ) {
    }

    abstract public function areaKey(): string;

    /** @return list<string> */
    abstract public function allowedActions(): array;

    /**
     * @param list<array<string, mixed>> $activeObjectives
     * @return array<string, mixed>
     */
    abstract protected function buildContext(array $activeObjectives): array;

    abstract protected function promptText(): string;

    /**
     * Set by a subclass's buildContext(), when it has one, to a screenshot or other image to
     * attach to this exact cycle's call -- read once by reason() right after buildContext()
     * returns, then reset, so an image is never attached to a later cycle it was not actually
     * fetched for. Only SiteMaintenanceReasoningHandler uses this today (inspect_website's own
     * screenshots); every other area leaves it empty.
     *
     * @var list<string>
     */
    protected array $imagesForNextCall = [];

    /**
     * The exact task id this handler's own most recent handle() call produced for each of the
     * two global guard conditions, or null if that call produced neither -- never inferred from
     * timing or content, so a caller (the admin dashboard, a test) can identify precisely which
     * row its own call created, the same way ActivityLog::record() itself returns one id.
     */
    private ?int $lastCapitalDepletedNotificationTaskId = null;

    private ?int $lastProviderUnavailableNotificationTaskId = null;

    final public function type(): string
    {
        return 'agent.reason.' . $this->areaKey();
    }

    final public function lastCapitalDepletedNotificationTaskId(): ?int
    {
        return $this->lastCapitalDepletedNotificationTaskId;
    }

    final public function lastProviderUnavailableNotificationTaskId(): ?int
    {
        return $this->lastProviderUnavailableNotificationTaskId;
    }

    final public function handle(array $payload): void
    {
        $this->lastCapitalDepletedNotificationTaskId = $this->guard->checkCapitalIndependently();
        $this->lastProviderUnavailableNotificationTaskId = null;

        $area = $this->areas->find($this->areaKey());
        $isBlocked = $area !== null && (int) $area['consecutive_failure_count'] >= self::MAX_CONSECUTIVE_REASONING_FAILURES;
        if ($area !== null && !$isBlocked && $this->isDue($area) && $this->budget->remainingTodayCents($area) > 0) {
            try {
                $proposal = $this->reason();
                $this->guard->clearProviderUnavailableNotice();
                $this->areas->recordReasoningSuccess($this->areaKey());

                // A rejection never throws (AgentService::act() settles it and returns
                // normally), so it is invisible to recordReasoningFailure()'s streak below.
                // Checked here instead, from this area's own real history.
                if ($proposal['status'] === 'rejected') {
                    $this->checkRejectionStreak();
                }
            } catch (DomainException $error) {
                // Suspended, or a budget ceiling reached: nothing else will succeed this cycle
                // either. checkCapitalIndependently() above may already have notified (and set
                // the property) this same cycle; ??= leaves that real id alone rather than
                // overwriting it with this call's own, deduped null.
                if (str_contains($error->getMessage(), 'total authorized operating capital')) {
                    $this->lastCapitalDepletedNotificationTaskId ??= $this->guard->notifyCapitalDepletedOnce();
                }
            } catch (Throwable $error) {
                if ($error instanceof RuntimeException && str_contains($error->getMessage(), 'No reasoning provider is configured')) {
                    $this->lastProviderUnavailableNotificationTaskId = $this->guard->notifyProviderUnavailableOnce();
                } else {
                    $this->activity->record(
                        category: 'agent',
                        summary: "Scheduled reasoning about {$this->areaKey()} failed.",
                        subjectType: 'functional_area',
                        subjectId: $this->areaKey(),
                        level: 'warning',
                        detail: ['error' => $error->getMessage()],
                    );

                    $failureCount = $this->areas->recordReasoningFailure($this->areaKey(), $error->getMessage());
                    if ($failureCount >= self::MAX_CONSECUTIVE_REASONING_FAILURES) {
                        $this->activity->record(
                            category: 'agent',
                            summary: "Functional area {$this->areaKey()} was automatically paused after {$failureCount} consecutive reasoning failures. Last reason: {$error->getMessage()}",
                            subjectType: 'functional_area',
                            subjectId: $this->areaKey(),
                            level: 'error',
                            detail: ['last_failure_reason' => $error->getMessage()],
                            requiresOwnerAttention: true,
                        );
                    }
                }
            } finally {
                $this->areas->markReasonedNow($this->areaKey());
            }
        }

        $this->queue->enqueue($this->type(), [], 'discretionary', gmdate('Y-m-d H:i:s', time() + self::NEXT_RUN_DELAY_SECONDS));
    }

    /**
     * An area whose last MAX_CONSECUTIVE_REASONING_FAILURES (or more) proposals were all
     * rejections of the exact same action_type for the exact same rejection_reason is not
     * learning from the feedback in its own recent-proposals context -- it is proposing the
     * same refused action again unchanged. A rejection never throws, so it never reaches
     * recordReasoningFailure()'s own counter on its own; this is the other trigger that can
     * block the same area, through the one shared column FunctionalAreaRepository::block()
     * writes, so isBlocked in handle() stops reconsidering it exactly the same way either
     * trigger reaches it.
     */
    private function checkRejectionStreak(): void
    {
        $recent = $this->proposals->recentForArea($this->areaKey(), self::MAX_CONSECUTIVE_REASONING_FAILURES);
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

        $blockReason = count($recent) . " consecutive rejections of {$actionType} for the same reason: {$reason}";
        $this->areas->block($this->areaKey(), self::MAX_CONSECUTIVE_REASONING_FAILURES, $blockReason);
        $this->activity->record(
            category: 'agent',
            summary: "Functional area {$this->areaKey()} was automatically paused after {$blockReason}",
            subjectType: 'functional_area',
            subjectId: $this->areaKey(),
            level: 'error',
            detail: ['action_type' => $actionType, 'rejection_reason' => $reason],
            requiresOwnerAttention: true,
        );
    }

    /** @param array<string, mixed> $area */
    private function isDue(array $area): bool
    {
        if ($area['last_reasoned_at'] === null) {
            return true;
        }

        return strtotime((string) $area['last_reasoned_at']) <= time() - self::COOLDOWN_MINUTES * 60;
    }

    /** @return array<string, mixed> the settled proposal */
    private function reason(): array
    {
        $activeObjectives = array_map(
            static fn (array $o): array => [
                'id' => (int) $o['id'],
                'business_id' => (int) $o['business_id'],
                'description' => $o['description'],
                'priority' => (int) $o['priority'],
            ],
            $this->objectives->all('active'),
        );

        $this->imagesForNextCall = [];
        $context = $this->buildContext($activeObjectives);
        $images = $this->imagesForNextCall;
        $this->imagesForNextCall = [];

        return $this->agent->act(
            $this->type(),
            $this->promptText(),
            $context,
            ModelTier::Frontier,
            images: $images,
            functionalArea: $this->areaKey(),
            allowedActions: $this->allowedActions(),
        );
    }
}
