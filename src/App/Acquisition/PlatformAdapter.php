<?php

declare(strict_types=1);

namespace LjHoliday\App\Acquisition;

/**
 * One platform's own capability, independent of any other. PlatformAdapterRegistry resolves
 * one implementation per platform_key, the same shape as ModelRouter resolving an AiProvider
 * per reasoning tier. An adapter never represents a capability as operational that the
 * platform, or the specific authorized account calling it, does not actually have -- every
 * method must throw rather than fabricate a result when it cannot really perform the call
 * (missing credential, unauthorized scope, platform access not yet granted).
 */
interface PlatformAdapter
{
    /** A short, stable identifier, e.g. "bluesky", "mastodon", "reddit". */
    public function platformKey(): string;

    /** @return list<string> subset of PlatformCapability::ALL this adapter can really perform right now. */
    public function capabilities(): array;

    /**
     * Confirms the account's credential actually authenticates and is in good standing.
     * Never throws for an expected authentication failure -- that is exactly what this call
     * exists to detect -- only for a genuine transport failure (no response at all).
     *
     * @param array{credential_env_ref: ?string, display_handle: string} $account
     * @return array{verified: bool, error: ?string}
     */
    public function verifyAccount(array $account): array;

    /**
     * A real, provider-side search for public posts matching $query -- the basis of continuous
     * social listening. Never a fabricated or cached result.
     *
     * @param array{credential_env_ref: ?string, display_handle: string} $account
     * @return list<array{external_post_id: string, external_url: string, author_handle: string, body: string, published_at: string}>
     */
    public function search(array $account, string $query, int $limit = 20): array;

    /**
     * Publishes a new, original post -- never a reply to an existing conversation; see reply().
     *
     * @param array{credential_env_ref: ?string, display_handle: string} $account
     * @return array{external_post_id: string, external_url: string}
     */
    public function publish(array $account, string $body): array;

    /**
     * Replies to an already-public post the account did not originate -- the only path by
     * which this engine may ever address someone who has not already reached out, consistent
     * with the owner's permanent operating principle against unsolicited contact.
     *
     * @param array{credential_env_ref: ?string, display_handle: string} $account
     * @return array{external_post_id: string, external_url: string}
     */
    public function reply(array $account, string $inReplyToExternalPostId, string $body): array;
}
