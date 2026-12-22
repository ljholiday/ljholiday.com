<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use RuntimeException;

/**
 * Calls the Anthropic Messages API and requires its reply to be exactly the proposal
 * contract as JSON -- nothing else is ever trusted as an action. api_base is overridable so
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

    /** @param array{ai_api_key: string, ai_api_base: string, ai_model: string, ai_max_tokens: int, ai_input_price_cents_per_1k: float, ai_output_price_cents_per_1k: float} $config */
    public function __construct(private readonly array $config)
    {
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
     * completion tokens than max_tokens.
     */
    public function estimateMaxCostCents(string $prompt, array $context): float
    {
        $this->assertValidPricing();

        $estimatedInputTokens = (int) ceil(strlen($this->requestBody($prompt, $context)) / self::CHARS_PER_TOKEN_ESTIMATE);
        $maxOutputTokens = (int) $this->config['ai_max_tokens'];

        return $estimatedInputTokens / 1000 * $this->config['ai_input_price_cents_per_1k']
            + $maxOutputTokens / 1000 * $this->config['ai_output_price_cents_per_1k'];
    }

    public function propose(string $taskType, string $prompt, array $context): array
    {
        if ($this->config['ai_api_key'] === '') {
            throw new RuntimeException('Anthropic is not configured: set AI_API_KEY.');
        }
        $this->assertValidPricing();

        $body = $this->requestBody($prompt, $context);

        $curl = curl_init(rtrim($this->config['ai_api_base'], '/') . '/v1/messages');
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'content-type: application/json',
                'x-api-key: ' . $this->config['ai_api_key'],
                'anthropic-version: ' . self::API_VERSION,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
        ]);
        $raw = curl_exec($curl);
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
        $costCents = round(
            $inputTokens / 1000 * $this->config['ai_input_price_cents_per_1k']
            + $outputTokens / 1000 * $this->config['ai_output_price_cents_per_1k'],
            4,
        );

        $text = $response['content'][0]['text'] ?? null;
        if (!is_string($text)) {
            throw new AiProviderException('Anthropic response had no text content.', $costCents);
        }

        $proposal = json_decode($text, true);
        if (!is_array($proposal)
            || !isset($proposal['action_type'], $proposal['action_payload'], $proposal['rationale'])
            || !is_string($proposal['action_type'])
            || !is_array($proposal['action_payload'])
            || !is_string($proposal['rationale'])
        ) {
            throw new AiProviderException('Anthropic reply was not a valid proposal: ' . $text, $costCents);
        }

        return [
            'action_type' => $proposal['action_type'],
            'action_payload' => $proposal['action_payload'],
            'rationale' => $proposal['rationale'],
            'model' => (string) ($response['model'] ?? $this->config['ai_model']),
            'prompt_tokens' => $inputTokens,
            'completion_tokens' => $outputTokens,
            'cost_cents' => $costCents,
        ];
    }

    /**
     * The exact request body propose() sends, built here once so estimateMaxCostCents() can
     * measure the real thing rather than approximate its shape with a separate guessed
     * overhead constant.
     *
     * @param array<string, mixed> $context
     */
    private function requestBody(string $prompt, array $context): string
    {
        return json_encode([
            'model' => $this->config['ai_model'],
            'max_tokens' => $this->config['ai_max_tokens'],
            'system' => $this->systemPrompt(),
            'messages' => [[
                'role' => 'user',
                'content' => $prompt . "\n\nContext:\n" . json_encode($context, JSON_THROW_ON_ERROR),
            ]],
        ], JSON_THROW_ON_ERROR);
    }

    /** Shared between propose() and estimateMaxCostCents() so the estimate always reflects the real request this provider actually sends. */
    private function systemPrompt(): string
    {
        return 'You decide one action in response to a business task. Reply with nothing but '
            . 'a single JSON object of the exact shape {"action_type": "...", "action_payload": {...}, '
            . '"rationale": "..."}. action_type must be exactly one of: note, reply, outreach, '
            . 'set_objective, propose_opportunity, evaluate_opportunity, research_market, '
            . 'discover_prospect, qualify_prospect, create_product, update_product_price, '
            . 'publish_product, retire_product. Payload shapes: '
            . 'note {"summary": string}; '
            . 'reply {"body": string} (the recipient is fixed by the task that authorized this call, '
            . 'not by you -- do not include conversation_id); '
            . 'outreach {"subject": string, "body": string} (the recipient is likewise fixed by the '
            . 'task, not by you -- do not include prospect_id, to_email or identity); '
            . 'set_objective {"objective_id": number|null, "description": string, '
            . '"status": "active"|"completed"|"blocked", "priority": number}; '
            . 'propose_opportunity {"objective_id": number|null, "description": string}; '
            . 'evaluate_opportunity {"opportunity_id": number, "score": number (0-100), '
            . '"rationale": string, "status": "approved"|"rejected", "evidence_ids": number[]} '
            . '-- evidence_ids is required to approve (must name research_evidence already on '
            . 'file, from the same objective, whose source page was actually fetched); omit it '
            . 'to reject; '
            . 'research_market {"query": string, "objective_id": number|null} -- runs a real web '
            . 'search, retrieves each result\'s own source page, and persists both as evidence; '
            . 'use this before proposing or evaluating an opportunity that depends on '
            . 'real-world demand; refused unless research is separately enabled; '
            . 'discover_prospect {"opportunity_id": number, "research_evidence_id": number, '
            . '"email": string, "channel": string, "rationale": string} -- opportunity_id must '
            . 'name an approved opportunity (the permitted purpose) and research_evidence_id '
            . 'must name fetched evidence from the same objective whose own retrieved content '
            . 'actually invites contact; discovery is refused otherwise, regardless of the '
            . 'rationale given; '
            . 'qualify_prospect {"prospect_id": number, "rationale": string}; '
            . 'create_product {"opportunity_id": number, "slug": string, "name": string, '
            . '"product_type": "page"|"redirect"|"digital", "metadata": {...}, '
            . '"content": string (required for a digital product: the deliverable\'s actual '
            . 'text, 200-20000 characters -- you are generating the real thing a buyer '
            . 'receives, not a placeholder)}; '
            . 'update_product_price {"slug": string, "amount_cents": number, "currency": string} '
            . '-- for a digital product this also provisions its real Stripe price, in test '
            . 'mode until live provisioning is separately authorized; '
            . 'publish_product {"slug": string} -- refused unless publication is separately '
            . 'enabled; retire_product {"slug": string}. '
            . 'No other action types exist. No text outside the JSON object.';
    }

    /** Fails closed: a provider that cannot compute a real cost must never be used for paid inference. */
    private function assertValidPricing(): void
    {
        if ($this->config['ai_input_price_cents_per_1k'] <= 0 || $this->config['ai_output_price_cents_per_1k'] <= 0) {
            throw new RuntimeException(
                'Anthropic pricing is not configured: AI_INPUT_PRICE_CENTS_PER_1K and '
                . 'AI_OUTPUT_PRICE_CENTS_PER_1K must both be positive before paid inference is enabled.',
            );
        }
    }
}
