<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use LjHoliday\App\Business\AdministrativeExpenseRepository;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;

/**
 * The two global conditions no functional area's own reasoning can do anything about --
 * depleted total operating capital, and no AI provider configured for the frontier tier --
 * shared by every one of the five independent per-area handlers through exactly one
 * implementation and exactly one owner-notification dedup state, so the same real condition is
 * never notified about separately by each area that happens to hit it.
 */
final class AgentReasoningGuard
{
    public function __construct(
        private readonly ActivityLog $activity,
        private readonly LedgerRepository $ledger,
        private readonly OperationalSettings $settings,
        private readonly AgentProposalRepository $proposals,
        private readonly AdministrativeExpenseRepository $administrativeExpenses,
    ) {
    }

    /**
     * Whether there is already no headroom at all against the total-capital ceiling, checked
     * directly against the ledger/administrative/proposal totals -- the same sum
     * AgentProposalRepository::reserve() compares, but for a hypothetical zero-cost call, so it
     * needs no provider and no cost estimate. Call once per cycle, independent of whether any
     * area is even due and independent of whether a provider can be resolved at all.
     *
     * @return ?int the task id of a newly enqueued notification, or null when capital is not
     *     depleted, or it is but this exact ceiling value was already notified about
     */
    public function checkCapitalIndependently(): ?int
    {
        $totalCapitalCents = (float) $this->settings->get('total_operating_capital_cents', '0');
        $committedTotal = $this->proposals->committedTotalCents()
            + (float) $this->ledger->totalsExcludingSources(['shelfpress', 'provenance_disclosure'])['expense_cents']
            + $this->administrativeExpenses->totalCents();

        if ($committedTotal >= $totalCapitalCents) {
            return $this->notifyCapitalDepletedOnce();
        }

        return null;
    }

    /**
     * Notifies the owner the first time the total operating capital ceiling is found exhausted
     * at its current value, not on every later reasoning cycle (across any area) that hits the
     * same wall -- deduped by remembering which ceiling value was last notified about, which
     * self-resets the moment the owner raises (or lowers) total_operating_capital_cents to
     * anything else.
     *
     * @return ?int the newly enqueued task's id, or null if this exact ceiling was already notified about
     */
    public function notifyCapitalDepletedOnce(): ?int
    {
        $currentCeiling = $this->settings->get('total_operating_capital_cents', '0');
        if ($this->settings->get('capital_depleted_notified_for') === $currentCeiling) {
            return null;
        }

        $this->settings->set('capital_depleted_notified_for', (string) $currentCeiling);

        return $this->activity->record(
            category: 'system',
            summary: "Operating capital is depleted at the current ceiling of {$currentCeiling} cents.",
            level: 'error',
            requiresOwnerAttention: true,
        );
    }

    /**
     * Notifies the owner the first time a reasoning cycle, in any area, finds no AI provider
     * configured for the frontier tier -- not on every area or every later cycle that finds the
     * same outage -- deduplicated by a plain flag, cleared the moment any area's reasoning
     * actually succeeds again.
     *
     * @return ?int the newly enqueued task's id, or null if this outage was already notified about
     */
    public function notifyProviderUnavailableOnce(): ?int
    {
        if ($this->settings->get('provider_unavailable_notified', '0') === '1') {
            return null;
        }

        $this->settings->set('provider_unavailable_notified', '1');

        return $this->activity->record(
            category: 'system',
            summary: 'No AI reasoning provider is configured for the frontier tier; scheduled reasoning cannot proceed.',
            level: 'error',
            requiresOwnerAttention: true,
        );
    }

    public function clearProviderUnavailableNotice(): void
    {
        if ($this->settings->get('provider_unavailable_notified', '0') !== '0') {
            $this->settings->set('provider_unavailable_notified', '0');
        }
    }
}
