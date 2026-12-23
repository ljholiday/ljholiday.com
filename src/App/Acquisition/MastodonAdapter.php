<?php

declare(strict_types=1);

namespace LjHoliday\App\Acquisition;

use RuntimeException;

/**
 * Mastodon. Free, self-service: a user-authorized access token from the account's own
 * instance, no business review of any kind. Federated -- there is no single API origin, so
 * $account['platform_base_url'] (the instance's own origin, e.g. https://mastodon.social) is
 * required; this adapter never guesses one.
 */
final class MastodonAdapter implements PlatformAdapter
{
    public function platformKey(): string
    {
        return 'mastodon';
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
            $this->request('GET', $this->apiBase($account) . '/api/v1/accounts/verify_credentials', $this->token($account));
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

        $url = $this->apiBase($account) . '/api/v2/search?' . http_build_query([
            'q' => $query,
            'type' => 'statuses',
            'resolve' => 'false',
            'limit' => max(1, min($limit, 40)),
        ]);
        $response = $this->request('GET', $url, $this->token($account));

        $statuses = $response['statuses'] ?? [];
        if (!is_array($statuses)) {
            return [];
        }

        $results = [];
        foreach ($statuses as $status) {
            if (!is_array($status) || !isset($status['id'], $status['url'])) {
                continue;
            }
            $results[] = [
                'external_post_id' => (string) $status['id'],
                'external_url' => (string) $status['url'],
                'author_handle' => (string) ($status['account']['acct'] ?? ''),
                'body' => trim(html_entity_decode(strip_tags((string) ($status['content'] ?? '')))),
                'published_at' => (string) ($status['created_at'] ?? ''),
            ];
        }

        return $results;
    }

    public function publish(array $account, string $body): array
    {
        $response = $this->request('POST', $this->apiBase($account) . '/api/v1/statuses', $this->token($account), [
            'status' => $body,
        ]);

        return $this->publishResult($response);
    }

    public function reply(array $account, string $inReplyToExternalPostId, string $body): array
    {
        $response = $this->request('POST', $this->apiBase($account) . '/api/v1/statuses', $this->token($account), [
            'status' => $body,
            'in_reply_to_id' => $inReplyToExternalPostId,
        ]);

        return $this->publishResult($response);
    }

    /** @return array{external_post_id: string, external_url: string} */
    private function publishResult(array $response): array
    {
        if (!isset($response['id'], $response['url'])) {
            throw new RuntimeException('Mastodon did not return a created status id/url.');
        }

        return ['external_post_id' => (string) $response['id'], 'external_url' => (string) $response['url']];
    }

    private function token(array $account): string
    {
        $credentialEnvRef = $account['credential_env_ref'] ?? null;
        if ($credentialEnvRef === null || $credentialEnvRef === '') {
            throw new RuntimeException('No Mastodon access-token credential is configured for this account.');
        }
        $token = $_ENV[$credentialEnvRef] ?? $_SERVER[$credentialEnvRef] ?? '';
        if (!is_string($token) || $token === '') {
            throw new RuntimeException("Mastodon credential environment variable is not set: {$credentialEnvRef}");
        }

        return $token;
    }

    private function apiBase(array $account): string
    {
        $base = $account['platform_base_url'] ?? null;
        if (!is_string($base) || $base === '') {
            throw new RuntimeException('This Mastodon account has no platform_base_url (instance origin) configured.');
        }

        return rtrim($base, '/');
    }

    /** @param array<string, mixed>|null $body @return array<string, mixed> */
    private function request(string $method, string $url, string $bearerToken, ?array $body = null): array
    {
        $headers = ['accept: application/json', 'authorization: Bearer ' . $bearerToken];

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
            throw new RuntimeException("Mastodon request could not be completed: {$error}");
        }

        $decoded = json_decode((string) $raw, true);
        if ($status < 200 || $status >= 300) {
            $message = is_array($decoded) ? (string) ($decoded['error'] ?? $raw) : (string) $raw;
            throw new RuntimeException("Mastodon request failed (HTTP {$status}): {$message}");
        }

        return is_array($decoded) ? $decoded : [];
    }
}
