<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use RuntimeException;

/**
 * Calls Brave's documented Web Search API (GET /res/v1/web/search, X-Subscription-Token
 * header). One implementation of SearchProvider among possible others -- nothing upstream of
 * this class names Brave. api_base is overridable so tests run against a loopback fixture
 * instead of the real API.
 */
final class BraveSearchProvider implements SearchProvider
{
    /** @param array{search_api_key: string, search_api_base: string} $config */
    public function __construct(private readonly array $config)
    {
    }

    public function name(): string
    {
        return 'brave';
    }

    public function search(string $query, int $limit = 5): array
    {
        if ($this->config['search_api_key'] === '') {
            throw new RuntimeException('Brave Search is not configured: set SEARCH_API_KEY.');
        }
        if (trim($query) === '') {
            throw new RuntimeException('A search query cannot be empty.');
        }

        $url = rtrim($this->config['search_api_base'], '/') . '/res/v1/web/search?' . http_build_query([
            'q' => $query,
            'count' => max(1, min($limit, 20)),
        ]);

        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_HTTPHEADER => [
                'accept: application/json',
                'x-subscription-token: ' . $this->config['search_api_key'],
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
        ]);
        $raw = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if ($raw === false) {
            throw new RuntimeException("Brave Search request could not be completed: {$error}");
        }
        if ($status !== 200) {
            throw new RuntimeException("Brave Search request failed (HTTP {$status}).");
        }

        $response = json_decode((string) $raw, true, flags: JSON_THROW_ON_ERROR);
        $results = $response['web']['results'] ?? [];
        if (!is_array($results)) {
            throw new RuntimeException('Brave Search response had no usable results.');
        }

        $parsed = [];
        foreach ($results as $result) {
            if (!is_array($result) || !isset($result['title'], $result['url'])) {
                continue;
            }
            $parsed[] = [
                'title' => (string) $result['title'],
                'url' => (string) $result['url'],
                'snippet' => (string) ($result['description'] ?? ''),
            ];
            if (count($parsed) >= $limit) {
                break;
            }
        }

        return $parsed;
    }
}
