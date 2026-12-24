<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use LjHoliday\App\Agent\Artifacts\ArtifactGeneratorRegistry;
use RuntimeException;

/**
 * Calls a self-hosted Ollama chat endpoint and requires its reply to be exactly the proposal
 * contract as JSON -- nothing else is ever trusted as an action. Same transport shape as
 * mind.elonn.com's OllamaReasoningClient (architectural reference only, no runtime dependency
 * on it). Ollama has no prompt-cache concept, so cached input tokens are always zero.
 */
final class OllamaProvider implements AiProvider
{
    /** Same conservative ratio AnthropicProvider uses; see its own docblock for why. */
    private const CHARS_PER_TOKEN_ESTIMATE = 2;

    private readonly ModelPricing $pricing;

    /** @param array{base_url: string, model: string, max_tokens: int, timeout_seconds: int, input_price_per_million: float, cached_input_price_per_million: ?float, output_price_per_million: float, image_tokens_per_image?: int} $config */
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
        return 'ollama';
    }

    public function estimateMaxCostCents(string $prompt, array $context, array $images = [], ?array $allowedActions = null): float
    {
        $this->pricing->assertValid('Ollama');

        $estimatedInputTokens = (int) ceil(strlen($this->requestBody($prompt, $context, [], $allowedActions)) / self::CHARS_PER_TOKEN_ESTIMATE)
            + count($images) * (int) ($this->config['image_tokens_per_image'] ?? 1500);
        $maxOutputTokens = (int) $this->config['max_tokens'];

        return $this->pricing->costCents($estimatedInputTokens, 0, $maxOutputTokens);
    }

    public function propose(string $taskType, string $prompt, array $context, array $images = [], ?array $allowedActions = null): array
    {
        if (trim($this->config['base_url']) === '') {
            throw new RuntimeException('Ollama is not configured: set OLLAMA_URL.');
        }
        $this->pricing->assertValid('Ollama');

        $body = $this->requestBody($prompt, $context, $images, $allowedActions);

        $curl = curl_init(rtrim($this->config['base_url'], '/') . '/api/chat');
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['content-type: application/json'],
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
            throw new AiProviderUncertainException("Ollama request produced no response: {$error}");
        }
        if ($status !== 200) {
            throw new RuntimeException("Ollama request failed (HTTP {$status}).");
        }

        $response = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);

        $inputTokens = (int) ($response['prompt_eval_count'] ?? 0);
        $outputTokens = (int) ($response['eval_count'] ?? 0);
        // Ollama reports no cache concept at all: always 0, never estimated.
        $costCents = $this->pricing->costCents($inputTokens, 0, $outputTokens);
        $model = (string) $this->config['model'];

        // Checked before any attempt to parse the response as a proposal: Ollama reports
        // "stop" when generation finished normally and "length" when it was cut off at
        // num_predict (this provider's max_tokens). A version that reports neither (older
        // Ollama releases may omit done_reason) is treated as complete rather than refused, so
        // this check only ever adds a new, explicit failure mode -- it never makes a reply
        // Ollama itself never flagged as truncated fail where it did not before.
        $doneReason = $response['done_reason'] ?? null;
        if (is_string($doneReason) && $doneReason !== 'stop') {
            throw new AiProviderException(
                "Ollama response was incomplete (done_reason: {$doneReason}); refusing to parse a truncated reply as a proposal.",
                $costCents,
                $model,
                $inputTokens,
                $outputTokens,
                0,
                $doneReason,
            );
        }

        $text = $response['message']['content'] ?? null;
        if (!is_string($text)) {
            throw new AiProviderException('Ollama response had no text content.', $costCents, $model, $inputTokens, $outputTokens, 0);
        }

        $proposal = ProposalContract::parse($text, $costCents, $model, $inputTokens, $outputTokens, 0);

        return [
            'action_type' => $proposal['action_type'],
            'action_payload' => $proposal['action_payload'],
            'rationale' => $proposal['rationale'],
            'model' => $model,
            'prompt_tokens' => $inputTokens,
            'completion_tokens' => $outputTokens,
            'cached_tokens' => 0,
            'cost_cents' => $costCents,
            // Ollama's own reported compute time (prompt_eval_duration + eval_duration,
            // nanoseconds) when present -- more accurate than wall-clock, since it excludes
            // this process's own request/response transfer time; wall-clock is the fallback
            // for an older Ollama release that omits these fields.
            'duration_ms' => isset($response['prompt_eval_duration'], $response['eval_duration'])
                ? (int) round(((int) $response['prompt_eval_duration'] + (int) $response['eval_duration']) / 1_000_000)
                : $durationMs,
        ];
    }

    /**
     * Ollama's chat API takes an image as a plain base64 string (no "data:...;base64," prefix)
     * in the message's own "images" field, not as a content block -- the one shape among the
     * three providers that differs structurally rather than just in field names.
     *
     * @param array<string, mixed> $context
     * @param list<string> $images data: URIs, e.g. "data:image/jpeg;base64,...."
     */
    private function requestBody(string $prompt, array $context, array $images, ?array $allowedActions = null): string
    {
        $userMessage = ['role' => 'user', 'content' => $prompt . "\n\nContext:\n" . json_encode($context, JSON_THROW_ON_ERROR)];
        if ($images !== []) {
            $userMessage['images'] = array_map(static function (string $image): string {
                $comma = strpos($image, ',');

                return $comma === false ? $image : substr($image, $comma + 1);
            }, $images);
        }

        return json_encode([
            'model' => $this->config['model'],
            'stream' => false,
            'messages' => [
                ['role' => 'system', 'content' => ProposalContract::systemPrompt($this->artifactGenerators, $allowedActions)],
                $userMessage,
            ],
            'options' => ['num_predict' => $this->config['max_tokens']],
        ], JSON_THROW_ON_ERROR);
    }
}
