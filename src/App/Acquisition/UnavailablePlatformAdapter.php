<?php

declare(strict_types=1);

namespace LjHoliday\App\Acquisition;

use RuntimeException;

/**
 * Used when PlatformAdapterRegistry cannot resolve a configured adapter for a platform_key, or
 * when a resolved adapter's own required credential is not configured. Fails closed with a
 * clear dependency error on every method -- mirrors UnavailableAiProvider exactly, so a missing
 * platform integration can never be silently treated as operational.
 */
final class UnavailablePlatformAdapter implements PlatformAdapter
{
    public function __construct(private readonly string $platformKey, private readonly string $reason)
    {
    }

    public function platformKey(): string
    {
        return $this->platformKey;
    }

    public function capabilities(): array
    {
        return [];
    }

    public function verifyAccount(array $account): array
    {
        return ['verified' => false, 'error' => $this->reason];
    }

    public function search(array $account, string $query, int $limit = 20): array
    {
        throw new RuntimeException($this->reason);
    }

    public function publish(array $account, string $body): array
    {
        throw new RuntimeException($this->reason);
    }

    public function reply(array $account, string $inReplyToExternalPostId, string $body): array
    {
        throw new RuntimeException($this->reason);
    }
}
