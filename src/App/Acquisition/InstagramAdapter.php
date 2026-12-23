<?php

declare(strict_types=1);

namespace LjHoliday\App\Acquisition;

use RuntimeException;

/**
 * Instagram (Graph API, business accounts only). Requires the same Meta Business Verification
 * and App Review as Facebook (instagram_business_content_publish is an advanced-access
 * permission) -- see docs/acquisition-platforms.md. No public-content search endpoint exists
 * for third-party apps, so there is no search/discover capability regardless of approval
 * status. Publishing is a two-step container-then-publish flow and requires a real, publicly
 * reachable image/video URL -- there is no "text only" post on Instagram.
 */
final class InstagramAdapter implements PlatformAdapter
{
    use CurlJsonRequestTrait;

    public function __construct(private readonly string $apiBase = 'https://graph.facebook.com/v21.0')
    {
    }

    public function platformKey(): string
    {
        return 'instagram';
    }

    public function capabilities(): array
    {
        return [PlatformCapability::PUBLISH, PlatformCapability::REPLY, PlatformCapability::MEDIA, PlatformCapability::VERIFY, PlatformCapability::METRICS];
    }

    public function verifyAccount(array $account): array
    {
        try {
            $igUserId = $this->igUserId($account);
            $this->jsonRequest('GET', "{$this->apiBase}/{$igUserId}?fields=id,username&access_token=" . urlencode($this->token($account)), []);
        } catch (RuntimeException $exception) {
            return ['verified' => false, 'error' => $exception->getMessage()];
        }

        return ['verified' => true, 'error' => null];
    }

    public function search(array $account, string $query, int $limit = 20): array
    {
        throw new RuntimeException('Instagram Graph API has no public-content search endpoint available to third-party apps.');
    }

    /** $mediaUrl must be appended to $body as "{text}\n{image_url}" -- see class docblock; there is no text-only post. */
    public function publish(array $account, string $body): array
    {
        [$caption, $imageUrl] = $this->splitCaptionAndMediaUrl($body);
        $igUserId = $this->igUserId($account);
        $token = $this->token($account);

        $container = $this->jsonRequest('POST', "{$this->apiBase}/{$igUserId}/media", [], [
            'image_url' => $imageUrl,
            'caption' => $caption,
            'access_token' => $token,
        ]);
        if (!isset($container['id'])) {
            throw new RuntimeException('Instagram did not return a media container id.');
        }

        $published = $this->jsonRequest('POST', "{$this->apiBase}/{$igUserId}/media_publish", [], [
            'creation_id' => $container['id'],
            'access_token' => $token,
        ]);
        if (!isset($published['id'])) {
            throw new RuntimeException('Instagram did not return a published media id.');
        }

        return ['external_post_id' => (string) $published['id'], 'external_url' => "https://www.instagram.com/p/{$published['id']}"];
    }

    public function reply(array $account, string $inReplyToExternalPostId, string $body): array
    {
        $response = $this->jsonRequest('POST', "{$this->apiBase}/{$inReplyToExternalPostId}/replies", [], [
            'message' => $body,
            'access_token' => $this->token($account),
        ]);
        if (!isset($response['id'])) {
            throw new RuntimeException('Instagram did not return a created reply id.');
        }

        return ['external_post_id' => (string) $response['id'], 'external_url' => "https://www.instagram.com/p/{$response['id']}"];
    }

    /** @return array{0: string, 1: string} */
    private function splitCaptionAndMediaUrl(string $body): array
    {
        $lastNewline = strrpos($body, "\n");
        if ($lastNewline === false) {
            throw new RuntimeException('Instagram has no text-only post; supply "{caption}\n{public image URL}".');
        }

        return [substr($body, 0, $lastNewline), trim(substr($body, $lastNewline + 1))];
    }

    private function token(array $account): string
    {
        return $this->requiredEnv($this->requiredCredentialRef($account) . '_PAGE_TOKEN');
    }

    private function igUserId(array $account): string
    {
        return $this->requiredEnv($this->requiredCredentialRef($account) . '_IG_USER_ID');
    }
}
