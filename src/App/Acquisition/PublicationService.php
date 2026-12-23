<?php

declare(strict_types=1);

namespace LjHoliday\App\Acquisition;

use DomainException;
use LjHoliday\App\Business\CommunityRepository;
use LjHoliday\App\Business\DiscoveryRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\SocialAccountRepository;
use LjHoliday\App\Business\SocialConversationRepository;
use LjHoliday\App\Business\SocialPublicationRepository;
use LjHoliday\App\Tasks\TaskQueue;

/**
 * Validates and queues a social publication; the real network call happens later, in
 * SocialPublishHandler through the task queue, exactly like OutboundMessageService queues
 * email.outbound for SendOutboundMailHandler rather than sending synchronously. Every check
 * here runs in code, not on the model's own rationale: account authorization, platform
 * capability, community standing and duplicate-content prevention are independent of whatever
 * the model says about why a given post or reply is appropriate.
 */
final class PublicationService
{
    public function __construct(
        private readonly PlatformAdapterRegistry $adapters,
        private readonly SocialAccountRepository $accounts,
        private readonly SocialPublicationRepository $publications,
        private readonly DiscoveryRepository $discoveries,
        private readonly CommunityRepository $communities,
        private readonly SocialConversationRepository $conversations,
        private readonly OperationalSettings $settings,
        private readonly TaskQueue $tasks,
    ) {
    }

    /** Publishes a new, original post -- never addressed to anyone who has not already engaged publicly; see queueReply() for that. */
    public function queueOriginalPost(int $businessId, ?int $campaignId, int $socialAccountId, string $body, string $dedupKey): int
    {
        $account = $this->authorizedAccount($businessId, $socialAccountId, PlatformCapability::PUBLISH);

        $publicationId = $this->publications->queue($campaignId, $socialAccountId, null, 'post', $body, $dedupKey);
        $this->tasks->enqueue('social.publish', ['publication_id' => $publicationId], 'discretionary');

        return $publicationId;
    }

    /**
     * Replies to an already-public discovery the account did not originate -- the only path by
     * which this engine may ever address someone who has not already reached out. Requires the
     * discovery to have actually been evaluated first (never a reply to a raw, unassessed
     * discovery), and its community, if known, to not be marked 'avoid'. dedup_key is always
     * "reply:{discovery_id}": at most one reply is ever queued for the same discovery, from the
     * same account, regardless of campaign -- the structural guard against duplicate outreach.
     */
    public function queueReply(int $businessId, ?int $campaignId, int $discoveryId, int $socialAccountId, string $body): int
    {
        $account = $this->authorizedAccount($businessId, $socialAccountId, PlatformCapability::REPLY);

        $discovery = $this->discoveries->find($discoveryId);
        if ($discovery === null || (int) $discovery['business_id'] !== $businessId) {
            throw new DomainException("Discovery {$discoveryId} does not exist for this business.");
        }
        if ($discovery['status'] === 'new') {
            throw new DomainException("Discovery {$discoveryId} has not been evaluated yet; evaluate it before replying.");
        }
        if (!in_array($discovery['status'], ['evaluated'], true)) {
            throw new DomainException("Discovery {$discoveryId} is already {$discovery['status']}; it cannot be replied to again.");
        }
        if ($discovery['community_id'] !== null) {
            $community = $this->communities->find((int) $discovery['community_id']);
            if ($community !== null && $community['status'] === 'avoid') {
                throw new DomainException("This community is marked 'avoid'; refusing to queue a reply into it.");
            }
        }

        $existingConversation = $this->conversations->findByThread($socialAccountId, $discovery['external_post_id']);
        if ($existingConversation !== null && $existingConversation['status'] === 'declined') {
            throw new DomainException('The counterpart in this thread has declined further communication; no reply may be queued.');
        }

        $publicationId = $this->publications->queue($campaignId, $socialAccountId, $discoveryId, 'reply', $body, "reply:{$discoveryId}");
        $this->tasks->enqueue('social.publish', ['publication_id' => $publicationId], 'discretionary');
        $this->discoveries->markStatus($discoveryId, 'responded');

        return $publicationId;
    }

    private function authorizedAccount(int $businessId, int $socialAccountId, string $requiredCapability): array
    {
        if (!$this->settings->isSocialPublicationEnabled()) {
            throw new DomainException('Social publication is not enabled (social_publication_enabled is false).');
        }

        $account = $this->accounts->find($socialAccountId);
        if ($account === null || (int) $account['business_id'] !== $businessId) {
            throw new DomainException("Social account {$socialAccountId} does not exist for this business.");
        }
        if ($account['status'] !== 'active') {
            throw new DomainException("Social account {$socialAccountId} is not active (status: {$account['status']}).");
        }

        $adapter = $this->adapters->resolve($account['platform_key']);
        if (!in_array($requiredCapability, $adapter->capabilities(), true)) {
            throw new DomainException("The {$account['platform_key']} adapter does not support {$requiredCapability} for this account.");
        }

        return $account;
    }
}
