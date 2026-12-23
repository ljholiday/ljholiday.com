<?php

declare(strict_types=1);

namespace LjHoliday\App\Acquisition;

use RuntimeException;

/**
 * Reddit. Unlike Bluesky and Mastodon, this is no longer a free, no-review platform as of this
 * writing: Reddit's own 2025-2026 policy changes closed self-service "script" app registration
 * to a reviewed Responsible Builder Policy process, with public API access itself scheduled to
 * end entirely (see docs/acquisition-platforms.md for sourcing and dates). The adapter below is
 * built to Reddit's documented OAuth2 password-grant shape regardless, exactly like every other
 * credential-gated platform in this codebase -- real, independently testable against a loopback
 * fixture, failing closed without a credential, so it is ready the moment (if ever) a reviewed
 * app is actually granted.
 *
 * Needs four secrets per account, not one: $account['credential_env_ref'] names a *prefix*
 * (e.g. "REDDIT_JJ"), and this adapter reads {prefix}_CLIENT_ID, {prefix}_CLIENT_SECRET,
 * {prefix}_USERNAME, {prefix}_PASSWORD.
 */
final class RedditAdapter implements PlatformAdapter
{
    public function __construct(private readonly string $apiBase = 'https://oauth.reddit.com', private readonly string $authBase = 'https://www.reddit.com', private readonly string $userAgent = 'ljholiday-acquisition-engine/1.0')
    {
    }

    public function platformKey(): string
    {
        return 'reddit';
    }

    /**
     * No PUBLISH: Reddit has no undifferentiated "post anywhere" action -- a submission
     * requires a specific subreddit and title, chosen only once that subreddit's own rules
     * have been checked, which publish() below refuses to guess at. Declaring PUBLISH here
     * would let PublicationService authorize a publish_social_content action against this
     * account that is certain to fail.
     */
    public function capabilities(): array
    {
        return [
            PlatformCapability::SEARCH,
            PlatformCapability::DISCOVER,
            PlatformCapability::READ,
            PlatformCapability::REPLY,
            PlatformCapability::VERIFY,
        ];
    }

    public function verifyAccount(array $account): array
    {
        try {
            $this->token($account);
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

        $token = $this->token($account);
        $url = $this->apiBase . '/search?' . http_build_query([
            'q' => $query,
            'limit' => max(1, min($limit, 100)),
            'sort' => 'new',
        ]);
        $response = $this->request('GET', $url, $token);

        $children = $response['data']['children'] ?? [];
        if (!is_array($children)) {
            return [];
        }

        $results = [];
        foreach ($children as $child) {
            $data = is_array($child) ? ($child['data'] ?? null) : null;
            if (!is_array($data) || !isset($data['name'], $data['permalink'])) {
                continue;
            }
            $results[] = [
                'external_post_id' => (string) $data['name'],
                'external_url' => 'https://www.reddit.com' . $data['permalink'],
                'author_handle' => (string) ($data['author'] ?? ''),
                'body' => (string) ($data['selftext'] !== '' ? $data['selftext'] : ($data['title'] ?? '')),
                'published_at' => isset($data['created_utc']) ? gmdate('c', (int) $data['created_utc']) : '',
            ];
        }

        return $results;
    }

    public function publish(array $account, string $body): array
    {
        throw new RuntimeException(
            'Reddit has no single "publish anywhere" action: a submission requires a specific ' .
            'subreddit and title, and that subreddit\'s own rules must be checked first -- use ' .
            'reply() against a discovered post, or submit through SocialListeningService\'s ' .
            'community-scoped flow once a target subreddit is chosen.',
        );
    }

    public function reply(array $account, string $inReplyToExternalPostId, string $body): array
    {
        $token = $this->token($account);
        $response = $this->request('POST', $this->apiBase . '/api/comment', $token, [
            'thing_id' => $inReplyToExternalPostId,
            'text' => $body,
            'api_type' => 'json',
        ]);

        $things = $response['json']['data']['things'] ?? [];
        $first = is_array($things) ? ($things[0]['data'] ?? null) : null;
        if (!is_array($first) || !isset($first['name'], $first['permalink'])) {
            throw new RuntimeException('Reddit did not return a created comment.');
        }

        return [
            'external_post_id' => (string) $first['name'],
            'external_url' => 'https://www.reddit.com' . $first['permalink'],
        ];
    }

    /** @param array{credential_env_ref: ?string} $account */
    private function token(array $account): string
    {
        $prefix = $account['credential_env_ref'] ?? null;
        if ($prefix === null || $prefix === '') {
            throw new RuntimeException('No Reddit credential prefix is configured for this account.');
        }

        $clientId = $this->env("{$prefix}_CLIENT_ID");
        $clientSecret = $this->env("{$prefix}_CLIENT_SECRET");
        $username = $this->env("{$prefix}_USERNAME");
        $password = $this->env("{$prefix}_PASSWORD");

        $curl = curl_init($this->authBase . '/api/v1/access_token');
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_USERPWD => "{$clientId}:{$clientSecret}",
            CURLOPT_POSTFIELDS => http_build_query([
                'grant_type' => 'password',
                'username' => $username,
                'password' => $password,
            ]),
            CURLOPT_HTTPHEADER => ['user-agent: ' . $this->userAgent],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
        ]);
        $raw = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if ($raw === false) {
            throw new RuntimeException("Reddit authentication could not be completed: {$error}");
        }
        $decoded = json_decode((string) $raw, true);
        if ($status < 200 || $status >= 300 || !is_array($decoded) || !isset($decoded['access_token'])) {
            throw new RuntimeException("Reddit authentication failed (HTTP {$status}).");
        }

        return (string) $decoded['access_token'];
    }

    private function env(string $key): string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? '';
        if (!is_string($value) || $value === '') {
            throw new RuntimeException("Reddit credential environment variable is not set: {$key}");
        }

        return $value;
    }

    /** @param array<string, mixed>|null $body @return array<string, mixed> */
    private function request(string $method, string $url, string $bearerToken, ?array $body = null): array
    {
        $headers = ['authorization: Bearer ' . $bearerToken, 'user-agent: ' . $this->userAgent];

        $curl = curl_init($url);
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = http_build_query($body);
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($curl, $options);

        $raw = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if ($raw === false) {
            throw new RuntimeException("Reddit request could not be completed: {$error}");
        }

        $decoded = json_decode((string) $raw, true);
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException("Reddit request failed (HTTP {$status}).");
        }

        return is_array($decoded) ? $decoded : [];
    }
}
