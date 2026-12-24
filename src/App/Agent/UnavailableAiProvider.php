<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use RuntimeException;

/**
 * Used when ModelRouter cannot resolve a configured provider for a tier, nor fall back to the
 * frontier tier. Fails closed with a clear dependency error -- both methods throw, so
 * AgentService never reserves budget for a call this can't actually make, and never silently
 * treats it as free.
 */
final class UnavailableAiProvider implements AiProvider
{
    public function name(): string
    {
        return 'unavailable';
    }

    public function estimateMaxCostCents(string $prompt, array $context, array $images = [], ?array $allowedActions = null): float
    {
        throw new RuntimeException('No reasoning provider is configured for this tier.');
    }

    public function propose(string $taskType, string $prompt, array $context, array $images = [], ?array $allowedActions = null): array
    {
        throw new RuntimeException('No reasoning provider is configured for this tier.');
    }
}
