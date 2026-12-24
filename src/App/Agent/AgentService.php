<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use DomainException;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\AdministrativeExpenseRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;
use Throwable;

/**
 * The reasoning/execution split: a provider proposes one action for a task; this validates
 * authorization (suspension, both budget ceilings) and the action's own payload before
 * anything executes. The provider never executes anything itself, and never chooses who an
 * action's output is sent to -- $context is supplied by the calling code, not the model, and
 * is what the executor trusts for any recipient-identifying field.
 *
 * The provider itself is resolved per call from ModelRouter, by tier (frontier by default) --
 * business logic here never references a provider or model name directly. A tier that falls
 * back to another (or to UnavailableAiProvider) only changes which AiProvider instance is
 * used; the estimate-then-reserve-then-call sequence below runs identically either way, so
 * fallback can never bypass either budget ceiling.
 */
final class AgentService
{
    public function __construct(
        private readonly ModelRouter $router,
        private readonly AgentProposalRepository $proposals,
        private readonly AgentActionExecutor $executor,
        private readonly OperationalSettings $settings,
        private readonly ActivityLog $activity,
        private readonly LedgerRepository $ledger,
        private readonly AdministrativeExpenseRepository $administrativeExpenses,
    ) {
    }

    /**
     * Proposes and, if authorized, executes one action for a task. Returns the final proposal
     * row. Discretionary by nature: held while the owner has suspended new activity, and
     * refused outright once either budget ceiling would be exceeded -- checked and reserved
     * atomically, before the provider is ever called.
     *
     * @param array<string, mixed> $context caller-supplied and trusted; shown to the model for
     *     reference, but also the sole source the executor uses for any recipient field
     * @param ?int $objectiveId the objective this call is reasoning about, if any -- recorded
     *     on the proposal so a later cycle can see and detect repetition in this objective's
     *     own history specifically, never another's; null for an ad-hoc call with no objective
     * @param list<string> $images data: URIs (e.g. a website screenshot) attached for a
     *     provider/model that accepts image input; their cost is reserved and settled through
     *     this exact same ai_daily_budget_cents/total_operating_capital_cents reservation as
     *     everything else -- there is no separate budget pool for visual reasoning
     * @param ?string $functionalArea which business function this call belongs to (Phase 13),
     *     recorded on the proposal for its own spend-share accounting; null for a call made
     *     outside that accounting (e.g. the CLI or a test), never guessed from $taskType
     * @param array<int, string>|null $allowedActions restricts the action catalog the model is
     *     shown to this subset (a functional-area handler's own allowed actions); null shows
     *     every action_type, the historical, unrestricted default
     */
    public function act(
        string $taskType,
        string $prompt,
        array $context,
        ModelTier $tier = ModelTier::Frontier,
        ?int $objectiveId = null,
        array $images = [],
        ?string $functionalArea = null,
        ?array $allowedActions = null,
    ): array {
        if ($this->settings->isSuspended()) {
            throw new DomainException('The owner has suspended discretionary activity.');
        }

        $provider = $this->router->clientFor($tier);

        $estimatedMaxCostCents = $provider->estimateMaxCostCents($prompt, $context, $images, $allowedActions);

        $dailyBudgetCents = (float) $this->settings->get('ai_daily_budget_cents', '0');
        $totalCapitalCents = (float) $this->settings->get('total_operating_capital_cents', '0');
        $ledgerExpenseCents = (float) $this->ledger->totalsExcludingSources(['shelfpress', 'provenance_disclosure'])['expense_cents'];
        // Administrative/diagnostic provider calls (bin/console model:diagnostic,
        // administrative:record) are real spend against this same ceiling, even though they
        // never create an agent_proposals row of their own.
        $administrativeCostCents = $this->administrativeExpenses->totalCents();

        $proposalId = $this->proposals->reserve(
            $taskType,
            $context,
            $provider->name(),
            $estimatedMaxCostCents,
            $dailyBudgetCents,
            $totalCapitalCents,
            $ledgerExpenseCents + $administrativeCostCents,
            $objectiveId,
            $functionalArea,
            $tier->key(),
        );

        try {
            $proposal = $provider->propose($taskType, $prompt, $context, $images, $allowedActions);
        } catch (AiProviderUncertainException $error) {
            // No response reached us at all: billing is genuinely unknown, not zero. Leave
            // cost_cents exactly as reserve() set it (the worst-case estimate) rather than
            // settling to any guessed value; it stays reserved until the owner reconciles it.
            $this->proposals->markUncertain($proposalId, 'Provider call was uncertain: ' . $error->getMessage());
            $this->activity->record(
                category: 'agent',
                summary: "Proposal #{$proposalId} needs reconciliation: its provider call produced no response.",
                subjectType: 'agent_proposal',
                subjectId: (string) $proposalId,
                level: 'warning',
                detail: ['error' => $error->getMessage()],
                requiresOwnerAttention: true,
            );

            throw $error;
        } catch (AiProviderException $error) {
            $this->proposals->settleFailedCall(
                $proposalId,
                $error->incurredCostCents,
                $error->model,
                $error->promptTokens,
                $error->completionTokens,
                $error->cachedTokens,
            );
            $this->proposals->markFailed($proposalId, 'Provider call failed: ' . $error->getMessage());

            throw $error;
        } catch (Throwable $error) {
            $this->proposals->settleFailedCall($proposalId, 0.0);
            $this->proposals->markFailed($proposalId, 'Provider call failed: ' . $error->getMessage());

            throw $error;
        }

        $this->proposals->settle(
            $proposalId,
            $proposal['action_type'],
            $proposal['action_payload'],
            $proposal['rationale'],
            $proposal['model'],
            $proposal['prompt_tokens'],
            $proposal['completion_tokens'],
            $proposal['cost_cents'],
            $proposal['cached_tokens'],
            $proposal['duration_ms'] ?? 0,
        );

        if (!in_array($proposal['action_type'], AgentActionExecutor::ACTION_TYPES, true)) {
            $this->reject($proposalId, "Unknown action type: {$proposal['action_type']}");

            return (array) $this->proposals->find($proposalId);
        }

        try {
            $this->executor->execute($proposal['action_type'], $proposal['action_payload'], $context);
        } catch (DomainException $error) {
            $this->reject($proposalId, $error->getMessage());

            return (array) $this->proposals->find($proposalId);
        } catch (Throwable $error) {
            $this->proposals->markFailed($proposalId, 'Execution failed: ' . $error->getMessage());
            $this->activity->record(
                category: 'agent',
                summary: "Proposal #{$proposalId} failed to execute.",
                subjectType: 'agent_proposal',
                subjectId: (string) $proposalId,
                level: 'error',
                detail: ['error' => $error->getMessage()],
                requiresOwnerAttention: true,
            );

            return (array) $this->proposals->find($proposalId);
        }

        $this->proposals->markExecuted($proposalId);

        return (array) $this->proposals->find($proposalId);
    }

    /**
     * Tries each tier in $tierChain in order, moving to the next only when that tier is not
     * directly configured (ModelRouter::isDirectlyConfigured() === false -- skipped before
     * ever reserving budget for it) or the call throws InferenceWorkerUnavailableException
     * (the in-house tier's own "no worker available right now" signal). Any other exception
     * propagates immediately rather than silently trying a different tier -- a genuine parse
     * failure or truncated response must never be downgraded into "try something cheaper."
     * Issue #81's task-suitability routing: a caller passes a chain with no Frontier arm at
     * all (e.g. DiscoveryTriageHandler: [InHouse, Cheap]) to guarantee a bulk workload can
     * never ride this fallback up to frontier rates.
     *
     * @param array<string, mixed> $context
     * @param list<ModelTier> $tierChain tried in order; must not be empty
     * @param list<string> $images
     * @param array<int, string>|null $allowedActions
     */
    public function actWithFallback(
        string $taskType,
        string $prompt,
        array $context,
        array $tierChain,
        ?int $objectiveId = null,
        array $images = [],
        ?string $functionalArea = null,
        ?array $allowedActions = null,
    ): array {
        $lastError = null;
        foreach ($tierChain as $tier) {
            if (!$this->router->isDirectlyConfigured($tier)) {
                continue;
            }

            try {
                return $this->act($taskType, $prompt, $context, $tier, $objectiveId, $images, $functionalArea, $allowedActions);
            } catch (InferenceWorkerUnavailableException $error) {
                $lastError = $error;
            }
        }

        throw $lastError ?? new DomainException("No tier in the chain for {$taskType} is directly configured.");
    }

    private function reject(int $proposalId, string $reason): void
    {
        $this->proposals->markRejected($proposalId, $reason);
        $this->activity->record(
            category: 'agent',
            summary: "Proposal #{$proposalId} was rejected: {$reason}",
            subjectType: 'agent_proposal',
            subjectId: (string) $proposalId,
            level: 'warning',
        );
    }
}
