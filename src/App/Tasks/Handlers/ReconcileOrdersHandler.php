<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Commerce\FulfillmentService;
use LjHoliday\App\Commerce\OrderRepository;
use LjHoliday\App\Tasks\TaskHandler;
use LjHoliday\App\Tasks\TaskQueue;
use Throwable;

/**
 * Re-checks orders whose Checkout redirect or webhook never confirmed payment. This is the
 * "fulfillment retry" for commerce: the order itself, not an email, is what gets retried.
 * Self-perpetuating: each run enqueues the next one, so it only needs a single seed row.
 */
final class ReconcileOrdersHandler implements TaskHandler
{
    private const RECHECK_DELAY_SECONDS = 1800;
    private const NEXT_RUN_DELAY_SECONDS = 900;

    public function __construct(
        private readonly OrderRepository $orders,
        private readonly FulfillmentService $fulfillment,
        private readonly TaskQueue $queue,
        private readonly ActivityLog $activity,
    ) {
    }

    public function type(): string
    {
        return 'orders.reconcile';
    }

    public function handle(array $payload): void
    {
        foreach ($this->orders->dueForReconciliation() as $order) {
            $this->reconcileOne($order);
        }

        $this->queue->enqueue($this->type(), [], 'fulfillment', gmdate('Y-m-d H:i:s', time() + self::NEXT_RUN_DELAY_SECONDS));
    }

    /** @param array<string, mixed> $order */
    private function reconcileOne(array $order): void
    {
        $next = gmdate('Y-m-d H:i:s', time() + self::RECHECK_DELAY_SECONDS);

        try {
            if ($this->fulfillment->fulfillFromSession((string) $order['session_id']) === 'expired') {
                $next = null;
            }
        } catch (Throwable $error) {
            $this->activity->record(
                category: 'commerce',
                summary: "Reconciling order #{$order['id']} failed; will retry.",
                subjectType: 'order',
                subjectId: (string) $order['id'],
                level: 'warning',
                detail: ['error' => $error->getMessage()],
            );
        }

        $this->orders->rescheduleReconcile((int) $order['id'], $next);
    }
}
