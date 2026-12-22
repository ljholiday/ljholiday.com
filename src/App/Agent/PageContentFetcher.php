<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

/**
 * Retrieves a search result's own source page, not just the search engine's title/snippet
 * claim about it -- what a commercial decision can actually be evaluated against. A failed
 * fetch is recorded as failed, not silently treated as empty-but-fine: evidence that could not
 * be retrieved can never be cited to approve an opportunity or authorize contacting a prospect.
 *
 * A search result's url is attacker-influenceable content, not a trusted internal value, so
 * this never lets it reach internal infrastructure (SSRF): only http/https, the resolved
 * address itself must be public (no loopback/private/link-local/reserved range, IPv4 or IPv6),
 * and the connection is pinned (CURLOPT_RESOLVE) to that exact, already-checked address so a
 * DNS answer that changes between this check and the actual connection can never redirect the
 * request somewhere this check never saw. A redirect is followed manually, re-checking the new
 * destination the same way at every hop, rather than letting curl follow one unchecked.
 *
 * $allowPrivateHosts exists only for tests/agent.php and tests/e2e.php, which retrieve from a
 * loopback fixture standing in for a real source page -- never true outside a test process, and
 * bin/console preflight fails outright if PAGE_FETCHER_ALLOW_PRIVATE_HOSTS is ever set in a
 * real environment's configuration.
 */
final class PageContentFetcher
{
    private const MAX_EXCERPT_CHARS = 4000;
    private const MAX_REDIRECTS = 3;

    public function __construct(private readonly bool $allowPrivateHosts = false)
    {
    }

    /** @return array{status: 'fetched'|'failed', excerpt: ?string} */
    public function fetch(string $url): array
    {
        return $this->fetchFollowing($url, self::MAX_REDIRECTS);
    }

    /** @return array{status: 'fetched'|'failed', excerpt: ?string} */
    private function fetchFollowing(string $url, int $redirectsRemaining): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return ['status' => 'failed', 'excerpt' => null];
        }

        $ip = $this->resolveSafeIp($host);
        if ($ip === null) {
            return ['status' => 'failed', 'excerpt' => null];
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            // Redirects are followed manually (below), re-validating every hop's destination --
            // never left to curl to follow one this code never checked.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['accept: text/html,application/xhtml+xml'],
            // Pins the connection to the exact address just checked, so the request can never
            // land somewhere a DNS answer changed to after resolveSafeIp() approved this host.
            CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        $raw = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $redirectUrl = curl_getinfo($curl, CURLINFO_REDIRECT_URL);
        curl_close($curl);

        if (in_array($status, [301, 302, 303, 307, 308], true) && is_string($redirectUrl) && $redirectUrl !== '') {
            return $redirectsRemaining > 0
                ? $this->fetchFollowing($redirectUrl, $redirectsRemaining - 1)
                : ['status' => 'failed', 'excerpt' => null];
        }

        if ($raw === false || $status !== 200 || trim((string) $raw) === '') {
            return ['status' => 'failed', 'excerpt' => null];
        }

        $text = trim((string) preg_replace('/\s+/', ' ', strip_tags((string) $raw)));
        if ($text === '') {
            return ['status' => 'failed', 'excerpt' => null];
        }

        return ['status' => 'fetched', 'excerpt' => substr($text, 0, self::MAX_EXCERPT_CHARS)];
    }

    /**
     * Resolves the host to the one address this request is actually allowed to reach, or null
     * to refuse it outright. A host whose own answers include even one private/loopback/
     * link-local/reserved address is refused entirely -- never raced against which address curl
     * might happen to connect to.
     */
    private function resolveSafeIp(string $host): ?string
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $candidates = [$host];
        } else {
            $candidates = [];
            $v4 = @gethostbynamel($host);
            if (is_array($v4)) {
                $candidates = array_merge($candidates, $v4);
            }
            foreach ((@dns_get_record($host, DNS_AAAA) ?: []) as $record) {
                if (isset($record['ipv6'])) {
                    $candidates[] = $record['ipv6'];
                }
            }
        }

        if ($candidates === []) {
            return null;
        }

        if ($this->allowPrivateHosts) {
            return $candidates[0];
        }

        foreach ($candidates as $candidate) {
            if (filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return null;
            }
        }

        return $candidates[0];
    }
}
