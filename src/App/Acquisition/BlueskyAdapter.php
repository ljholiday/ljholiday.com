<?php

declare(strict_types=1);

namespace LjHoliday\App\Acquisition;

use RuntimeException;

/**
 * Bluesky / AT Protocol. Free, self-service: an app password (console.bsky.app/settings/app-
 * passwords) is the only credential, no business review of any kind. api_base defaults to the
 * main PDS (bsky.social); a self-hosted PDS overrides it via the account's own
 * platform_base_url. api_base is itself overridable for tests/acquisition.php's loopback
 * fixture.
 *
 * external_post_id is this adapter's own compound identifier, "{atUri}::{cid}" -- AT Protocol
 * replies need both the parent record's URI and its content-addressed CID, and search/publish
 * both return them together, so carrying both through unchanged is simpler and more honest than
 * re-fetching the CID at reply time.
 */
final class BlueskyAdapter implements PlatformAdapter
{
    public function __construct(private readonly string $defaultApiBase = 'https://bsky.social')
    {
    }

    public function platformKey(): string
    {
        return 'bluesky';
    }

    public function capabilities(): array
    {
        return [
            PlatformCapability::SEARCH,
            PlatformCapability::DISCOVER,
            PlatformCapability::READ,
            PlatformCapability::PUBLISH,
            PlatformCapability::REPLY,
            PlatformCapability::VERIFY,
            PlatformCapability::METRICS,
        ];
    }

    public function verifyAccount(array $account): array
    {
        try {
            $this->session($account);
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

        $session = $this->session($account);
        $url = $this->apiBase($account) . '/xrpc/app.bsky.feed.searchPosts?' . http_build_query([
            'q' => $query,
            'limit' => max(1, min($limit, 100)),
        ]);
        $response = $this->request('GET', $url, $session['accessJwt']);

        $posts = $response['posts'] ?? [];
        if (!is_array($posts)) {
            return [];
        }

        $results = [];
        foreach ($posts as $post) {
            if (!is_array($post) || !isset($post['uri'], $post['cid'])) {
                continue;
            }
            $handle = (string) ($post['author']['handle'] ?? '');
            $record = is_array($post['record'] ?? null) ? $post['record'] : [];
            $results[] = [
                'external_post_id' => $post['uri'] . '::' . $post['cid'],
                'external_url' => $this->webUrlFor($handle, (string) $post['uri']),
                'author_handle' => $handle,
                'body' => (string) ($record['text'] ?? ''),
                'published_at' => (string) ($record['createdAt'] ?? ''),
            ];
        }

        return $results;
    }

    public function publish(array $account, string $body): array
    {
        $session = $this->session($account);
        $record = [
            '$type' => 'app.bsky.feed.post',
            'text' => $body,
            'createdAt' => gmdate('Y-m-d\TH:i:s.v\Z'),
        ];
        $response = $this->createRecord($account, $session, $record);

        return [
            'external_post_id' => $response['uri'] . '::' . $response['cid'],
            'external_url' => $this->webUrlFor($session['handle'], (string) $response['uri']),
        ];
    }

    public function reply(array $account, string $inReplyToExternalPostId, string $body): array
    {
        [$parentUri, $parentCid] = $this->splitExternalPostId($inReplyToExternalPostId);
        $session = $this->session($account);
        $parent = ['uri' => $parentUri, 'cid' => $parentCid];
        $record = [
            '$type' => 'app.bsky.feed.post',
            'text' => $body,
            'createdAt' => gmdate('Y-m-d\TH:i:s.v\Z'),
            // A top-level reply has no known thread root distinct from its parent; AT Protocol
            // requires both fields regardless, so the parent stands in as the root here.
            'reply' => ['root' => $parent, 'parent' => $parent],
        ];
        $response = $this->createRecord($account, $session, $record);

        return [
            'external_post_id' => $response['uri'] . '::' . $response['cid'],
            'external_url' => $this->webUrlFor($session['handle'], (string) $response['uri']),
        ];
    }

    /** @param array{credential_env_ref: ?string, display_handle: string} $account @param array<string, mixed> $record @return array{uri: string, cid: string} */
    private function createRecord(array $account, array $session, array $record): array
    {
        $url = $this->apiBase($account) . '/xrpc/com.atproto.repo.createRecord';
        $response = $this->request('POST', $url, $session['accessJwt'], [
            'repo' => $session['did'],
            'collection' => 'app.bsky.feed.post',
            'record' => $record,
        ]);

        if (!isset($response['uri'], $response['cid'])) {
            throw new RuntimeException('Bluesky did not return a created record uri/cid.');
        }

        return ['uri' => (string) $response['uri'], 'cid' => (string) $response['cid']];
    }

    /** @param array{credential_env_ref: ?string, display_handle: string} $account @return array{accessJwt: string, did: string, handle: string} */
    private function session(array $account): array
    {
        $credentialEnvRef = $account['credential_env_ref'] ?? null;
        if ($credentialEnvRef === null || $credentialEnvRef === '') {
            throw new RuntimeException('No Bluesky app-password credential is configured for this account.');
        }
        $appPassword = $_ENV[$credentialEnvRef] ?? $_SERVER[$credentialEnvRef] ?? '';
        if (!is_string($appPassword) || $appPassword === '') {
            throw new RuntimeException("Bluesky credential environment variable is not set: {$credentialEnvRef}");
        }

        $url = $this->apiBase($account) . '/xrpc/com.atproto.server.createSession';
        $response = $this->request('POST', $url, null, [
            'identifier' => $account['display_handle'],
            'password' => $appPassword,
        ]);

        if (!isset($response['accessJwt'], $response['did'], $response['handle'])) {
            throw new RuntimeException('Bluesky did not return a usable session.');
        }

        return [
            'accessJwt' => (string) $response['accessJwt'],
            'did' => (string) $response['did'],
            'handle' => (string) $response['handle'],
        ];
    }

    private function apiBase(array $account): string
    {
        $base = $account['platform_base_url'] ?? null;

        return is_string($base) && $base !== '' ? rtrim($base, '/') : rtrim($this->defaultApiBase, '/');
    }

    private function webUrlFor(string $handle, string $atUri): string
    {
        $rkey = substr($atUri, (int) strrpos($atUri, '/') + 1);

        return "https://bsky.app/profile/{$handle}/post/{$rkey}";
    }

    /** @return array{0: string, 1: string} */
    private function splitExternalPostId(string $externalPostId): array
    {
        $parts = explode('::', $externalPostId, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw new RuntimeException("Not a valid Bluesky external_post_id: {$externalPostId}");
        }

        return [$parts[0], $parts[1]];
    }

    /** @param array<string, mixed>|null $body @return array<string, mixed> */
    private function request(string $method, string $url, ?string $bearerToken, ?array $body = null): array
    {
        $headers = ['accept: application/json'];
        if ($bearerToken !== null) {
            $headers[] = 'authorization: Bearer ' . $bearerToken;
        }

        $curl = curl_init($url);
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
        ];
        if ($body !== null) {
            $headers[] = 'content-type: application/json';
            $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_THROW_ON_ERROR);
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($curl, $options);

        $raw = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if ($raw === false) {
            throw new RuntimeException("Bluesky request could not be completed: {$error}");
        }

        $decoded = json_decode((string) $raw, true);
        if ($status < 200 || $status >= 300) {
            $message = is_array($decoded) ? (string) ($decoded['message'] ?? $raw) : (string) $raw;
            throw new RuntimeException("Bluesky request failed (HTTP {$status}): {$message}");
        }

        return is_array($decoded) ? $decoded : [];
    }
}
