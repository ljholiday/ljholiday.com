<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

/**
 * Single-segment paths the framework, public assets or future system routes already own --
 * shared by ProductRepository and SiteRepository so a product slug and a site slug can never
 * silently drift onto two different reserved lists that happen to disagree.
 */
final class ReservedSlugs
{
    public const ALL = [
        '', 'admin', 'api', 'assets', 'buy', 'console', 'cron', 'favicon.ico',
        'hello', 'orders', 'private', 'public', 'robots.txt', 'sitemap.xml',
        'storage', 'stripe', 'vendor', 'website',
    ];
}
