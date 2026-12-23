<?php

declare(strict_types=1);

namespace LjHoliday\App\Acquisition;

use DomainException;
use LjHoliday\App\Agent\AgentProposalRepository;
use LjHoliday\App\Business\AdministrativeExpenseRepository;
use LjHoliday\App\Business\DiscoveryRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\SocialAccountRepository;
use Throwable;

/**
 * Continuous social listening: searches every active, search-capable account a business
 * actually has, for a given query, and persists genuinely new results as discoveries.
 * Independently activated (social_listening_enabled) and budgeted exactly like
 * CommercialResearchService -- refused while disabled, and each platform's own configured
 * per-call cost (0 for every platform here except X) reserved against both budget ceilings
 * before it is ever called, for both the agent's own run_social_listening action and any
 * future manual CLI use alike.
 */
final class SocialListeningService
{
    /** @param array<string, float> $costCentsPerCall keyed by platform_key */
    public function __construct(
        private readonly PlatformAdapterRegistry $adapters,
        private readonly SocialAccountRepository $accounts,
        private readonly DiscoveryRepository $discoveries,
        private readonly AgentProposalRepository $proposals,
        private readonly OperationalSettings $settings,
        private readonly LedgerRepository $ledger,
        private readonly AdministrativeExpenseRepository $administrativeExpenses,
        private readonly array $costCentsPerCall,
    ) {
    }

    /** @throws DomainException if listening is not enabled or a budget ceiling would be exceeded for any account actually called @return int total genuinely-new discoveries across every account searched */
    public function listen(int $businessId, ?int $objectiveId, string $query, ?string $onlyPlatformKey = null, int $limitPerAccount = 20): int
    {
        if (!$this->settings->isSocialListeningEnabled()) {
            throw new DomainException('Social listening is not enabled (social_listening_enabled is false).');
        }
        if (trim($query) === '') {
            throw new DomainException('A listening query cannot be empty.');
        }

        $accounts = array_filter(
            $this->accounts->activeForBusiness($businessId),
            static fn (array $account): bool => $onlyPlatformKey === null || $account['platform_key'] === $onlyPlatformKey,
        );

        $newDiscoveries = 0;
        foreach ($accounts as $account) {
            $adapter = $this->adapters->resolve($account['platform_key']);
            if (!in_array(PlatformCapability::SEARCH, $adapter->capabilities(), true)) {
                continue;
            }

            $newDiscoveries += $this->listenOneAccount($businessId, $objectiveId, $query, $account, $adapter, $limitPerAccount);
        }

        return $newDiscoveries;
    }

    private function listenOneAccount(int $businessId, ?int $objectiveId, string $query, array $account, PlatformAdapter $adapter, int $limit): int
    {
        $platformKey = $account['platform_key'];
        $costCents = $this->costCentsPerCall[$platformKey] ?? 0.0;
        $dailyBudgetCents = (float) $this->settings->get('ai_daily_budget_cents', '0');
        $totalCapitalCents = (float) $this->settings->get('total_operating_capital_cents', '0');
        $ledgerExpenseCents = (float) $this->ledger->totalsExcludingSources(['shelfpress', 'provenance_disclosure'])['expense_cents'];
        $taskContext = ['business_id' => $businessId, 'objective_id' => $objectiveId, 'platform_key' => $platformKey, 'query' => $query];

        $proposalId = $this->proposals->reserve(
            'run_social_listening',
            $taskContext,
            $platformKey,
            $costCents,
            $dailyBudgetCents,
            $totalCapitalCents,
            $ledgerExpenseCents,
        );

        try {
            $posts = $adapter->search($account, $query, $limit);
        } catch (Throwable $error) {
            $this->proposals->settleFailedCall($proposalId, 0.0);
            $this->proposals->markFailed($proposalId, "Social listening call to {$platformKey} failed: " . $error->getMessage());

            return 0;
        }

        $newCount = $this->discoveries->recordMany($businessId, $objectiveId, $platformKey, null, $posts);

        $this->proposals->settle($proposalId, 'run_social_listening', $taskContext, 'Social listening search.', $platformKey, 0, 0, $costCents);
        $this->proposals->markExecuted($proposalId);

        return $newCount;
    }
}
