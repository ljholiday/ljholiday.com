<?php

declare(strict_types=1);

namespace LjHoliday\App\Acquisition;

use RuntimeException;

/**
 * LinkedIn (Community Management API, /rest/posts). Requires acceptance into LinkedIn's
 * Community Management partner program -- a discretionary review, time-limited Development
 * tier, and an entirely separate Standard-tier application to lift call-volume limits (see
 * docs/acquisition-platforms.md). LinkedIn's member-social read permission (r_member_social)
 * is, as of this writing, a closed permission not accepting new requests at all, and there is
 * no public-content search API available to third-party apps -- so this adapter declares no
 * search/discover/reply capability, only originating a post as the authorized organization or
 * member.
 */
final class LinkedInAdapter implements PlatformAdapter
{
    use CurlJsonRequestTrait;

    public function __construct(private readonly string $apiBase = 'https://api.linkedin.com/rest')
    {
    }

    public function platformKey(): string
    {
        return 'linkedin';
    }

    public function capabilities(): array
    {
        return [PlatformCapability::PUBLISH, PlatformCapability::MEDIA, PlatformCapability::VERIFY];
    }

    public function verifyAccount(array $account): array
    {
        try {
            $this->jsonRequest('GET', $this->apiBase . '/me', $this->authHeaders($account));
        } catch (RuntimeException $exception) {
            return ['verified' => false, 'error' => $exception->getMessage()];
        }

        return ['verified' => true, 'error' => null];
    }

    public function search(array $account, string $query, int $limit = 20): array
    {
        throw new RuntimeException('LinkedIn has no public-content search API available to third-party apps.');
    }

    public function publish(array $account, string $body): array
    {
        $author = $this->requiredEnv($this->requiredCredentialRef($account) . '_AUTHOR_URN');
        $response = $this->jsonRequest('POST', $this->apiBase . '/posts', $this->authHeaders($account), [
            'author' => $author,
            'commentary' => $body,
            'visibility' => 'PUBLIC',
            'distribution' => ['feedDistribution' => 'MAIN_FEED'],
            'lifecycleState' => 'PUBLISHED',
        ]);
        if (!isset($response['id'])) {
            throw new RuntimeException('LinkedIn did not return a created post id.');
        }

        return ['external_post_id' => (string) $response['id'], 'external_url' => 'https://www.linkedin.com/feed/update/' . $response['id']];
    }

    public function reply(array $account, string $inReplyToExternalPostId, string $body): array
    {
        throw new RuntimeException('LinkedIn\'s member-social read permission (r_member_social) is a closed permission not currently accepting access requests, so no authorized reply path exists.');
    }

    /** @return list<string> */
    private function authHeaders(array $account): array
    {
        return [
            'authorization: Bearer ' . $this->requiredEnv($this->requiredCredentialRef($account) . '_ACCESS_TOKEN'),
            'LinkedIn-Version: 202501',
            'X-Restli-Protocol-Version: 2.0.0',
        ];
    }
}
