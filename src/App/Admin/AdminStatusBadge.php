<?php

declare(strict_types=1);

namespace LjHoliday\App\Admin;

/**
 * Maps a real status string, from whichever table it came from, to one of a fixed, small set of
 * meaning-bearing colors for the admin dashboard -- never a status-specific color of its own, so
 * a new status value added anywhere always renders as a sensible default (neutral) rather than
 * being silently uncolored or requiring this list to be kept in step with every table's own enum.
 */
final class AdminStatusBadge
{
    private const GOOD = ['active', 'executed', 'done', 'published', 'paid', 'fetched', 'operating', 'yes'];
    private const BAD = ['blocked', 'failed', 'rejected', 'suspended', 'disqualified', 'no'];
    private const WARN = ['uncertain', 'pending', 'running', 'draft', 'discovered'];

    /** The CSS modifier class (without the leading dot) this status should render with. */
    public static function cssClass(string $status): string
    {
        $status = strtolower($status);

        return match (true) {
            in_array($status, self::GOOD, true) => 'is-good',
            in_array($status, self::BAD, true) => 'is-bad',
            in_array($status, self::WARN, true) => 'is-warn',
            default => 'is-neutral',
        };
    }
}
