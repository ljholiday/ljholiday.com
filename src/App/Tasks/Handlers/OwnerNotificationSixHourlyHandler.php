<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use LjHoliday\App\Agent\AgentProposalRepository;
use LjHoliday\App\Agent\ObjectiveRepository;
use LjHoliday\App\Agent\OpportunityRepository;
use LjHoliday\App\Business\AdministrativeExpenseRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\OwnerNotificationService;
use LjHoliday\App\Tasks\TaskHandler;
use LjHoliday\App\Tasks\TaskQueue;

/**
 * "Commercial progress and expenditure", every six hours. Mirrors bin/console agent:report's
 * own operating-capital formula -- the single source of truth for what the agent has actually
 * spent, duplicated here rather than abstracted, consistent with how that formula already
 * appears elsewhere in the codebase. Self-perpetuating, same pattern as agent.reason.
 */
final class OwnerNotificationSixHourlyHandler implements TaskHandler
{
    private const NEXT_RUN_DELAY_SECONDS = 6 * 3600;

    /** The id of the next-run task the most recent handle() call enqueued, for a caller that needs to identify it precisely rather than by when it appeared. */
    private ?int $lastEnqueuedTaskId = null;

    public function __construct(
        private readonly OwnerNotificationService $notifications,
        private readonly TaskQueue $queue,
        private readonly OperationalSettings $settings,
        private readonly AgentProposalRepository $proposals,
        private readonly LedgerRepository $ledger,
        private readonly AdministrativeExpenseRepository $administrativeExpenses,
        private readonly ObjectiveRepository $objectives,
        private readonly OpportunityRepository $opportunities,
    ) {
    }

    public function type(): string
    {
        return 'owner_notification.six_hourly';
    }

    public function lastEnqueuedTaskId(): ?int
    {
        return $this->lastEnqueuedTaskId;
    }

    /** @param array<string, mixed> $payload */
    public function handle(array $payload): void
    {
        $dailyBudgetCents = (float) $this->settings->get('ai_daily_budget_cents', '0');
        $totalCapitalCents = (float) $this->settings->get('total_operating_capital_cents', '0');
        $spentTodayCents = $this->proposals->costTodayCents();
        $administrativeSummary = $this->administrativeExpenses->summary();
        $spentTotalCents = $this->proposals->costAllTimeCents()
            + (float) $this->ledger->totalsExcludingSources(['shelfpress', 'provenance_disclosure'])['expense_cents']
            + $administrativeSummary['total_cents'];

        $lines = [
            'Commercial progress and expenditure, as of ' . gmdate('Y-m-d H:i:s') . ' UTC.',
            '',
            sprintf('Suspended: %s', $this->settings->isSuspended() ? 'yes' : 'no'),
            sprintf('AI budget today: %.4f / %.4f cents', $spentTodayCents, $dailyBudgetCents),
            sprintf('Total operating capital used: %.4f / %.4f cents', $spentTotalCents, $totalCapitalCents),
            '',
            'Objectives:',
        ];
        foreach ($this->objectives->all('active') as $objective) {
            $lines[] = sprintf('  #%d priority=%d %s', $objective['id'], $objective['priority'], $objective['description']);
        }

        $lines[] = '';
        $lines[] = 'Opportunities:';
        foreach ($this->opportunities->all() as $opportunity) {
            $lines[] = sprintf('  #%d %s score=%s %s', $opportunity['id'], $opportunity['status'], $opportunity['evaluation_score'] ?? '-', $opportunity['description']);
        }

        $lines[] = '';
        $lines[] = 'Recent decisions:';
        foreach ($this->proposals->recent(10) as $proposal) {
            $lines[] = sprintf('  #%d %s %s %s', $proposal['id'], $proposal['status'], $proposal['task_type'], $proposal['action_type'] ?? '-');
        }

        $this->notifications->send('Commercial progress and expenditure', implode("\n", $lines));

        $this->lastEnqueuedTaskId = $this->queue->enqueue($this->type(), [], 'fulfillment', gmdate('Y-m-d H:i:s', time() + self::NEXT_RUN_DELAY_SECONDS));
    }
}
