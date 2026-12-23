<?php

declare(strict_types=1);

namespace LjHoliday\App\Acquisition;

use RuntimeException;

/**
 * X (API v2). Since February 2026 X's default model is pay-per-use with no free tier for new
 * developers at all -- publishing a post, reading a post, and recent search each bill per call
 * against the account's own payment method (see docs/acquisition-platforms.md for current
 * rates and sourcing). This is the one platform in this registry where ordinary organic
 * participation is itself metered spending, not merely a credentialing/approval gate -- any
 * account enabled here must have its own per-call cost tracked through the same
 * administrative_expenses ledger every other billable provider call already uses, never
 * treated as free.
 */
final class XAdapter implements PlatformAdapter
{
    use CurlJsonRequestTrait;

    public function __construct(private readonly string $apiBase = 'https://api.x.com/2')
    {
    }

    public function platformKey(): string
    {
        return 'x';
    }

    public function capabilities(): array
    {
        return [PlatformCapability::SEARCH, PlatformCapability::PUBLISH, PlatformCapability::REPLY, PlatformCapability::VERIFY, PlatformCapability::METRICS];
    }

    public function verifyAccount(array $account): array
    {
        try {
            $this->jsonRequest('GET', $this->apiBase . '/users/me', $this->authHeaders($account));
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

        $url = $this->apiBase . '/tweets/search/recent?' . http_build_query([
            'query' => $query,
            'max_results' => max(10, min($limit, 100)),
            'tweet.fields' => 'created_at,author_id',
        ]);
        $response = $this->jsonRequest('GET', $url, $this->authHeaders($account));

        $tweets = $response['data'] ?? [];
        if (!is_array($tweets)) {
            return [];
        }

        $results = [];
        foreach ($tweets as $tweet) {
            if (!is_array($tweet) || !isset($tweet['id'])) {
                continue;
            }
            $results[] = [
                'external_post_id' => (string) $tweet['id'],
                'external_url' => 'https://x.com/i/web/status/' . $tweet['id'],
                'author_handle' => (string) ($tweet['author_id'] ?? ''),
                'body' => (string) ($tweet['text'] ?? ''),
                'published_at' => (string) ($tweet['created_at'] ?? ''),
            ];
        }

        return $results;
    }

    public function publish(array $account, string $body): array
    {
        $response = $this->jsonRequest('POST', $this->apiBase . '/tweets', $this->authHeaders($account), ['text' => $body]);

        return $this->publishResult($response);
    }

    public function reply(array $account, string $inReplyToExternalPostId, string $body): array
    {
        $response = $this->jsonRequest('POST', $this->apiBase . '/tweets', $this->authHeaders($account), [
            'text' => $body,
            'reply' => ['in_reply_to_tweet_id' => $inReplyToExternalPostId],
        ]);

        return $this->publishResult($response);
    }

    /** @return array{external_post_id: string, external_url: string} */
    private function publishResult(array $response): array
    {
        $id = $response['data']['id'] ?? null;
        if (!is_string($id)) {
            throw new RuntimeException('X did not return a created post id.');
        }

        return ['external_post_id' => $id, 'external_url' => "https://x.com/i/web/status/{$id}"];
    }

    /** @return list<string> */
    private function authHeaders(array $account): array
    {
        return ['authorization: Bearer ' . $this->requiredEnv($this->requiredCredentialRef($account) . '_OAUTH_TOKEN')];
    }
}
