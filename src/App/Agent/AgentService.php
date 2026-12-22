<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use DomainException;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\OperationalSettings;
use Throwable;

/**
 * The reasoning/execution split: a provider proposes one action for a task; this validates
 * authorization (suspension, the daily AI spending ceiling) and the action's own payload
 * before anything executes. The provider never executes anything itself.
 */
final class AgentService
{
    /** @param array<string, AiProvider> $providers keyed by task_type, with a 'default' fallback */
    public function __construct(
        private readonly array $providers,
        private readonly AgentProposalRepository $proposals,
        private readonly AgentActionExecutor $executor,
        private readonly OperationalSettings $settings,
        private readonly ActivityLog $activity,
    ) {
    }

    /**
     * Proposes and, if authorized, executes one action for a task. Returns the final proposal
     * row. Discretionary by nature: held while the owner has suspended new activity, and
     * refused outright once today's AI spending has reached its ceiling.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function act(string $taskType, string $prompt, array $context): array
    {
        if ($this->settings->isSuspended()) {
            throw new DomainException('The owner has suspended discretionary activity.');
        }
        $dailyBudgetCents = (int) $this->settings->get('ai_daily_budget_cents', '0');
        if ($this->proposals->costTodayCents() >= $dailyBudgetCents) {
            throw new DomainException('Today\'s AI spending ceiling has been reached.');
        }

        $provider = $this->providers[$taskType] ?? $this->providers['default'] ?? null;
        if ($provider === null) {
            throw new DomainException("No AI provider configured for task type: {$taskType}");
        }

        $proposalId = $this->proposals->record($taskType, $context, $provider->name(), '');

        try {
            $proposal = $provider->propose($taskType, $prompt, $context);
        } catch (Throwable $error) {
            $this->proposals->markFailed($proposalId, 'Provider call failed: ' . $error->getMessage());

            throw $error;
        }

        $this->proposals->fillProposal($proposalId, $proposal);

        if (!in_array($proposal['action_type'], AgentActionExecutor::ACTION_TYPES, true)) {
            $this->reject($proposalId, "Unknown action type: {$proposal['action_type']}");

            return (array) $this->proposals->find($proposalId);
        }

        try {
            $this->executor->execute($proposal['action_type'], $proposal['action_payload']);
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
