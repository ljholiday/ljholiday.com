<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

/**
 * One call to a hosted reasoning model: propose an action for a task, never execute one.
 * Implementations are configured per task by AgentService, not hard-coded to one vendor.
 */
interface AiProvider
{
    /**
     * @param array<string, mixed> $context
     * @return array{action_type: string, action_payload: array<string, mixed>, rationale: string, model: string, prompt_tokens: int, completion_tokens: int, cached_tokens: int, cost_cents: float}
     */
    public function propose(string $taskType, string $prompt, array $context): array;

    /** A short, stable identifier for cost/usage accounting, e.g. "anthropic", "openai", "scripted". */
    public function name(): string;

    /**
     * The highest cost a call with this exact prompt and context could possibly incur, used to
     * reserve budget before the call is made. Takes the real prompt and context, not just a
     * length, because the estimate must account for the provider's own system prompt and
     * request overhead, not only what the caller supplies. Must throw rather than return a
     * value computed from missing or non-positive pricing: an unpriced provider fails closed,
     * never free.
     *
     * @param array<string, mixed> $context
     */
    public function estimateMaxCostCents(string $prompt, array $context): float;
}
