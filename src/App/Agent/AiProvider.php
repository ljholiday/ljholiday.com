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
     * $images is a list of data: URIs (e.g. a website screenshot) attached alongside the text
     * prompt, for a provider/model that accepts image input -- empty for an ordinary call.
     * $allowedActions restricts ProposalContract::systemPrompt()'s own action catalog to this
     * subset (a functional-area handler's own allowed actions); null enumerates every action.
     *
     * @param array<string, mixed> $context
     * @param list<string> $images
     * @param array<int, string>|null $allowedActions
     * duration_ms is the real compute time this call took -- Issue #81's "measure effort
     * independently of expenditure" -- never the full elapsed time of indirect transports
     * that include queueing or network overhead the provider itself can separate out (a
     * registry-backed provider reports only the actual inference time, not its own polling).
     *
     * @return array{action_type: string, action_payload: array<string, mixed>, rationale: string, model: string, prompt_tokens: int, completion_tokens: int, cached_tokens: int, cost_cents: float, duration_ms: int}
     */
    public function propose(string $taskType, string $prompt, array $context, array $images = [], ?array $allowedActions = null): array;

    /** A short, stable identifier for cost/usage accounting, e.g. "anthropic", "openai", "scripted". */
    public function name(): string;

    /**
     * The highest cost a call with this exact prompt, context and images could possibly incur,
     * used to reserve budget before the call is made. Takes the real prompt and context, not
     * just a length, because the estimate must account for the provider's own system prompt and
     * request overhead, not only what the caller supplies. An image's own contribution is a
     * separate, conservative per-image token estimate (see ModelPricing/config
     * model.image_tokens_per_image) -- the real, settled cost always comes from the provider's
     * own reported usage, never from this estimate. Must throw rather than return a value
     * computed from missing or non-positive pricing: an unpriced provider fails closed, never
     * free. $allowedActions narrows the same system prompt propose() will actually send, so a
     * restricted call is never over-estimated against the unrestricted catalog.
     *
     * @param array<string, mixed> $context
     * @param list<string> $images
     * @param array<int, string>|null $allowedActions
     */
    public function estimateMaxCostCents(string $prompt, array $context, array $images = [], ?array $allowedActions = null): float;
}
