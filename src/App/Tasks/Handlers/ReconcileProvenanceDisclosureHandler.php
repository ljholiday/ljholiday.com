<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Commerce\ProvenanceDisclosureReconciliationService;
use LjHoliday\App\Tasks\TaskHandler;
use LjHoliday\App\Tasks\TaskQueue;
use Throwable;

/**
 * Keeps Provenance Disclosure's reconciled history current with no Provenance Disclosure
 * involvement at all: searches Stripe directly for transactions created since the last run,
 * past a short overlap margin so nothing near the boundary is missed (reconciliation is
 * idempotent, so reprocessing a few is harmless). Self-perpetuating, same pattern as
 * shelfpress.reconcile. A fulfillment task: recording real, already-settled transactions
 * accurately is an existing obligation, not a discretionary choice, so suspension does not
 * hold it.
 *
 * Gated independently by provenance_disclosure_reconciliation_enabled (off by default,
 * migration 030): Provenance Disclosure is a standalone business LJHoliday does not require to
 * operate, so this never makes its recurring external Stripe request, and never logs anything,
 * until the owner opts in.
 */
final class ReconcileProvenanceDisclosureHandler implements TaskHandler
{
    private const WATERMARK_KEY = 'provenance_disclosure_reconciled_until';

    private const OVERLAP_SECONDS = 300;

    private const NEXT_RUN_DELAY_SECONDS = 1800;

    public function __construct(
        private readonly ProvenanceDisclosureReconciliationService $reconciliation,
        private readonly OperationalSettings $settings,
        private readonly TaskQueue $queue,
        private readonly ActivityLog $activity,
    ) {
    }

    public function type(): string
    {
        return 'provenance_disclosure.reconcile';
    }

    public function handle(array $payload): void
    {
        if (!$this->settings->isProvenanceDisclosureReconciliationEnabled()) {
            $this->queue->enqueue($this->type(), [], 'fulfillment', gmdate('Y-m-d H:i:s', time() + self::NEXT_RUN_DELAY_SECONDS));

            return;
        }

        $since = (int) $this->settings->get(self::WATERMARK_KEY, '0');
        $now = time();

        try {
            $this->reconciliation->reconcileRecent(max(0, $since - self::OVERLAP_SECONDS));
            $this->reconciliation->recheckRefunds();
            $this->settings->set(self::WATERMARK_KEY, (string) $now);
        } catch (Throwable $error) {
            $this->activity->record(
                category: 'commerce',
                summary: 'Provenance Disclosure reconciliation sweep failed; will retry next cycle.',
                level: 'warning',
                detail: ['error' => $error->getMessage()],
            );
        }

        $this->queue->enqueue($this->type(), [], 'fulfillment', gmdate('Y-m-d H:i:s', time() + self::NEXT_RUN_DELAY_SECONDS));
    }
}
