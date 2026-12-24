<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\PageViewRepository;
use PDO;

/**
 * What progress actually looks like, reusing only existing, already-deterministic queries
 * (never a new judgment of its own): real commercial funnel counts across the whole business,
 * and -- alongside AgentProposalRepository's own area/tier spend breakdowns -- the cheap tier's
 * own triage escalation rate. Fed to the admin dashboard's acquisition page and to
 * BusinessStrategyReasoningHandler's own reallocation judgment alike, so the owner and the
 * business strategy function see the same numbers.
 */
final class FunctionalAreaMetricsService
{
    public function __construct(
        private readonly PDO $db,
        private readonly PageViewRepository $pageViews,
        private readonly LedgerRepository $ledger,
    ) {
    }

    /**
     * @return array{
     *     discoveries_found: int, discoveries_qualified: int, open_conversations: int,
     *     acquisition_attempts_completed: int, product_visitors_last_7_days: int,
     *     product_visitors_all_time: int, checkout_sessions_initiated: int,
     *     sales_completed: int, net_profit_cents: int,
     * }
     */
    public function commercialFunnel(): array
    {
        $productViews = $this->pageViews->totalsForAllSlugs('product');

        return [
            'discoveries_found' => (int) $this->db->query('SELECT COUNT(*) FROM discoveries')->fetchColumn(),
            'discoveries_qualified' => (int) $this->db->query(
                "SELECT COUNT(*) FROM discoveries WHERE triage_status = 'promising' OR commercial_relevance IN ('medium', 'high')",
            )->fetchColumn(),
            'open_conversations' => (int) $this->db->query(
                "SELECT COUNT(*) FROM social_conversations WHERE status IN ('open', 'awaiting_reply')",
            )->fetchColumn(),
            'acquisition_attempts_completed' => (int) $this->db->query(
                "SELECT COUNT(*) FROM social_publications WHERE status = 'published'",
            )->fetchColumn(),
            'product_visitors_last_7_days' => array_sum(array_column($productViews, 'last_7_days')),
            'product_visitors_all_time' => array_sum(array_column($productViews, 'all_time')),
            'checkout_sessions_initiated' => (int) $this->db->query('SELECT COUNT(*) FROM orders')->fetchColumn(),
            'sales_completed' => (int) $this->db->query('SELECT COUNT(*) FROM orders WHERE paid_at IS NOT NULL')->fetchColumn(),
            'net_profit_cents' => $this->ledger->totals()['net_cents'],
        ];
    }
}
