<?php

declare(strict_types=1);

namespace LjHoliday\App\Acquisition;

use RuntimeException;

/**
 * Pinterest (API v5). Requires an app approved past Pinterest's "Trial" access tier to Standard
 * access before it may create Pins in production at all -- a reviewed application process, not
 * free self-service (see docs/acquisition-platforms.md). Pinterest's v5 API has no public
 * cross-account content search for third-party apps; it can only read the authorized account's
 * own boards/pins, which is not useful for discovering prospective customers, so this adapter
 * declares no search/discover capability.
 */
final class PinterestAdapter implements PlatformAdapter
{
    use CurlJsonRequestTrait;

    public function __construct(private readonly string $apiBase = 'https://api.pinterest.com/v5')
    {
    }

    public function platformKey(): string
    {
        return 'pinterest';
    }

    public function capabilities(): array
    {
        return [PlatformCapability::PUBLISH, PlatformCapability::MEDIA, PlatformCapability::VERIFY, PlatformCapability::METRICS];
    }

    public function verifyAccount(array $account): array
    {
        try {
            $this->jsonRequest('GET', $this->apiBase . '/user_account', $this->authHeaders($account));
        } catch (RuntimeException $exception) {
            return ['verified' => false, 'error' => $exception->getMessage()];
        }

        return ['verified' => true, 'error' => null];
    }

    public function search(array $account, string $query, int $limit = 20): array
    {
        throw new RuntimeException('Pinterest API v5 has no cross-account public content search available to third-party apps.');
    }

    /** $body must be "{board_id}\n{title}\n{public image URL}\n{destination link}" -- a Pin has no free-text-only form. */
    public function publish(array $account, string $body): array
    {
        $parts = explode("\n", $body, 4);
        if (count($parts) < 3) {
            throw new RuntimeException('A Pinterest pin needs "{board_id}\n{title}\n{public image URL}[\n{link}]".');
        }
        [$boardId, $title, $imageUrl] = $parts;
        $link = $parts[3] ?? null;

        $payload = [
            'board_id' => $boardId,
            'title' => $title,
            'media_source' => ['source_type' => 'image_url', 'url' => $imageUrl],
        ];
        if ($link !== null && $link !== '') {
            $payload['link'] = $link;
        }

        $response = $this->jsonRequest('POST', $this->apiBase . '/pins', $this->authHeaders($account), $payload);
        if (!isset($response['id'])) {
            throw new RuntimeException('Pinterest did not return a created pin id.');
        }

        return ['external_post_id' => (string) $response['id'], 'external_url' => "https://www.pinterest.com/pin/{$response['id']}"];
    }

    public function reply(array $account, string $inReplyToExternalPostId, string $body): array
    {
        throw new RuntimeException('Pinterest API v5 has no comment-reply endpoint for third-party apps.');
    }

    /** @return list<string> */
    private function authHeaders(array $account): array
    {
        return ['authorization: Bearer ' . $this->requiredEnv($this->requiredCredentialRef($account) . '_ACCESS_TOKEN')];
    }
}
