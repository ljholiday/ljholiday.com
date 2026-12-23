<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use LjHoliday\App\Acquisition\PlatformAdapter;
use LjHoliday\App\Acquisition\PlatformAdapterRegistry;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\DiscoveryRepository;
use LjHoliday\App\Business\SocialAccountRepository;
use LjHoliday\App\Business\SocialConversationRepository;
use LjHoliday\App\Business\SocialPublicationRepository;
use LjHoliday\App\Tasks\TaskHandler;
use RuntimeException;
use Throwable;

/**
 * Delivers one queued social_publications row through its account's real adapter. Idempotent:
 * a row that is no longer 'queued' (already delivered by an earlier attempt that crashed before
 * marking done) is simply skipped, never re-sent. A transport failure with no HTTP response at
 * all (the adapter's own "request could not be completed" wording, distinct from a definite
 * non-2xx rejection) leaves the row 'uncertain' for a later owner-reviewed sweep, rather than
 * guessing whether it actually went out.
 */
final class SocialPublishHandler implements TaskHandler
{
    public function __construct(
        private readonly SocialPublicationRepository $publications,
        private readonly SocialAccountRepository $accounts,
        private readonly DiscoveryRepository $discoveries,
        private readonly SocialConversationRepository $conversations,
        private readonly PlatformAdapterRegistry $adapters,
        private readonly ActivityLog $activity,
    ) {
    }

    public function type(): string
    {
        return 'social.publish';
    }

    public function handle(array $payload): void
    {
        $publicationId = (int) ($payload['publication_id'] ?? 0);
        $publication = $publicationId > 0 ? $this->publications->find($publicationId) : null;
        if ($publication === null || $publication['status'] !== 'queued') {
            return;
        }

        $account = $this->accounts->find((int) $publication['social_account_id']);
        if ($account === null) {
            $this->publications->markFailed($publicationId, 'The social account for this publication no longer exists.');

            return;
        }

        $adapter = $this->adapters->resolve($account['platform_key']);

        try {
            $result = match ($publication['content_type']) {
                'post' => $adapter->publish($account, $publication['body']),
                'reply' => $this->sendReply($adapter, $account, $publication),
                default => throw new RuntimeException("Social publication content_type '{$publication['content_type']}' has no delivery path."),
            };
        } catch (Throwable $error) {
            if (str_contains($error->getMessage(), 'could not be completed')) {
                $this->publications->markUncertain($publicationId, $error->getMessage());
                $this->activity->record(
                    category: 'acquisition',
                    summary: "Social publication #{$publicationId} got no response from {$account['platform_key']}; left uncertain for review.",
                    level: 'warning',
                    requiresOwnerAttention: true,
                );

                return;
            }

            // A definite rejection (a non-2xx response, not a dropped connection): retrying
            // identical content would just fail again, so this is recorded and left failed,
            // never retried by the dispatcher -- the task itself still completes normally.
            $this->publications->markFailed($publicationId, $error->getMessage());
            $this->activity->record(
                category: 'acquisition',
                summary: "Social publication #{$publicationId} was rejected by {$account['platform_key']}.",
                level: 'warning',
                detail: ['error' => $error->getMessage()],
            );

            return;
        }

        $this->publications->markPublished($publicationId, $result['external_post_id'], $result['external_url']);

        if ($publication['content_type'] === 'reply' && $publication['discovery_id'] !== null) {
            $discovery = $this->discoveries->find((int) $publication['discovery_id']);
            if ($discovery !== null) {
                $conversationId = $this->conversations->openOrContinue(
                    (int) $account['business_id'],
                    (int) $account['id'],
                    (int) $discovery['id'],
                    $account['platform_key'],
                    $discovery['external_post_id'],
                    $discovery['author_handle'] ?? 'unknown',
                );
                $this->conversations->recordMessage($conversationId, 'outbound', $publication['body'], $result['external_post_id'], $publicationId);
            }
        }
    }

    /** @param array<string, mixed> $account @param array<string, mixed> $publication @return array{external_post_id: string, external_url: string} */
    private function sendReply(PlatformAdapter $adapter, array $account, array $publication): array
    {
        if ($publication['discovery_id'] === null) {
            throw new RuntimeException('A reply publication with no discovery_id has nothing to reply to.');
        }
        $discovery = $this->discoveries->find((int) $publication['discovery_id']);
        if ($discovery === null) {
            throw new RuntimeException("Discovery {$publication['discovery_id']} no longer exists.");
        }

        return $adapter->reply($account, $discovery['external_post_id'], $publication['body']);
    }
}
