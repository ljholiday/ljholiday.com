<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use LjHoliday\App\Business\OperationalSettings;

/**
 * Each functional area's own share of today's ai_daily_budget_cents -- a soft, additive
 * pre-check a per-area reasoning handler runs before ever calling AgentService::act(), never a
 * replacement for act()'s own two hard ceilings (ai_daily_budget_cents and
 * total_operating_capital_cents), which stay exactly as they are and remain the real backstop
 * regardless of how allocation is sliced.
 */
final class FunctionalAreaBudget
{
    public function __construct(
        private readonly OperationalSettings $settings,
        private readonly AgentProposalRepository $proposals,
    ) {
    }

    /** This area's own allocation_percent of today's total AI budget, minus what it has already spent today -- 0 or negative once exhausted, never negative-as-a-debt carried into tomorrow. */
    public function remainingTodayCents(array $area): float
    {
        $dailyBudgetCents = (float) $this->settings->get('ai_daily_budget_cents', '0');
        $areaShareCents = $dailyBudgetCents * ((float) $area['allocation_percent'] / 100.0);
        $spentTodayCents = $this->proposals->costTodayCentsForArea((string) $area['area_key']);

        return $areaShareCents - $spentTodayCents;
    }
}
