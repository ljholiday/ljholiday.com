<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use LjHoliday\App\Agent\Artifacts\ArtifactGeneratorRegistry;
use RuntimeException;

/**
 * Calls an OpenAI Responses-compatible endpoint and requires its reply to be exactly the
 * proposal contract as JSON -- nothing else is ever trusted as an action. Same transport shape
 * as mind.elonn.com's OpenAiReasoningClient (architectural reference only, no runtime
 * dependency on it); the contract this asks for and validates is LJHoliday's own.
 */
final class OpenAiProvider implements AiProvider
{
    /** Same conservative ratio AnthropicProvider uses; see its own docblock for why. */
    private const CHARS_PER_TOKEN_ESTIMATE = 2;

    private readonly ModelPricing $pricing;

    /** @param array{api_key: string, base_url: string, model: string, max_tokens: int, timeout_seconds: int, input_price_per_million: float, cached_input_price_per_million: ?float, output_price_per_million: float, image_tokens_per_image?: int} $config */
    public function __construct(
        private readonly array $config,
        private readonly ArtifactGeneratorRegistry $artifactGenerators,
    ) {
        $this->pricing = new ModelPricing(
            (float) $config['input_price_per_million'],
            $config['cached_input_price_per_million'] !== null ? (float) $config['cached_input_price_per_million'] : null,
            (float) $config['output_price_per_million'],
        );
    }

    public function name(): string
    {
        return 'openai';
    }

    public function estimateMaxCostCents(string $prompt, array $context, array $images = [], ?array $allowedActions = null): float
    {
        $this->pricing->assertValid('OpenAI');

        // Text and images are estimated separately, deliberately: a base64 image's character
        // count has no relation to the chars-per-token ratio text is estimated with, so it is
        // never fed through that same heuristic -- it would either wildly over- or
        // under-estimate depending on image size, for no real benefit over a flat per-image
        // conservative figure.
        $estimatedInputTokens = (int) ceil(strlen($this->requestBody($prompt, $context, [], $allowedActions)) / self::CHARS_PER_TOKEN_ESTIMATE)
            + count($images) * (int) ($this->config['image_tokens_per_image'] ?? 1500);
        $maxOutputTokens = (int) $this->config['max_tokens'];

        return $this->pricing->costCents($estimatedInputTokens, 0, $maxOutputTokens);
    }

    public function propose(string $taskType, string $prompt, array $context, array $images = [], ?array $allowedActions = null): array
    {
        if ($this->config['api_key'] === '') {
            throw new RuntimeException('OpenAI is not configured: set OPENAI_API_KEY.');
        }
        $this->pricing->assertValid('OpenAI');

        $body = $this->requestBody($prompt, $context, $images, $allowedActions);

        $curl = curl_init(rtrim($this->config['base_url'], '/') . '/v1/responses');
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'content-type: application/json',
                'authorization: Bearer ' . $this->config['api_key'],
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => (int) $this->config['timeout_seconds'],
        ]);
        $callStartedAt = hrtime(true);
        $raw = curl_exec($curl);
        $durationMs = (int) ((hrtime(true) - $callStartedAt) / 1_000_000);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if ($raw === false) {
            throw new AiProviderUncertainException("OpenAI request produced no response: {$error}");
        }
        if ($status !== 200) {
            throw new RuntimeException("OpenAI request failed (HTTP {$status}).");
        }

        $response = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);

        $usage = is_array($response['usage'] ?? null) ? $response['usage'] : [];
        $inputTokens = (int) ($usage['input_tokens'] ?? 0);
        $outputTokens = (int) ($usage['output_tokens'] ?? 0);
        $cachedInputTokens = (int) ($usage['input_tokens_details']['cached_tokens'] ?? 0);
        $costCents = $this->pricing->costCents($inputTokens, $cachedInputTokens, $outputTokens);
        $model = (string) ($response['model'] ?? $this->config['model']);

        // Checked before any attempt to parse the response as a proposal: the Responses API
        // marks a reply "completed" only when generation actually finished; "incomplete" --
        // most commonly reaching max_output_tokens, named in incomplete_details.reason -- means
        // whatever text exists is a fragment cut off mid-generation, not a malformed proposal.
        // Reasoning-capable models also count their own internal reasoning tokens against the
        // same max_output_tokens budget, so this can be reached even when very little or no
        // visible text was ever produced.
        $status = (string) ($response['status'] ?? 'completed');
        if ($status !== 'completed') {
            $reason = (string) ($response['incomplete_details']['reason'] ?? $status);
            throw new AiProviderException(
                "OpenAI response was incomplete (reason: {$reason}); refusing to parse a truncated reply as a proposal.",
                $costCents,
                $model,
                $inputTokens,
                $outputTokens,
                $cachedInputTokens,
                $reason,
            );
        }

        $text = $this->outputText($response);
        if ($text === null) {
            throw new AiProviderException('OpenAI response had no text content.', $costCents, $model, $inputTokens, $outputTokens, $cachedInputTokens);
        }

        $proposal = ProposalContract::parse($text, $costCents, $model, $inputTokens, $outputTokens, $cachedInputTokens);

        return [
            'action_type' => $proposal['action_type'],
            'action_payload' => $proposal['action_payload'],
            'rationale' => $proposal['rationale'],
            'model' => $model,
            'prompt_tokens' => $inputTokens,
            'completion_tokens' => $outputTokens,
            'cached_tokens' => $cachedInputTokens,
            'cost_cents' => $costCents,
            'duration_ms' => $durationMs,
        ];
    }

    /**
     * $images present switches the user message's content from a plain string to the
     * Responses API's content-parts array shape (one input_text part plus one input_image part
     * per image) -- the plain-string shape is kept whenever there are none, exactly reproducing
     * every call this provider made before image support existed.
     *
     * @param array<string, mixed> $context
     * @param list<string> $images
     */
    private function requestBody(string $prompt, array $context, array $images, ?array $allowedActions = null): string
    {
        $text = $prompt . "\n\nContext:\n" . json_encode($context, JSON_THROW_ON_ERROR);
        $userContent = $images === []
            ? $text
            : [
                ['type' => 'input_text', 'text' => $text],
                ...array_map(static fn (string $image): array => ['type' => 'input_image', 'image_url' => $image], $images),
            ];

        return json_encode([
            'model' => $this->config['model'],
            'input' => [
                ['role' => 'system', 'content' => ProposalContract::systemPrompt($this->artifactGenerators, $allowedActions)],
                ['role' => 'user', 'content' => $userContent],
            ],
            'max_output_tokens' => $this->config['max_tokens'],
        ], JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $response */
    private function outputText(array $response): ?string
    {
        if (is_string($response['output_text'] ?? null) && trim($response['output_text']) !== '') {
            return trim($response['output_text']);
        }

        foreach ((array) ($response['output'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            foreach ((array) ($item['content'] ?? []) as $content) {
                if (is_array($content) && is_string($content['text'] ?? null) && trim($content['text']) !== '') {
                    return trim($content['text']);
                }
            }
        }

        return null;
    }
}
