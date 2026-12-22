<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Commerce\ShelfpressReconciliationService;
use LjHoliday\App\Tasks\TaskHandler;
use LjHoliday\App\Tasks\TaskQueue;
use Throwable;

/**
 * Keeps Shelfpress's reconciled history current with no Shelfpress involvement at all: searches
 * Stripe directly for transactions created since the last run, past a short overlap margin so
 * nothing near the boundary is missed (reconciliation is idempotent, so reprocessing a few is
 * harmless). Self-perpetuating, same pattern as orders.reconcile and email.ingest. A fulfillment
 * task: recording real, already-settled transactions accurately is an existing obligation, not
 * a discretionary choice, so suspension does not hold it.
 *
 * Gated independently by shelfpress_reconciliation_enabled (off by default, migration 011):
 * Shelfpress is a standalone business LJHoliday does not require to operate, so this never makes
 * its recurring external Stripe request, and never logs anything, until the owner opts in.
 */
final class ReconcileShelfpressHandler implements TaskHandler
{
    private const WATERMARK_KEY = 'shelfpress_reconciled_until';

    private const OVERLAP_SECONDS = 300;

    private const NEXT_RUN_DELAY_SECONDS = 1800;

    public function __construct(
        private readonly ShelfpressReconciliationService $reconciliation,
        private readonly OperationalSettings $settings,
        private readonly TaskQueue $queue,
        private readonly ActivityLog $activity,
    ) {
    }

    public function type(): string
    {
        return 'shelfpress.reconcile';
    }

    public function handle(array $payload): void
    {
        if (!$this->settings->isShelfpressReconciliationEnabled()) {
            // Off by default (migration 011): no Stripe request, no log entry -- disabled means
            // disabled, not a recurring warning. Still re-enqueues itself so enabling the
            // setting later takes effect on the very next cycle, with no redeploy needed.
            $this->queue->enqueue($this->type(), [], 'fulfillment', gmdate('Y-m-d H:i:s', time() + self::NEXT_RUN_DELAY_SECONDS));

            return;
        }

        $since = (int) $this->settings->get(self::WATERMARK_KEY, '0');
        $now = time();

        try {
            $this->reconciliation->reconcileRecent(max(0, $since - self::OVERLAP_SECONDS));
            // A refund or dispute can happen well after a transaction was first discovered;
            // reconcileRecent()'s own created>N watermark can never by itself catch one.
            $this->reconciliation->recheckRefunds();
            $this->settings->set(self::WATERMARK_KEY, (string) $now);
        } catch (Throwable $error) {
            // Not configured, or Stripe is unreachable: leave the watermark where it was, and
            // this stays a routine warning, not an owner-attention incident -- it is expected
            // whenever LJHoliday has no Stripe credential configured at all.
            $this->activity->record(
                category: 'commerce',
                summary: 'Shelfpress reconciliation sweep failed; will retry next cycle.',
                level: 'warning',
                detail: ['error' => $error->getMessage()],
            );
        }

        $this->queue->enqueue($this->type(), [], 'fulfillment', gmdate('Y-m-d H:i:s', time() + self::NEXT_RUN_DELAY_SECONDS));
    }
}
