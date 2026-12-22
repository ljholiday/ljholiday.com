<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\OwnerNotificationService;
use LjHoliday\App\Tasks\TaskHandler;
use LjHoliday\App\Tasks\TaskQueue;

/**
 * "Financial and operational summary", once a day: broader than the six-hourly commercial
 * report -- revenue/expense/net, per-product totals, queue health, and anything still
 * awaiting owner attention. Self-perpetuating, same pattern as agent.reason.
 */
final class OwnerNotificationDailyHandler implements TaskHandler
{
    private const NEXT_RUN_DELAY_SECONDS = 24 * 3600;

    /** The id of the next-run task the most recent handle() call enqueued, for a caller that needs to identify it precisely rather than by when it appeared. */
    private ?int $lastEnqueuedTaskId = null;

    public function __construct(
        private readonly OwnerNotificationService $notifications,
        private readonly TaskQueue $queue,
        private readonly LedgerRepository $ledger,
        private readonly ActivityLog $activity,
        private readonly OperationalSettings $settings,
    ) {
    }

    public function type(): string
    {
        return 'owner_notification.daily';
    }

    public function lastEnqueuedTaskId(): ?int
    {
        return $this->lastEnqueuedTaskId;
    }

    /** @param array<string, mixed> $payload */
    public function handle(array $payload): void
    {
        $totals = $this->ledger->totals();
        $counts = $this->queue->countsByStatus();

        $lines = [
            'Financial and operational summary, as of ' . gmdate('Y-m-d H:i:s') . ' UTC.',
            '',
            sprintf('Revenue: $%.2f', $totals['revenue_cents'] / 100),
            sprintf('Expenses: $%.2f', $totals['expense_cents'] / 100),
            sprintf('Net profit: $%.2f', $totals['net_cents'] / 100),
            '',
            'By product:',
        ];
        foreach ($this->ledger->totalsByProduct() as $row) {
            $lines[] = sprintf(
                '  %s: revenue $%.2f, expense $%.2f, net $%.2f',
                $row['slug'] ?? '(unattributed)',
                $row['revenue_cents'] / 100,
                $row['expense_cents'] / 100,
                $row['net_cents'] / 100,
            );
        }

        $lines[] = '';
        $lines[] = sprintf(
            'Queue: %d pending, %d running, %d done, %d failed',
            $counts['pending'],
            $counts['running'],
            $counts['done'],
            $counts['failed'],
        );

        $pending = $this->activity->pendingOwnerAttention(10);
        $lines[] = '';
        $lines[] = $pending === [] ? 'Nothing is currently awaiting your attention.' : 'Awaiting your attention:';
        foreach ($pending as $entry) {
            $lines[] = sprintf('  [%s] %s: %s', $entry['occurred_at'], $entry['level'], $entry['summary']);
        }

        $this->notifications->send('Financial and operational summary', implode("\n", $lines));

        $this->lastEnqueuedTaskId = $this->queue->enqueue($this->type(), [], 'fulfillment', gmdate('Y-m-d H:i:s', time() + self::NEXT_RUN_DELAY_SECONDS));
    }
}
