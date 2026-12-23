<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use DomainException;
use LjHoliday\App\Business\AdministrativeExpenseRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;
use Throwable;

/**
 * Public web discovery for opportunity and demand evaluation: runs a real search, retrieves
 * each result's own source page, persists both as attributable evidence, and returns how many
 * were found. The "demand signal" this gives the reasoning step is deliberately only the
 * evidence itself (what was actually found, and how much of it) -- scoring what it means is a
 * business judgment left to the reasoning step, not manufactured here.
 *
 * Independently activated and budgeted, the same discipline AI inference already uses, and for
 * every caller -- the agent's own research_market action and the owner's manual research:run
 * command alike: refused while research_enabled is false, and its configured per-query cost is
 * reserved against both budget ceilings before the search runs, so research spending can never
 * bypass the operating budget regardless of who initiated it.
 */
final class CommercialResearchService
{
    public function __construct(
        private readonly SearchProvider $search,
        private readonly ResearchEvidenceRepository $evidence,
        private readonly PageContentFetcher $pages,
        private readonly AgentProposalRepository $proposals,
        private readonly OperationalSettings $settings,
        private readonly LedgerRepository $ledger,
        private readonly AdministrativeExpenseRepository $administrativeExpenses,
        private readonly float $costCentsPerQuery,
    ) {
    }

    public function providerName(): string
    {
        return $this->search->name();
    }

    /** @throws DomainException if research is not enabled or either budget ceiling would be exceeded */
    public function research(string $query, ?int $objectiveId, int $limit = 5): int
    {
        if (!$this->settings->isResearchEnabled()) {
            throw new DomainException('Commercial research is not enabled (research_enabled is false).');
        }

        $dailyBudgetCents = (float) $this->settings->get('ai_daily_budget_cents', '0');
        $totalCapitalCents = (float) $this->settings->get('total_operating_capital_cents', '0');
        $ledgerExpenseCents = (float) $this->ledger->totalsExcludingSources(['shelfpress', 'provenance_disclosure'])['expense_cents'];
        $taskContext = ['query' => $query, 'objective_id' => $objectiveId];

        $proposalId = $this->proposals->reserve(
            'research_market',
            $taskContext,
            $this->search->name(),
            $this->costCentsPerQuery,
            $dailyBudgetCents,
            $totalCapitalCents,
            $ledgerExpenseCents,
        );

        try {
            $results = $this->search->search($query, $limit);
        } catch (Throwable $error) {
            // Nothing came back from the search provider at all: unlike inference, there is no
            // provider usage record to reconcile against later, so this settles at zero rather
            // than staying reserved.
            $this->proposals->settleFailedCall($proposalId, 0.0);
            $this->proposals->markFailed($proposalId, 'Research call failed: ' . $error->getMessage());

            throw new DomainException('Market research could not be completed: ' . $error->getMessage());
        }

        foreach ($results as $result) {
            $evidenceId = $this->evidence->record(
                $objectiveId,
                $query,
                $this->search->name(),
                $result['url'],
                $result['title'],
                $result['snippet'],
            );

            // Retrieval, not just the search engine's own snippet: what the source page
            // actually said, so a later commercial decision can be evaluated against it.
            $retrieved = $this->pages->fetch($result['url']);
            $this->evidence->recordRetrieval($evidenceId, $retrieved['status'], $retrieved['excerpt']);
        }

        $this->proposals->settle($proposalId, 'research_market', $taskContext, 'Commercial research query.', $this->search->name(), 0, 0, $this->costCentsPerQuery);
        $this->proposals->markExecuted($proposalId);

        return count($results);
    }
}
