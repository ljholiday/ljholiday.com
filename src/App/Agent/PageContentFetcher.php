<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

/**
 * Retrieves a search result's own source page, not just the search engine's title/snippet
 * claim about it -- what a commercial decision can actually be evaluated against. A failed
 * fetch is recorded as failed, not silently treated as empty-but-fine: evidence that could not
 * be retrieved can never be cited to approve an opportunity or authorize contacting a prospect.
 */
final class PageContentFetcher
{
    private const MAX_EXCERPT_CHARS = 4000;

    /** @return array{status: 'fetched'|'failed', excerpt: ?string} */
    public function fetch(string $url): array
    {
        if (!preg_match('#^https?://#i', $url)) {
            return ['status' => 'failed', 'excerpt' => null];
        }

        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['accept: text/html,application/xhtml+xml'],
        ]);
        $raw = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if ($raw === false || $status !== 200 || trim((string) $raw) === '') {
            return ['status' => 'failed', 'excerpt' => null];
        }

        $text = trim((string) preg_replace('/\s+/', ' ', strip_tags((string) $raw)));
        if ($text === '') {
            return ['status' => 'failed', 'excerpt' => null];
        }

        return ['status' => 'fetched', 'excerpt' => substr($text, 0, self::MAX_EXCERPT_CHARS)];
    }
}
