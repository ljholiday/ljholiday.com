<?php

declare(strict_types=1);

namespace LjHoliday\App\Acquisition;

use RuntimeException;

/**
 * YouTube (Data API v3). Unlike the other approval-gated platforms, public search (search.list)
 * needs only a free Google Cloud API key and counts against a 10,000-unit/day quota (100 units
 * per search call) -- no business review. Posting a *new* top-level comment thread
 * (commentThreads.insert, OAuth-authorized) is likewise generally available. Replying to an
 * existing comment (comments.insert) is, as of this writing, limited to a pilot of approved
 * Google Cloud projects (see docs/acquisition-platforms.md) -- reply() here always targets a
 * video (a new comment thread under it), never an existing comment, and throws rather than call
 * the pilot-gated endpoint.
 */
final class YouTubeAdapter implements PlatformAdapter
{
    use CurlJsonRequestTrait;

    public function __construct(private readonly string $apiBase = 'https://www.googleapis.com/youtube/v3')
    {
    }

    public function platformKey(): string
    {
        return 'youtube';
    }

    public function capabilities(): array
    {
        return [PlatformCapability::SEARCH, PlatformCapability::DISCOVER, PlatformCapability::READ, PlatformCapability::REPLY, PlatformCapability::VERIFY, PlatformCapability::METRICS];
    }

    public function verifyAccount(array $account): array
    {
        try {
            $this->jsonRequest('GET', $this->apiBase . '/channels?part=id&mine=true', $this->oauthHeaders($account));
        } catch (RuntimeException $exception) {
            return ['verified' => false, 'error' => $exception->getMessage()];
        }

        return ['verified' => true, 'error' => null];
    }

    public function search(array $account, string $query, int $limit = 20): array
    {
        if (trim($query) === '') {
            throw new RuntimeException('A search query cannot be empty.');
        }

        $apiKey = $this->requiredEnv($this->requiredCredentialRef($account) . '_API_KEY');
        $url = $this->apiBase . '/search?' . http_build_query([
            'part' => 'snippet',
            'type' => 'video',
            'q' => $query,
            'maxResults' => max(1, min($limit, 50)),
            'key' => $apiKey,
        ]);
        $response = $this->jsonRequest('GET', $url, []);

        $items = $response['items'] ?? [];
        if (!is_array($items)) {
            return [];
        }

        $results = [];
        foreach ($items as $item) {
            $videoId = $item['id']['videoId'] ?? null;
            $snippet = $item['snippet'] ?? null;
            if (!is_string($videoId) || !is_array($snippet)) {
                continue;
            }
            $results[] = [
                'external_post_id' => $videoId,
                'external_url' => "https://www.youtube.com/watch?v={$videoId}",
                'author_handle' => (string) ($snippet['channelTitle'] ?? ''),
                'body' => trim(($snippet['title'] ?? '') . ' -- ' . ($snippet['description'] ?? '')),
                'published_at' => (string) ($snippet['publishedAt'] ?? ''),
            ];
        }

        return $results;
    }

    public function publish(array $account, string $body): array
    {
        throw new RuntimeException('YouTube has no generic "post" action outside a video a channel itself uploads; use reply() to comment on a relevant video.');
    }

    /** $inReplyToExternalPostId is a video id, never an existing comment's id -- see class docblock. */
    public function reply(array $account, string $inReplyToExternalPostId, string $body): array
    {
        $response = $this->jsonRequest('POST', $this->apiBase . '/commentThreads?part=snippet', $this->oauthHeaders($account), [
            'snippet' => [
                'videoId' => $inReplyToExternalPostId,
                'topLevelComment' => ['snippet' => ['textOriginal' => $body]],
            ],
        ]);
        $commentId = $response['snippet']['topLevelComment']['id'] ?? null;
        if (!is_string($commentId)) {
            throw new RuntimeException('YouTube did not return a created comment thread id.');
        }

        return ['external_post_id' => $commentId, 'external_url' => "https://www.youtube.com/watch?v={$inReplyToExternalPostId}&lc={$commentId}"];
    }

    /** @return list<string> */
    private function oauthHeaders(array $account): array
    {
        return ['authorization: Bearer ' . $this->requiredEnv($this->requiredCredentialRef($account) . '_OAUTH_TOKEN')];
    }
}
