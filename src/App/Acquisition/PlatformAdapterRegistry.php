<?php

declare(strict_types=1);

namespace LjHoliday\App\Acquisition;

/**
 * Resolves a PlatformAdapter for a platform_key, the same shape as ModelRouter resolving an
 * AiProvider per reasoning tier. api_bases overrides are loopback-only, for
 * tests/acquisition.php's fixtures; every default is the platform's real documented API origin.
 */
final class PlatformAdapterRegistry
{
    /** @param array{api_bases: array<string, string>} $config the 'acquisition' config array */
    public function __construct(private readonly array $config)
    {
    }

    public function resolve(string $platformKey): PlatformAdapter
    {
        return match ($platformKey) {
            'bluesky' => new BlueskyAdapter($this->base('bluesky', 'https://bsky.social')),
            'mastodon' => new MastodonAdapter(),
            'reddit' => new RedditAdapter(
                $this->base('reddit_api', 'https://oauth.reddit.com'),
                $this->base('reddit_auth', 'https://www.reddit.com'),
            ),
            'forum' => new ForumAdapter(),
            'facebook' => new FacebookAdapter($this->base('facebook', 'https://graph.facebook.com/v21.0')),
            'instagram' => new InstagramAdapter($this->base('instagram', 'https://graph.facebook.com/v21.0')),
            'pinterest' => new PinterestAdapter($this->base('pinterest', 'https://api.pinterest.com/v5')),
            'youtube' => new YouTubeAdapter($this->base('youtube', 'https://www.googleapis.com/youtube/v3')),
            'linkedin' => new LinkedInAdapter($this->base('linkedin', 'https://api.linkedin.com/rest')),
            'x' => new XAdapter($this->base('x', 'https://api.x.com/2')),
            default => new UnavailablePlatformAdapter($platformKey, "Unknown platform_key: {$platformKey}"),
        };
    }

    /** @return list<string> every platform_key this registry can resolve to something other than UnavailablePlatformAdapter */
    public function knownPlatformKeys(): array
    {
        return ['bluesky', 'mastodon', 'reddit', 'forum', 'facebook', 'instagram', 'pinterest', 'youtube', 'linkedin', 'x'];
    }

    private function base(string $key, string $default): string
    {
        $override = $this->config['api_bases'][$key] ?? null;

        return is_string($override) && $override !== '' ? $override : $default;
    }
}
