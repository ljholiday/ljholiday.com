<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use DomainException;
use LjHoliday\App\Business\AdministrativeExpenseRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\WebsiteInspectionRepository;
use Throwable;

/**
 * Inspecting a URL -- the agent's own public pages or a competitor's -- via WebsiteInspector.
 * Independently activated and budgeted exactly like CommercialResearchService: refused while
 * research_enabled is false, and its configured per-call cost is reserved against both budget
 * ceilings before it runs, so this can never bypass the operating budget regardless of who
 * initiated it.
 */
final class WebsiteInspectionService
{
    public function __construct(
        private readonly WebsiteInspector $inspector,
        private readonly WebsiteInspectionRepository $inspections,
        private readonly AgentProposalRepository $proposals,
        private readonly OperationalSettings $settings,
        private readonly LedgerRepository $ledger,
        private readonly AdministrativeExpenseRepository $administrativeExpenses,
        private readonly float $costCentsPerInspection,
    ) {
    }

    /** @throws DomainException if research is not enabled or either budget ceiling would be exceeded */
    public function inspect(string $url, string $target, ?int $objectiveId): array
    {
        if (!$this->settings->isResearchEnabled()) {
            throw new DomainException('Website inspection is not enabled (research_enabled is false).');
        }

        $dailyBudgetCents = (float) $this->settings->get('ai_daily_budget_cents', '0');
        $totalCapitalCents = (float) $this->settings->get('total_operating_capital_cents', '0');
        $ledgerExpenseCents = (float) $this->ledger->totalsExcludingSources(['shelfpress', 'provenance_disclosure'])['expense_cents'];
        $administrativeCostCents = $this->administrativeExpenses->totalCents();
        $taskContext = ['url' => $url, 'target' => $target, 'objective_id' => $objectiveId];

        $proposalId = $this->proposals->reserve(
            'inspect_website',
            $taskContext,
            'pagespeed',
            $this->costCentsPerInspection,
            $dailyBudgetCents,
            $totalCapitalCents,
            $ledgerExpenseCents + $administrativeCostCents,
        );

        try {
            $result = $this->inspector->inspect($url);
        } catch (Throwable $error) {
            // Nothing came back at all: unlike inference, there is no provider usage record to
            // reconcile against later, so this settles at zero rather than staying reserved.
            $this->proposals->settleFailedCall($proposalId, 0.0);
            $this->proposals->markFailed($proposalId, 'Website inspection failed: ' . $error->getMessage());

            throw new DomainException('Website inspection could not be completed: ' . $error->getMessage());
        }

        $inspectionId = $this->inspections->record(
            $objectiveId,
            $url,
            $target,
            $result['status'],
            $result['scores'],
            $result['issues'],
            $result['screenshot_data_uri'],
        );

        $this->proposals->settle($proposalId, 'inspect_website', $taskContext, 'Website inspection.', 'pagespeed', 0, 0, $this->costCentsPerInspection);
        $this->proposals->markExecuted($proposalId);

        return ['inspection_id' => $inspectionId, ...$result];
    }
}
