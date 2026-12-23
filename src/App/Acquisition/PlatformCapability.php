<?php

declare(strict_types=1);

namespace LjHoliday\App\Acquisition;

/** The fixed set of capabilities a PlatformAdapter may declare. An adapter declares only what the platform and the specific authorized account actually support -- never a capability it cannot really perform. */
final class PlatformCapability
{
    public const SEARCH = 'search';
    public const DISCOVER = 'discover';
    public const READ = 'read';
    public const PUBLISH = 'publish';
    public const REPLY = 'reply';
    public const MEDIA = 'media';
    public const NOTIFICATIONS = 'notifications';
    public const METRICS = 'metrics';
    public const VERIFY = 'verify';
    public const EDIT = 'edit';
    public const DELETE = 'delete';

    public const ALL = [
        self::SEARCH,
        self::DISCOVER,
        self::READ,
        self::PUBLISH,
        self::REPLY,
        self::MEDIA,
        self::NOTIFICATIONS,
        self::METRICS,
        self::VERIFY,
        self::EDIT,
        self::DELETE,
    ];
}
