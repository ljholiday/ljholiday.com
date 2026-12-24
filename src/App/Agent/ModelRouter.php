<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use LjHoliday\App\Agent\Artifacts\ArtifactGeneratorRegistry;

/**
 * Resolves an AiProvider for a requested tier, from the 'model' config section. A tier is
 * used only when it is enabled and has a model name configured; otherwise the request falls
 * back to the frontier tier, and if that too cannot resolve, to the fail-closed
 * UnavailableAiProvider. Architectural reference: mind.elonn.com's ModelRouter (no runtime
 * dependency on it -- this is an independent implementation of the same pattern).
 *
 * Fallback only ever changes which AiProvider instance AgentService goes on to use; it never
 * skips AgentService's own estimate-then-reserve-then-call sequence, and UnavailableAiProvider
 * throws from estimateMaxCostCents() itself, before any budget would be reserved. Falling back
 * can therefore never spend what a properly configured tier would not also have been allowed to.
 */
final class ModelRouter
{
    /** @param array<string, mixed> $config the 'model' config array */
    public function __construct(
        private readonly array $config,
        private readonly ArtifactGeneratorRegistry $artifactGenerators,
    ) {
    }

    public function clientFor(ModelTier $tier): AiProvider
    {
        return $this->tierProvider($tier)
            ?? ($tier === ModelTier::Frontier ? null : $this->tierProvider(ModelTier::Frontier))
            ?? new UnavailableAiProvider();
    }

    /**
     * Whether $tier itself resolves to a real provider, with no fallback to frontier --
     * distinct from clientFor(), which a caller that must never let a bulk/cheap workload
     * silently re-price itself at frontier rates (Phase 13's discovery triage) checks first,
     * skipping the work entirely rather than ever letting it ride clientFor()'s own fallback.
     */
    public function isDirectlyConfigured(ModelTier $tier): bool
    {
        return $this->tierProvider($tier) !== null;
    }

    private function tierProvider(ModelTier $tier): ?AiProvider
    {
        $tierConfig = (array) ($this->config['tiers'][$tier->key()] ?? []);
        if (!($tierConfig['enabled'] ?? false)) {
            return null;
        }

        $name = trim((string) ($tierConfig['name'] ?? ''));
        if ($name === '') {
            return null;
        }

        $timeout = (int) ($this->config['timeout_seconds'] ?? 30);
        $maxTokens = (int) ($this->config['output_tokens'] ?? 8192);
        $imageTokens = (int) ($this->config['image_tokens_per_image'] ?? 1500);
        $inputPrice = $tierConfig['input_price_per_million'] ?? 0.0;
        $cachedInputPrice = $tierConfig['cached_input_price_per_million'] ?? null;
        $outputPrice = $tierConfig['output_price_per_million'] ?? 0.0;

        return match ((string) ($tierConfig['provider'] ?? '')) {
            'anthropic' => $this->anthropicClient($name, $maxTokens, $imageTokens, $inputPrice, $cachedInputPrice, $outputPrice),
            'openai' => $this->openAiClient($name, $maxTokens, $timeout, $imageTokens, $inputPrice, $cachedInputPrice, $outputPrice),
            'ollama' => new OllamaProvider([
                'base_url' => (string) (((array) ($this->config['ollama'] ?? []))['url'] ?? 'http://127.0.0.1:11434'),
                'model' => $name,
                'max_tokens' => $maxTokens,
                'timeout_seconds' => $timeout,
                'image_tokens_per_image' => $imageTokens,
                'input_price_per_million' => $inputPrice,
                'cached_input_price_per_million' => $cachedInputPrice,
                'output_price_per_million' => $outputPrice,
            ], $this->artifactGenerators),
            'inference_registry' => $this->inferenceRegistryClient($name, $maxTokens),
            default => null,
        };
    }

    private function inferenceRegistryClient(string $name, int $maxTokens): ?AiProvider
    {
        $registry = (array) ($this->config['inference_registry'] ?? []);
        $url = trim((string) ($registry['url'] ?? ''));
        $token = trim((string) ($registry['token'] ?? ''));
        if ($url === '' || $token === '') {
            return null;
        }

        return new InferenceRegistryProvider([
            'url' => $url,
            'token' => $token,
            'model' => $name,
            'max_tokens' => $maxTokens,
            'claim_timeout_seconds' => (int) ($registry['claim_timeout_seconds'] ?? 15),
            'result_timeout_seconds' => (int) ($registry['result_timeout_seconds'] ?? 90),
        ], $this->artifactGenerators);
    }

    private function anthropicClient(
        string $name,
        int $maxTokens,
        int $imageTokens,
        float $inputPrice,
        ?float $cachedInputPrice,
        float $outputPrice,
    ): ?AiProvider {
        $anthropic = (array) ($this->config['anthropic'] ?? []);
        $apiKey = trim((string) ($anthropic['api_key'] ?? ''));
        if ($apiKey === '') {
            return null;
        }

        return new AnthropicProvider([
            'api_key' => $apiKey,
            'base_url' => (string) ($anthropic['base_url'] ?? 'https://api.anthropic.com'),
            'model' => $name,
            'max_tokens' => $maxTokens,
            'image_tokens_per_image' => $imageTokens,
            'input_price_per_million' => $inputPrice,
            'cached_input_price_per_million' => $cachedInputPrice,
            'output_price_per_million' => $outputPrice,
        ], $this->artifactGenerators);
    }

    private function openAiClient(
        string $name,
        int $maxTokens,
        int $timeout,
        int $imageTokens,
        float $inputPrice,
        ?float $cachedInputPrice,
        float $outputPrice,
    ): ?AiProvider {
        $openai = (array) ($this->config['openai'] ?? []);
        $apiKey = trim((string) ($openai['api_key'] ?? ''));
        if ($apiKey === '') {
            return null;
        }

        return new OpenAiProvider([
            'api_key' => $apiKey,
            'base_url' => (string) ($openai['base_url'] ?? 'https://api.openai.com'),
            'model' => $name,
            'max_tokens' => $maxTokens,
            'timeout_seconds' => $timeout,
            'image_tokens_per_image' => $imageTokens,
            'input_price_per_million' => $inputPrice,
            'cached_input_price_per_million' => $cachedInputPrice,
            'output_price_per_million' => $outputPrice,
        ], $this->artifactGenerators);
    }
}
