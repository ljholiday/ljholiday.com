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
use LjHoliday\App\Business\BusinessRepository;
use LjHoliday\App\Business\CampaignRepository;
use LjHoliday\App\Business\CommunityRepository;
use LjHoliday\App\Business\DiscoveryRepository;
use LjHoliday\App\Business\EngineeringTicketRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\PageViewRepository;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\App\Business\ReferralRepository;
use LjHoliday\App\Business\SocialAccountRepository;
use LjHoliday\App\Business\SocialConversationRepository;
use LjHoliday\App\Business\SocialPublicationRepository;
use LjHoliday\App\Commerce\OrderRepository;
use LjHoliday\App\Commerce\StripeGateway;
use LjHoliday\App\Communications\MessageRepository;
use LjHoliday\App\Tasks\TaskQueue;
use LjHoliday\Framework\Application;
use LjHoliday\Framework\Http\Request;
use LjHoliday\Framework\Http\Response;
use LjHoliday\Framework\View\View;
use Throwable;

final class AdminDashboardController
{
    public function __construct(
        private readonly AdminSession $session,
        private readonly View $view,
        private readonly Application $app,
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
        private readonly TaskQueue $tasks,
        private readonly EngineeringTicketRepository $engineeringTickets,
        private readonly PageViewRepository $pageViews,
        private readonly BusinessRepository $businesses,
        private readonly SocialAccountRepository $socialAccounts,
        private readonly CampaignRepository $campaigns,
        private readonly DiscoveryRepository $discoveries,
        private readonly SocialConversationRepository $conversations,
        private readonly SocialPublicationRepository $publications,
        private readonly CommunityRepository $communities,
        private readonly ReferralRepository $referrals,
        private readonly \LjHoliday\App\Agent\FunctionalAreaRepository $functionalAreas,
        private readonly \LjHoliday\App\Agent\FunctionalAreaMetricsService $functionalAreaMetrics,
    ) {
    }

    /** @return list<string> */
    private function functionalAreaTaskTypes(): array
    {
        return array_map(
            static fn (string $areaKey): string => 'agent.reason.' . $areaKey,
            \LjHoliday\App\Agent\FunctionalAreaRepository::AREA_KEYS,
        );
    }

    public function financials(Request $request): Response
    {
        $stripeBalance = $this->stripeBalance();

        return $this->renderPage('financials', 'Financials', [
            'financials' => $this->financialsData($stripeBalance),
            'attention' => $this->attention(),
        ]);
    }

    public function activity(Request $request): Response
    {
        return $this->renderPage('activity', 'Activity', [
            'activity' => $this->activityData(),
        ]);
    }

    public function commerce(Request $request): Response
    {
        return $this->renderPage('commerce', 'Commerce', [
            'commerce' => $this->commerceData(),
        ]);
    }

    public function infrastructure(Request $request): Response
    {
        $stripeBalance = $this->stripeBalance();

        return $this->renderPage('infrastructure', 'Infrastructure', [
            'infrastructure' => $this->infrastructureData($stripeBalance),
        ]);
    }

    public function controls(Request $request): Response
    {
        return $this->renderPage('controls', 'Controls', [
            'controls' => $this->controlsData(),
        ]);
    }

    public function acquisition(Request $request): Response
    {
        return $this->renderPage('acquisition', 'Acquisition', [
            'acquisition' => $this->acquisitionData(),
        ]);
    }

    /**
     * Every page shares the same header (operating status, last/next reasoning cycle,
     * suspend/resume) and tab navigation -- built once here rather than by each action, so they
     * can never drift out of step with each other across pages.
     *
     * @param array<string, mixed> $data
     */
    private function renderPage(string $page, string $title, array $data): Response
    {
        return Response::html($this->view->render('admin.' . $page, array_merge([
            'title' => "Admin \u{2014} {$title}",
            'csrfToken' => $this->session->csrfToken(),
            'active' => $page,
            'operating' => !$this->settings->isSuspended(),
            'lastReasonedAt' => $this->functionalAreas->lastReasonedAt(),
            'nextReasonedAt' => $this->tasks->nextRunAtForTypes($this->functionalAreaTaskTypes()),
            'ownerTimezone' => $this->settings->ownerTimezone(),
        ], $data)));
    }

    /**
     * Whether the first screen's third question -- does anything require my attention -- has a
     * real yes, from current state only (a blocked objective, a proposal still awaiting
     * reconciliation, a recently failed task), never from the unbounded, never-cleared
     * requires_owner_attention log, which would just as readily flag something already resolved
     * long ago.
     */
    private function attention(): array
    {
        return [
            'blocked_objectives' => count($this->objectives->all('blocked')),
            'uncertain_proposals' => count($this->proposals->uncertain()),
            'failed_tasks' => count($this->tasks->recentFailed(10)),
            'open_engineering_tickets' => count($this->engineeringTickets->open()),
        ];
    }

    private function controlsData(): array
    {
        return [
            'ai_daily_budget_cents' => $this->settings->get('ai_daily_budget_cents', '0'),
            'total_operating_capital_cents' => $this->settings->get('total_operating_capital_cents', '0'),
            'objectives' => $this->objectives->all(),
            'availableTimezones' => \DateTimeZone::listIdentifiers(),
        ];
    }

    /**
     * System load, memory, disk, queue health and provider reachability -- the last of these
     * reported from configuration presence and the most recent real activity already on file,
     * never from a fresh live call made just to render this page (the one exception, the Stripe
     * balance, is already made once for Financials and its result reused here, not repeated).
     */
    private function infrastructureData(?array $stripeBalance): array
    {
        $memory = $this->systemMemory();
        $disk = ['free_bytes' => disk_free_space(BASE_PATH), 'total_bytes' => disk_total_space(BASE_PATH)];

        return [
            'load' => sys_getloadavg(),
            'memory' => $memory,
            'disk' => $disk,
            'queue' => [
                'counts' => $this->tasks->countsByStatus(),
                'recent_failed' => $this->tasks->recentFailed(10),
            ],
            'providers' => [
                'frontier_ai' => (string) $this->app->config('model.tiers.frontier.provider') !== '',
                'search' => (string) $this->app->config('research.search_api_key') !== '',
                'outbound_mail' => (bool) $this->app->config('communications.outbound_enabled'),
                'stripe' => $this->stripe->checkoutEnabled(),
                'stripe_reachable' => $stripeBalance !== null && !$stripeBalance['error'],
            ],
            // Section 8 of the owner's mandate: the business agent's own report_technical_limitation
            // channel, read here instead of the owner relaying diagnostic text between agents.
            'engineering_tickets' => [
                'open' => $this->engineeringTickets->open(),
                'recently_resolved' => $this->engineeringTickets->recentlyResolved(),
            ],
        ];
    }

    /** @return array{total_bytes: int, available_bytes: int}|null Linux-only (/proc/meminfo); null elsewhere rather than a guess. */
    private function systemMemory(): ?array
    {
        if (!is_readable('/proc/meminfo')) {
            return null;
        }

        $lines = file('/proc/meminfo', FILE_IGNORE_NEW_LINES);
        $values = [];
        foreach ($lines as $line) {
            if (preg_match('/^(MemTotal|MemAvailable):\s+(\d+)\s+kB$/', $line, $match)) {
                $values[$match[1]] = (int) $match[2] * 1024;
            }
        }

        return isset($values['MemTotal'], $values['MemAvailable'])
            ? ['total_bytes' => $values['MemTotal'], 'available_bytes' => $values['MemAvailable']]
            : null;
    }

    private function commerceData(): array
    {
        $viewTotals = $this->pageViews->totalsForAllSlugs('product');
        $paidCounts = $this->orders->paidCountsByProduct();

        return [
            'products' => $this->products->all(),
            // Section 13 of the owner's mandate: real acquisition signal per product, not just
            // revenue -- views with no sales is a different condition from no views at all.
            'acquisition_by_product' => array_map(
                static fn (array $p): array => [
                    'slug' => $p['slug'],
                    'views_last_7_days' => $viewTotals[$p['slug']]['last_7_days'] ?? 0,
                    'views_all_time' => $viewTotals[$p['slug']]['all_time'] ?? 0,
                    'paid_orders_all_time' => $paidCounts[$p['slug']] ?? 0,
                ],
                $this->products->all(),
            ),
            'prospects' => $this->prospects->all(),
            'messages' => $this->messages->recent(15),
            'orders' => $this->orders->recentPaid(15),
            'reversals' => $this->orders->recentReversals(15),
        ];
    }

    /**
     * One row per business, each carrying its own connected accounts, open discoveries, open
     * conversations and campaigns (with CAC/revenue attribution from ReferralRepository) --
     * aggregated here from each repository's own forBusiness() method, the same way
     * commerceData() aggregates per-product figures, rather than adding a new cross-business
     * query to every repository just for this one page.
     */
    private function acquisitionData(): array
    {
        $accountsByBusiness = [];
        foreach ($this->socialAccounts->all() as $account) {
            $accountsByBusiness[(int) $account['business_id']][] = $account;
        }

        $businesses = array_map(function (array $business) use ($accountsByBusiness): array {
            $businessId = (int) $business['id'];
            $campaigns = array_map(function (array $campaign) {
                $attribution = $this->referrals->attributionForCampaign((int) $campaign['id']);
                $allocationCents = (int) $campaign['resource_allocation_cents'];
                $campaign['attribution'] = $attribution;
                $campaign['cac_cents'] = $attribution['conversions'] > 0
                    ? (int) round($allocationCents / $attribution['conversions'])
                    : null;

                return $campaign;
            }, $this->campaigns->forBusiness($businessId));

            return [
                'business' => $business,
                'accounts' => $accountsByBusiness[$businessId] ?? [],
                'discoveries_new' => $this->discoveries->forBusiness($businessId, 'new'),
                'conversations_open' => array_merge(
                    $this->conversations->forBusiness($businessId, 'open'),
                    $this->conversations->forBusiness($businessId, 'awaiting_reply'),
                ),
                'campaigns' => $campaigns,
                'communities' => $this->communities->forBusiness($businessId),
                'referrals' => $this->referrals->recentForBusiness($businessId, 10),
            ];
        }, $this->businesses->all());

        return [
            'social_listening_enabled' => $this->settings->isSocialListeningEnabled(),
            'social_publication_enabled' => $this->settings->isSocialPublicationEnabled(),
            'publications_queued' => $this->publications->queued(20),
            'businesses' => $businesses,
            'functions' => $this->functionsData(),
            'model_tiers' => $this->modelTiersData(),
            'commercial_funnel' => $this->functionalAreaMetrics->commercialFunnel(),
        ];
    }

    /**
     * Each functional area's own scheduling weight (Issue #81: a share of
     * FunctionalAreaScheduler's workload-driven turns, not a daily dollar sub-budget) against
     * its own real spend, token and duration history -- duration and tokens are measured
     * effort, independent of expenditure, so an area whose calls settle near $0 (the in_house
     * tier) still shows real, non-zero work here.
     */
    private function functionsData(): array
    {
        $areaBreakdown = $this->proposals->areaBreakdown();
        $empty = ['today_cost_cents' => 0.0, 'all_time_cost_cents' => 0.0, 'today_calls' => 0, 'all_time_calls' => 0, 'today_tokens' => 0, 'all_time_tokens' => 0, 'today_duration_ms' => 0, 'all_time_duration_ms' => 0];

        return array_map(
            static function (array $area) use ($areaBreakdown, $empty): array {
                $breakdown = $areaBreakdown[$area['area_key']] ?? $empty;

                return [
                    'area_key' => $area['area_key'],
                    'label' => $area['label'],
                    'weight_percent' => (float) $area['weight_percent'],
                    'today_cost_cents' => $breakdown['today_cost_cents'],
                    'all_time_cost_cents' => $breakdown['all_time_cost_cents'],
                    'today_calls' => $breakdown['today_calls'],
                    'all_time_calls' => $breakdown['all_time_calls'],
                    'today_tokens' => $breakdown['today_tokens'],
                    'all_time_tokens' => $breakdown['all_time_tokens'],
                    'today_duration_ms' => $breakdown['today_duration_ms'],
                    'all_time_duration_ms' => $breakdown['all_time_duration_ms'],
                    'consecutive_failure_count' => (int) $area['consecutive_failure_count'],
                    'last_failure_reason' => $area['last_failure_reason'],
                ];
            },
            $this->functionalAreas->all(),
        );
    }

    /** Resource use by model tier, independent of which function spent it -- plus the cheap tier's own triage escalation rate. */
    private function modelTiersData(): array
    {
        $tierBreakdown = $this->proposals->tierBreakdown();
        $triageStats = $this->discoveries->triageStats();

        $tiers = array_map(
            static function (\LjHoliday\App\Agent\ModelTier $tier) use ($tierBreakdown): array {
                $breakdown = $tierBreakdown[$tier->key()] ?? [
                    'today_cost_cents' => 0.0, 'all_time_cost_cents' => 0.0, 'today_calls' => 0, 'all_time_calls' => 0, 'all_time_failed_calls' => 0,
                    'today_tokens' => 0, 'all_time_tokens' => 0, 'today_duration_ms' => 0, 'all_time_duration_ms' => 0,
                ];

                return [
                    'tier' => $tier->key(),
                    'today_cost_cents' => $breakdown['today_cost_cents'],
                    'all_time_cost_cents' => $breakdown['all_time_cost_cents'],
                    'today_calls' => $breakdown['today_calls'],
                    'all_time_calls' => $breakdown['all_time_calls'],
                    'all_time_failed_calls' => $breakdown['all_time_failed_calls'],
                    // Issue #81: real effort, independent of expenditure -- the in_house tier
                    // settles at $0 but still does real, measurable work here.
                    'today_tokens' => $breakdown['today_tokens'],
                    'all_time_tokens' => $breakdown['all_time_tokens'],
                    'today_duration_ms' => $breakdown['today_duration_ms'],
                    'all_time_duration_ms' => $breakdown['all_time_duration_ms'],
                ];
            },
            \LjHoliday\App\Agent\ModelTier::cases(),
        );

        return [
            'tiers' => $tiers,
            'discovery_triage' => [
                'pending' => $triageStats['pending'],
                'promising' => $triageStats['promising'],
                'discarded' => $triageStats['discarded'],
                'promising_escalated_to_frontier' => $triageStats['promising_and_evaluated'],
                'escalation_rate' => $triageStats['promising'] > 0
                    ? $triageStats['promising_and_evaluated'] / $triageStats['promising']
                    : null,
            ],
        ];
    }

    private function activityData(): array
    {
        return [
            'objectives' => $this->objectives->all(),
            'opportunities' => $this->opportunities->all(),
            'proposals' => $this->proposals->recent(15),
            'research_evidence' => $this->researchEvidence->recent(15),
            'events' => $this->activityLog->recent(20),
        ];
    }

    /**
     * Mirrors `bin/console agent:report`'s own operating-capital formula -- the single source
     * of truth for what the agent has actually spent, duplicated here rather than abstracted,
     * consistent with how that formula already appears three times in the codebase.
     *
     * revenue_cents/expense_cents/net_cents are LJHoliday's own business result, not a raw
     * ledger_entries total: Shelfpress is a separate, independently-run business reconciled
     * into the same shared Stripe account purely for fee bookkeeping (source='shelfpress'), so
     * its revenue and expense are excluded here exactly as they already are from the operating
     * capital ceiling, never folded into LJHoliday's own numbers. And a real expense that never
     * reaches ledger_entries at all -- AI inference cost (agent_proposals) and administrative/
     * diagnostic provider spend (administrative_expenses) -- is a real cash outflow the business
     * actually incurred, so it is counted here too, exactly once each, the same three terms
     * $spentTotalCents already sums for the capital ceiling. Left as floats throughout (never
     * cast to int) so a fractional cent from either of those two categories is never rounded
     * away before it reaches the template.
     */
    private function financialsData(?array $stripeBalance): array
    {
        $dailyBudgetCents = (float) $this->settings->get('ai_daily_budget_cents', '0');
        $totalCapitalCents = (float) $this->settings->get('total_operating_capital_cents', '0');
        $spentTodayCents = $this->proposals->costTodayCents();
        $administrativeSummary = $this->administrativeExpenses->summary();
        $ledgerTotals = $this->ledger->totalsExcludingSources(['shelfpress', 'provenance_disclosure']);
        $spentTotalCents = $this->proposals->costAllTimeCents()
            + (float) $ledgerTotals['expense_cents']
            + $administrativeSummary['total_cents'];

        $revenueCents = (float) $ledgerTotals['revenue_cents'];

        return [
            'daily_budget_cents' => $dailyBudgetCents,
            'spent_today_cents' => $spentTodayCents,
            'total_capital_cents' => $totalCapitalCents,
            'spent_total_cents' => $spentTotalCents,
            'remaining_capital_cents' => $totalCapitalCents - $spentTotalCents,
            'administrative_summary' => $administrativeSummary,
            'revenue_cents' => $revenueCents,
            'expense_cents' => $spentTotalCents,
            'net_cents' => $revenueCents - $spentTotalCents,
            'by_product' => $this->ledger->totalsByProduct(),
            'recent_entries' => $this->ledger->recent(15),
            'stripe_balance' => $stripeBalance,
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
