<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use RuntimeException;

/**
 * Calls Google's PageSpeed Insights (Lighthouse) API for a URL the agent names -- its own
 * public pages or a competitor's. Returns structured performance/accessibility/SEO/
 * best-practices scores, a short list of the most significant findings, and (when Lighthouse's
 * own run produced one) a real rendered screenshot as a data: URI -- one provider satisfying
 * both the structured-audit and the visual-inspection need, so no separate screenshot service
 * was introduced.
 *
 * Google's own infrastructure fetches the target URL, not this server: PageContentFetcher's
 * SSRF defenses (this server never connecting to an attacker-chosen address) do not apply here,
 * because this server only ever connects to its own fixed, trusted api_base. api_base is
 * overridable so tests run against a loopback fixture instead of the real API.
 */
final class WebsiteInspector
{
    private const MAX_ISSUES = 8;

    /** @param array{api_key: string, api_base: string} $config */
    public function __construct(private readonly array $config)
    {
    }

    /** @return array{status: 'fetched'|'failed', scores: ?array<string, int>, issues: ?list<string>, screenshot_data_uri: ?string} */
    public function inspect(string $url): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || (string) ($parts['host'] ?? '') === '') {
            throw new RuntimeException("Not a valid http(s) URL to inspect: {$url}");
        }

        $query = [
            'url' => $url,
            'strategy' => 'mobile',
            'category' => ['performance', 'accessibility', 'seo', 'best-practices'],
        ];
        if ($this->config['api_key'] !== '') {
            $query['key'] = $this->config['api_key'];
        }

        $requestUrl = rtrim($this->config['api_base'], '/') . '/pagespeedonline/v5/runPagespeed?' . http_build_query($query);

        $curl = curl_init($requestUrl);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            // A real Lighthouse run commonly takes 15-30s server-side; generous but bounded.
            CURLOPT_TIMEOUT => 45,
        ]);
        $raw = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if ($raw === false || $status !== 200) {
            return ['status' => 'failed', 'scores' => null, 'issues' => null, 'screenshot_data_uri' => null];
        }

        $response = json_decode((string) $raw, true);
        if (!is_array($response)) {
            return ['status' => 'failed', 'scores' => null, 'issues' => null, 'screenshot_data_uri' => null];
        }

        $categories = (array) ($response['lighthouseResult']['categories'] ?? []);
        $scores = [];
        foreach ($categories as $key => $category) {
            if (is_array($category) && is_numeric($category['score'] ?? null)) {
                $scores[(string) $key] = (int) round(((float) $category['score']) * 100);
            }
        }
        if ($scores === []) {
            return ['status' => 'failed', 'scores' => null, 'issues' => null, 'screenshot_data_uri' => null];
        }

        $audits = (array) ($response['lighthouseResult']['audits'] ?? []);
        $issues = [];
        foreach ($audits as $key => $audit) {
            if ($key === 'final-screenshot' || !is_array($audit)) {
                continue;
            }
            $score = $audit['score'] ?? null;
            $title = (string) ($audit['title'] ?? '');
            // Only an audit Lighthouse actually scored and marked as failing (not merely
            // "not applicable", which reports score: null) is a real, actionable finding.
            if (is_numeric($score) && (float) $score < 0.9 && $title !== '') {
                $issues[] = $title;
                if (count($issues) >= self::MAX_ISSUES) {
                    break;
                }
            }
        }

        $screenshotDataUri = $audits['final-screenshot']['details']['data'] ?? null;

        return [
            'status' => 'fetched',
            'scores' => $scores,
            'issues' => $issues,
            'screenshot_data_uri' => is_string($screenshotDataUri) && $screenshotDataUri !== '' ? $screenshotDataUri : null,
        ];
    }
}
