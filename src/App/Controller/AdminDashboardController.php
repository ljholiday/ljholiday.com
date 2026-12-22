<?php

declare(strict_types=1);

namespace LjHoliday\App\Controller;

use LjHoliday\App\Admin\AdminSession;
use LjHoliday\App\Agent\AgentProposalRepository;
use LjHoliday\App\Agent\ObjectiveRepository;
use LjHoliday\App\Agent\OpportunityRepository;
use LjHoliday\App\Agent\ResearchEvidenceRepository;
use LjHoliday\App\Agent\ProspectRepository;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\AdministrativeExpenseRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\App\Commerce\OrderRepository;
use LjHoliday\App\Commerce\StripeGateway;
use LjHoliday\App\Communications\MessageRepository;
use LjHoliday\Framework\Http\Request;
use LjHoliday\Framework\Http\Response;
use LjHoliday\Framework\View\View;
use Throwable;

final class AdminDashboardController
{
    public function __construct(
        private readonly AdminSession $session,
        private readonly View $view,
        private readonly OperationalSettings $settings,
        private readonly AgentProposalRepository $proposals,
        private readonly LedgerRepository $ledger,
        private readonly AdministrativeExpenseRepository $administrativeExpenses,
        private readonly StripeGateway $stripe,
        private readonly ObjectiveRepository $objectives,
        private readonly OpportunityRepository $opportunities,
        private readonly ResearchEvidenceRepository $researchEvidence,
        private readonly ActivityLog $activityLog,
        private readonly ProductRepository $products,
        private readonly ProspectRepository $prospects,
        private readonly MessageRepository $messages,
        private readonly OrderRepository $orders,
    ) {
    }

    public function index(Request $request): Response
    {
        return Response::html($this->view->render('admin.dashboard', [
            'title' => 'Admin',
            'csrfToken' => $this->session->csrfToken(),
            'financials' => $this->financials(),
            'activity' => $this->activity(),
            'commerce' => $this->commerce(),
        ]));
    }

    private function commerce(): array
    {
        return [
            'products' => $this->products->all(),
            'prospects' => $this->prospects->all(),
            'messages' => $this->messages->recent(15),
            'orders' => $this->orders->recentPaid(15),
            'reversals' => $this->orders->recentReversals(15),
        ];
    }

    private function activity(): array
    {
        return [
            'objectives' => $this->objectives->all(),
            'opportunities' => $this->opportunities->all(),
            'proposals' => $this->proposals->recent(15),
            'research_evidence' => $this->researchEvidence->recent(15),
            'events' => $this->activityLog->recent(20),
        ];
    }

    /** Mirrors `bin/console agent:report`'s own operating-capital formula -- the single source of truth for what the agent has actually spent, duplicated here rather than abstracted, consistent with how that formula already appears three times in the codebase. */
    private function financials(): array
    {
        $dailyBudgetCents = (float) $this->settings->get('ai_daily_budget_cents', '0');
        $totalCapitalCents = (float) $this->settings->get('total_operating_capital_cents', '0');
        $spentTodayCents = $this->proposals->costTodayCents();
        $administrativeSummary = $this->administrativeExpenses->summary();
        $ledgerTotals = $this->ledger->totalsExcludingSource('shelfpress');
        $spentTotalCents = $this->proposals->costAllTimeCents()
            + (float) $ledgerTotals['expense_cents']
            + $administrativeSummary['total_cents'];

        $allLedgerTotals = $this->ledger->totals();

        return [
            'daily_budget_cents' => $dailyBudgetCents,
            'spent_today_cents' => $spentTodayCents,
            'total_capital_cents' => $totalCapitalCents,
            'spent_total_cents' => $spentTotalCents,
            'remaining_capital_cents' => $totalCapitalCents - $spentTotalCents,
            'administrative_summary' => $administrativeSummary,
            'revenue_cents' => $allLedgerTotals['revenue_cents'],
            'expense_cents' => $allLedgerTotals['expense_cents'],
            'net_cents' => $allLedgerTotals['net_cents'],
            'by_product' => $this->ledger->totalsByProduct(),
            'recent_entries' => $this->ledger->recent(15),
            'stripe_balance' => $this->stripeBalance(),
        ];
    }

    /** Best-effort, read-only: a dashboard page load must never fail or block on a live external call. */
    private function stripeBalance(): ?array
    {
        if (!$this->stripe->checkoutEnabled()) {
            return null;
        }

        try {
            $balance = $this->stripe->client()->balance->retrieve();
        } catch (Throwable) {
            return ['error' => true];
        }

        $available = array_map(
            static fn (object $entry): array => ['amount_cents' => $entry->amount, 'currency' => $entry->currency],
            $balance->available,
        );
        $pending = array_map(
            static fn (object $entry): array => ['amount_cents' => $entry->amount, 'currency' => $entry->currency],
            $balance->pending,
        );

        return ['error' => false, 'available' => $available, 'pending' => $pending];
    }
}
