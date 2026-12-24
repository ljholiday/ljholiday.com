<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use LjHoliday\App\Acquisition\SocialListeningService;
use LjHoliday\App\Business\BusinessRepository;
use LjHoliday\App\Business\CampaignRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\App\Business\SocialAccountRepository;
use LjHoliday\App\Tasks\TaskQueue;
use LjHoliday\App\Tasks\TaskHandler;

/**
 * Baseline social listening coverage, running on its own fixed schedule with no model call and
 * (for every platform but X) no cost -- never waiting on acquisition's own reasoning cycle to
 * choose a term. For each active business with at least one active, search-capable social
 * account, builds search terms deterministically from its own active campaigns' audience text
 * and its own published products' names -- never a model's judgment, which is
 * AcquisitionReasoningHandler's own run_social_listening to use when it wants a deliberately
 * chosen term instead. SocialListeningService's own structural dedup
 * (discoveries' unique platform_key/external_post_id) makes repeated sweeps over the same terms
 * safe.
 */
final class SocialListeningSweepHandler implements TaskHandler
{
    private const NEXT_RUN_DELAY_SECONDS = 1800;

    public function __construct(
        private readonly SocialListeningService $listening,
        private readonly BusinessRepository $businesses,
        private readonly CampaignRepository $campaigns,
        private readonly ProductRepository $products,
        private readonly SocialAccountRepository $accounts,
        private readonly OperationalSettings $settings,
        private readonly TaskQueue $queue,
    ) {
    }

    public function type(): string
    {
        return 'social.listening_sweep';
    }

    public function handle(array $payload): void
    {
        if ($this->settings->isSocialListeningEnabled()) {
            foreach ($this->businesses->all('active') as $business) {
                $this->sweepBusiness((int) $business['id']);
            }
        }

        $this->queue->enqueue($this->type(), [], 'discretionary', gmdate('Y-m-d H:i:s', time() + self::NEXT_RUN_DELAY_SECONDS));
    }

    private function sweepBusiness(int $businessId): void
    {
        if ($this->accounts->activeForBusiness($businessId) === []) {
            return;
        }

        $terms = [];
        foreach ($this->campaigns->forBusiness($businessId, 'active') as $campaign) {
            $audience = trim((string) ($campaign['audience'] ?? ''));
            if ($audience !== '') {
                $terms[$audience] = true;
            }
        }
        foreach ($this->products->all('published') as $product) {
            if ((int) ($product['business_id'] ?? 0) === $businessId) {
                $terms[$product['name']] = true;
            }
        }

        foreach (array_keys($terms) as $term) {
            $this->listening->listen($businessId, null, $term);
        }
    }
}
