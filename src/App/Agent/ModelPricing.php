<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use RuntimeException;

/**
 * Input, cached input and output pricing for one tier, in USD per 1,000,000 tokens --
 * mind.elonn.com's pricing unit. LJHoliday's own accounting currency is cents, so cost here
 * is always returned in cents; the conversion (x100, /1,000,000) lives in one place rather
 * than being re-derived per provider. Cached input is billed at its own rate when one is
 * configured, falling back to the uncached input rate when it is not -- a provider that never
 * reports cached tokens (Ollama has no prompt-cache concept) simply always passes 0 here.
 */
final class ModelPricing
{
    public function __construct(
        public readonly float $inputPricePerMillion,
        public readonly ?float $cachedInputPricePerMillion,
        public readonly float $outputPricePerMillion,
    ) {
    }

    /** Fails closed: a tier that cannot compute a real cost must never be used for paid inference. */
    public function assertValid(string $providerLabel): void
    {
        if ($this->inputPricePerMillion <= 0 || $this->outputPricePerMillion <= 0) {
            throw new RuntimeException(
                "{$providerLabel} pricing is not configured: its input and output price per "
                . 'million tokens must both be positive before paid inference is enabled.',
            );
        }
    }

    public function costCents(int $inputTokens, int $cachedInputTokens, int $outputTokens): float
    {
        $cachedInputTokens = max(0, min($cachedInputTokens, $inputTokens));
        $uncachedInputTokens = $inputTokens - $cachedInputTokens;
        $cachedRate = $this->cachedInputPricePerMillion ?? $this->inputPricePerMillion;

        return round(
            $uncachedInputTokens / 1_000_000 * $this->inputPricePerMillion * 100
                + $cachedInputTokens / 1_000_000 * $cachedRate * 100
                + $outputTokens / 1_000_000 * $this->outputPricePerMillion * 100,
            4,
        );
    }

    /**
     * The legacy AI_INPUT_PRICE_CENTS_PER_1K / AI_OUTPUT_PRICE_CENTS_PER_1K unit, converted to
     * this class's USD-per-million unit, so an existing deployment's frontier pricing keeps
     * producing the exact same cost_cents it always has: cost_cents = tokens/1000 * cents_per_1k
     * must equal tokens/1_000_000 * price_per_million * 100, which holds when
     * price_per_million = cents_per_1k * 10.
     */
    public static function fromLegacyCentsPer1k(float $centsPer1k): float
    {
        return $centsPer1k * 10;
    }
}
