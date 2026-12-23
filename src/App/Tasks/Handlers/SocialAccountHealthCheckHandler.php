<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use LjHoliday\App\Acquisition\PlatformAdapterRegistry;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\SocialAccountRepository;
use LjHoliday\App\Tasks\TaskQueue;
use LjHoliday\App\Tasks\TaskHandler;

/**
 * Periodic verifyAccount() sweep over every account still worth checking (active, needs_reauth
 * or rate_limited -- never suspended or disabled, both of which are the owner's own deliberate
 * choice to stop checking). A account that verifies again after needs_reauth/rate_limited is
 * healed back to active automatically; a newly-failing account is marked needs_reauth and
 * raises owner attention through the same ActivityLog path every other incident uses. One
 * platform's account failing here never touches any other account's status -- the independent
 * per-account kill switch the assignment calls for.
 */
final class SocialAccountHealthCheckHandler implements TaskHandler
{
    private const NEXT_RUN_DELAY_SECONDS = 3600;

    public function __construct(
        private readonly SocialAccountRepository $accounts,
        private readonly PlatformAdapterRegistry $adapters,
        private readonly ActivityLog $activity,
        private readonly TaskQueue $queue,
    ) {
    }

    public function type(): string
    {
        return 'social.account_health_check';
    }

    public function handle(array $payload): void
    {
        $checkable = array_filter(
            $this->accounts->all(),
            static fn (array $account): bool => in_array($account['status'], ['active', 'needs_reauth', 'rate_limited'], true),
        );

        foreach ($checkable as $account) {
            $adapter = $this->adapters->resolve($account['platform_key']);
            $result = $adapter->verifyAccount($account);

            if ($result['verified']) {
                if ($account['status'] !== 'active') {
                    $this->accounts->markVerified((int) $account['id']);
                    $this->activity->record(
                        category: 'acquisition',
                        summary: "Social account #{$account['id']} ({$account['platform_key']}:{$account['display_handle']}) re-verified and is active again.",
                    );
                }

                continue;
            }

            if ($account['status'] !== 'needs_reauth') {
                $this->accounts->markFailed((int) $account['id'], 'needs_reauth', $result['error'] ?? 'Verification failed.');
                $this->activity->record(
                    category: 'acquisition',
                    summary: "Social account #{$account['id']} ({$account['platform_key']}:{$account['display_handle']}) failed verification and needs re-authorization.",
                    level: 'warning',
                    detail: ['error' => $result['error'] ?? null],
                    requiresOwnerAttention: true,
                );
            }
        }

        $this->queue->enqueue($this->type(), [], 'fulfillment', gmdate('Y-m-d H:i:s', time() + self::NEXT_RUN_DELAY_SECONDS));
    }
}
