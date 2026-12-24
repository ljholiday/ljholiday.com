<?php

declare(strict_types=1);

namespace LjHoliday\App\Admin;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Converts a stored UTC datetime string to the owner's chosen display timezone for the admin
 * dashboard only -- storage, every ledger entry and every other part of the application stay
 * UTC regardless. Always labels the result with the zone's own abbreviation (PST, EDT, UTC...)
 * so a rendered time is never ambiguous about which clock it is on.
 */
final class AdminLocalTime
{
    public static function format(?string $utcDatetime, string $ownerTimezone): string
    {
        if ($utcDatetime === null || trim($utcDatetime) === '') {
            return '-';
        }

        $date = new DateTimeImmutable($utcDatetime, new DateTimeZone('UTC'));
        $date = $date->setTimezone(new DateTimeZone($ownerTimezone));

        return $date->format('M j, Y g:i A T');
    }
}
