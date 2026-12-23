<?php

declare(strict_types=1);

namespace LjHoliday\App\Acquisition;

use RuntimeException;

/**
 * Facebook Pages (Graph API). Requires a Page access token obtained through an app that has
 * completed Meta's Business Verification and, for advanced access to page-posting
 * permissions, App Review -- not free, self-service access (see
 * docs/acquisition-platforms.md). Graph API has no general public-content search endpoint for
 * third-party apps, so this adapter has no search/discover capability at all, with or without
 * a credential -- organic listening on Facebook is out of reach of this API regardless of
 * approval status.
 */
final class FacebookAdapter implements PlatformAdapter
{
    use CurlJsonRequestTrait;

    public function __construct(private readonly string $apiBase = 'https://graph.facebook.com/v21.0')
    {
    }

    public function platformKey(): string
    {
        return 'facebook';
    }

    public function capabilities(): array
    {
        return [PlatformCapability::PUBLISH, PlatformCapability::REPLY, PlatformCapability::MEDIA, PlatformCapability::VERIFY, PlatformCapability::METRICS];
    }

    public function verifyAccount(array $account): array
    {
        try {
            $this->jsonRequest('GET', $this->apiBase . '/me?access_token=' . urlencode($this->token($account)), []);
        } catch (RuntimeException $exception) {
            return ['verified' => false, 'error' => $exception->getMessage()];
        }

        return ['verified' => true, 'error' => null];
    }

    public function search(array $account, string $query, int $limit = 20): array
    {
        throw new RuntimeException('Facebook Graph API has no public-content search endpoint available to third-party apps.');
    }

    public function publish(array $account, string $body): array
    {
        $pageId = $this->pageId($account);
        $response = $this->jsonRequest('POST', "{$this->apiBase}/{$pageId}/feed", [], [
            'message' => $body,
            'access_token' => $this->token($account),
        ]);
        if (!isset($response['id'])) {
            throw new RuntimeException('Facebook did not return a created post id.');
        }

        return ['external_post_id' => (string) $response['id'], 'external_url' => "https://www.facebook.com/{$response['id']}"];
    }

    public function reply(array $account, string $inReplyToExternalPostId, string $body): array
    {
        $response = $this->jsonRequest('POST', "{$this->apiBase}/{$inReplyToExternalPostId}/comments", [], [
            'message' => $body,
            'access_token' => $this->token($account),
        ]);
        if (!isset($response['id'])) {
            throw new RuntimeException('Facebook did not return a created comment id.');
        }

        return ['external_post_id' => (string) $response['id'], 'external_url' => "https://www.facebook.com/{$response['id']}"];
    }

    private function token(array $account): string
    {
        return $this->requiredEnv($this->requiredCredentialRef($account) . '_PAGE_TOKEN');
    }

    private function pageId(array $account): string
    {
        return $this->requiredEnv($this->requiredCredentialRef($account) . '_PAGE_ID');
    }
}
