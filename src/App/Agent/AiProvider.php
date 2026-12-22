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
     * @return array{action_type: string, action_payload: array<string, mixed>, rationale: string, model: string, prompt_tokens: int, completion_tokens: int, cost_cents: int}
     */
    public function propose(string $taskType, string $prompt, array $context): array;

    /** A short, stable identifier for cost/usage accounting, e.g. "anthropic", "openai", "scripted". */
    public function name(): string;
}
