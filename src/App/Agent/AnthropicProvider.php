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

    /** @param array{ai_api_key: string, ai_api_base: string, ai_model: string, ai_max_tokens: int, ai_input_price_cents_per_1k: float, ai_output_price_cents_per_1k: float} $config */
    public function __construct(private readonly array $config)
    {
    }

    public function name(): string
    {
        return 'anthropic';
    }

    public function propose(string $taskType, string $prompt, array $context): array
    {
        if ($this->config['ai_api_key'] === '') {
            throw new RuntimeException('Anthropic is not configured: set AI_API_KEY.');
        }

        $system = 'You decide one action in response to a business task. Reply with nothing but '
            . 'a single JSON object of the exact shape {"action_type": "reply"|"note", '
            . '"action_payload": {...}, "rationale": "..."}. For "reply" the payload is '
            . '{"conversation_id": number, "body": string}. For "note" the payload is '
            . '{"summary": string}. No other action types exist. No text outside the JSON object.';

        $body = json_encode([
            'model' => $this->config['ai_model'],
            'max_tokens' => $this->config['ai_max_tokens'],
            'system' => $system,
            'messages' => [[
                'role' => 'user',
                'content' => $prompt . "\n\nContext:\n" . json_encode($context, JSON_THROW_ON_ERROR),
            ]],
        ], JSON_THROW_ON_ERROR);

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

        if ($raw === false || $status !== 200) {
            throw new RuntimeException("Anthropic request failed (HTTP {$status}): {$error}");
        }

        $response = json_decode((string) $raw, true, flags: JSON_THROW_ON_ERROR);
        $text = $response['content'][0]['text'] ?? null;
        if (!is_string($text)) {
            throw new RuntimeException('Anthropic response had no text content.');
        }

        $proposal = json_decode($text, true);
        if (!is_array($proposal)
            || !isset($proposal['action_type'], $proposal['action_payload'], $proposal['rationale'])
            || !is_string($proposal['action_type'])
            || !is_array($proposal['action_payload'])
            || !is_string($proposal['rationale'])
        ) {
            throw new RuntimeException('Anthropic reply was not a valid proposal: ' . $text);
        }

        $inputTokens = (int) ($response['usage']['input_tokens'] ?? 0);
        $outputTokens = (int) ($response['usage']['output_tokens'] ?? 0);
        $costCents = (int) round(
            $inputTokens / 1000 * $this->config['ai_input_price_cents_per_1k']
            + $outputTokens / 1000 * $this->config['ai_output_price_cents_per_1k'],
        );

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
}
