<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use RuntimeException;

/**
 * A provider call that failed after a real request was sent, carrying whatever the response
 * actually revealed by the time it failed: the cost it incurred (0.0 if genuinely none), and,
 * whenever the response carried them, the real model name, token counts and the provider's own
 * reported termination reason (e.g. Anthropic's stop_reason, OpenAI's incomplete_details.reason,
 * Ollama's done_reason) -- never guessed or left to default to the reservation's placeholder
 * values when the response actually told us otherwise.
 */
final class AiProviderException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly float $incurredCostCents = 0.0,
        public readonly ?string $model = null,
        public readonly ?int $promptTokens = null,
        public readonly ?int $completionTokens = null,
        public readonly ?int $cachedTokens = null,
        public readonly ?string $terminationReason = null,
    ) {
        parent::__construct($message);
    }
}
