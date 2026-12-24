<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use LjHoliday\App\Agent\Artifacts\ArtifactGeneratorRegistry;
use RuntimeException;

/**
 * Calls the Anthropic Messages API and requires its reply to be exactly the proposal
 * contract as JSON -- nothing else is ever trusted as an action. base_url is overridable so
 * tests run against a loopback fixture instead of the real API.
 */
final class AnthropicProvider implements AiProvider
{
    private const API_VERSION = '2023-06-01';

    /**
     * Deliberately conservative chars-per-token ratio. English prose averages closer to 4
     * chars/token, but this provider's own request content is heavily JSON (punctuation-dense
     * context payloads), which tokenizes far less efficiently than prose -- often closer to
     * 1-2 chars/token for structural characters. 3 is not a safe upper bound for that content;
     * 2 is chosen so the token estimate this produces is still higher, not lower, than what a
     * real punctuation-heavy prompt will actually cost.
     */
    private const CHARS_PER_TOKEN_ESTIMATE = 2;

    private readonly ModelPricing $pricing;

    /** @param array{api_key: string, base_url: string, model: string, max_tokens: int, input_price_per_million: float, cached_input_price_per_million: ?float, output_price_per_million: float, image_tokens_per_image?: int} $config */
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
        return 'anthropic';
    }

    /**
     * The worst-case cost this exact call could possibly incur, for reserving budget before
     * the call is made. Measures the literal byte length of the exact request body propose()
     * would send -- system prompt, envelope field names, JSON-escaping of the prompt and
     * context -- rather than estimating the envelope's overhead with a separate guessed
     * constant, so nothing about the real request this provider sends is left unaccounted for.
     * The output side is a true hard cap, not an estimate: Anthropic will never return more
     * completion tokens than max_tokens. Worst case assumes nothing is served from cache.
     */
    public function estimateMaxCostCents(string $prompt, array $context, array $images = [], ?array $allowedActions = null): float
    {
        $this->pricing->assertValid('Anthropic');

        $estimatedInputTokens = (int) ceil(strlen($this->requestBody($prompt, $context, [], $allowedActions)) / self::CHARS_PER_TOKEN_ESTIMATE)
            + count($images) * (int) ($this->config['image_tokens_per_image'] ?? 1500);
        $maxOutputTokens = (int) $this->config['max_tokens'];

        return $this->pricing->costCents($estimatedInputTokens, 0, $maxOutputTokens);
    }

    public function propose(string $taskType, string $prompt, array $context, array $images = [], ?array $allowedActions = null): array
    {
        if ($this->config['api_key'] === '') {
            throw new RuntimeException('Anthropic is not configured: set ANTHROPIC_API_KEY.');
        }
        $this->pricing->assertValid('Anthropic');

        $body = $this->requestBody($prompt, $context, $images, $allowedActions);

        $curl = curl_init(rtrim($this->config['base_url'], '/') . '/v1/messages');
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'content-type: application/json',
                'x-api-key: ' . $this->config['api_key'],
                'anthropic-version: ' . self::API_VERSION,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
        ]);
        $callStartedAt = hrtime(true);
        $raw = curl_exec($curl);
        $durationMs = (int) ((hrtime(true) - $callStartedAt) / 1_000_000);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        // No HTTP response reached us at all: whether Anthropic ever received and billed this
        // request is genuinely unknown, not zero. This is the one failure mode that must never
        // be settled to a guessed cost.
        if ($raw === false) {
            throw new AiProviderUncertainException("Anthropic request produced no response: {$error}");
        }
        if ($status !== 200) {
            // A real response came back, just not a successful one; Anthropic does not charge
            // for a rejected request, so the cost here is definitely zero, not uncertain.
            throw new RuntimeException("Anthropic request failed (HTTP {$status}).");
        }

        $response = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);

        // Usage, hence real cost, is known as soon as Anthropic answers -- computed before the
        // proposal shape is even checked, so a malformed reply's genuine charge is never lost.
        $inputTokens = (int) ($response['usage']['input_tokens'] ?? 0);
        $outputTokens = (int) ($response['usage']['output_tokens'] ?? 0);
        // Always 0 unless a request uses Anthropic's prompt-cache blocks, which this provider
        // does not send; extracted anyway so a cached-input price, if configured, is honored
        // the moment this provider ever does.
        $cachedInputTokens = (int) ($response['usage']['cache_read_input_tokens'] ?? 0);
        $costCents = $this->pricing->costCents($inputTokens, $cachedInputTokens, $outputTokens);
        $model = (string) ($response['model'] ?? $this->config['model']);

        // Checked before any attempt to parse the response as a proposal: "end_turn" and
        // "stop_sequence" are the only reasons a reply to this (tool-free) request shape is
        // ever genuinely complete. "max_tokens" means the response was cut off mid-generation
        // -- whatever text exists is a fragment, not a malformed proposal, and attempting to
        // parse it as one would misreport a token-budget problem as a content problem.
        $stopReason = (string) ($response['stop_reason'] ?? '');
        if (!in_array($stopReason, ['end_turn', 'stop_sequence'], true)) {
            throw new AiProviderException(
                "Anthropic response was incomplete (stop_reason: {$stopReason}); refusing to parse a truncated reply as a proposal.",
                $costCents,
                $model,
                $inputTokens,
                $outputTokens,
                $cachedInputTokens,
                $stopReason,
            );
        }

        $text = $response['content'][0]['text'] ?? null;
        if (!is_string($text)) {
            throw new AiProviderException('Anthropic response had no text content.', $costCents, $model, $inputTokens, $outputTokens, $cachedInputTokens, $stopReason);
        }

        $proposal = ProposalContract::parse($text, $costCents, $model, $inputTokens, $outputTokens, $cachedInputTokens, $stopReason);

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
     * The exact request body propose() sends, built here once so estimateMaxCostCents() can
     * measure the real thing rather than approximate its shape with a separate guessed
     * overhead constant. $images present switches the user message's content from a plain
     * string to the Messages API's content-blocks array shape (one text block plus one base64
     * image block per image) -- the plain-string shape is kept whenever there are none, exactly
     * reproducing every call this provider made before image support existed.
     *
     * @param array<string, mixed> $context
     * @param list<string> $images data: URIs, e.g. "data:image/jpeg;base64,...."
     */
    private function requestBody(string $prompt, array $context, array $images, ?array $allowedActions = null): string
    {
        $text = $prompt . "\n\nContext:\n" . json_encode($context, JSON_THROW_ON_ERROR);
        $userContent = $images === []
            ? $text
            : [
                ['type' => 'text', 'text' => $text],
                ...array_map(fn (string $image): array => $this->imageBlock($image), $images),
            ];

        return json_encode([
            'model' => $this->config['model'],
            'max_tokens' => $this->config['max_tokens'],
            'system' => ProposalContract::systemPrompt($this->artifactGenerators, $allowedActions),
            'messages' => [[
                'role' => 'user',
                'content' => $userContent,
            ]],
        ], JSON_THROW_ON_ERROR);
    }

    /** Parses a "data:<media_type>;base64,<data>" URI into Anthropic's base64 image content block shape. */
    private function imageBlock(string $dataUri): array
    {
        if (!preg_match('#^data:([^;]+);base64,(.+)$#s', $dataUri, $matches)) {
            throw new RuntimeException('Image must be a base64 data: URI.');
        }

        return [
            'type' => 'image',
            'source' => ['type' => 'base64', 'media_type' => $matches[1], 'data' => $matches[2]],
        ];
    }
}
