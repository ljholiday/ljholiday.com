<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use LjHoliday\App\Agent\Artifacts\ArtifactGeneratorRegistry;
use RuntimeException;

/**
 * The in_house tier's "integrate Ollama" provider (Issue #81) -- but talks only to
 * lonnholiday.com's shared inference resource registry, never to Ollama directly. LJHoliday is
 * one authorized consumer of a resource it has no ownership of, identified only by its own
 * bearer token; the laptop worker that actually runs Ollama, and when it is online, are facts
 * this provider never needs to know.
 *
 * Reuses ProposalContract::systemPrompt()/::parse() exactly as every other provider does, so
 * the model-facing contract (what counts as a valid proposal) is identical across every tier --
 * only the transport differs.
 *
 * estimateMaxCostCents() and every settled cost_cents are always 0.0: the real, honest price of
 * calling the owner's own hardware, never an unpriced-provider guard failing closed. duration_ms
 * is Issue #81's measured-effort column filled from the registry job's own
 * inference_duration_ms (Ollama's authoritative prompt_eval_duration + eval_duration, converted
 * to ms by the worker) -- never the full registry round trip, which includes queue wait and
 * polling overhead this provider deliberately does not count as inference effort.
 */
final class InferenceRegistryProvider implements AiProvider
{
    /** @param array{url: string, token: string, model: string, max_tokens: int, claim_timeout_seconds: int, result_timeout_seconds: int} $config */
    public function __construct(
        private readonly array $config,
        private readonly ArtifactGeneratorRegistry $artifactGenerators,
    ) {
    }

    public function name(): string
    {
        return 'inference_registry';
    }

    public function estimateMaxCostCents(string $prompt, array $context, array $images = [], ?array $allowedActions = null): float
    {
        return 0.0;
    }

    public function propose(string $taskType, string $prompt, array $context, array $images = [], ?array $allowedActions = null): array
    {
        if (trim($this->config['url']) === '' || trim($this->config['token']) === '') {
            throw new RuntimeException('The inference registry is not configured: set INFERENCE_REGISTRY_URL and INFERENCE_REGISTRY_TOKEN.');
        }

        $jobId = $this->submitJob($prompt, $context, $images, $allowedActions);
        $job = $this->awaitCompletion($jobId);

        if ($job['status'] === 'failed') {
            throw new AiProviderException(
                'Inference registry job failed: ' . (string) ($job['error'] ?? 'unknown error'),
                0.0,
                (string) $this->config['model'],
                (int) ($job['prompt_tokens'] ?? 0),
                (int) ($job['completion_tokens'] ?? 0),
                0,
            );
        }

        $model = (string) $this->config['model'];
        $promptTokens = (int) ($job['prompt_tokens'] ?? 0);
        $completionTokens = (int) ($job['completion_tokens'] ?? 0);
        $text = $job['result'] ?? null;
        if (!is_string($text)) {
            throw new AiProviderException('Inference registry job completed with no result text.', 0.0, $model, $promptTokens, $completionTokens, 0);
        }

        $proposal = ProposalContract::parse($text, 0.0, $model, $promptTokens, $completionTokens, 0);

        return [
            'action_type' => $proposal['action_type'],
            'action_payload' => $proposal['action_payload'],
            'rationale' => $proposal['rationale'],
            'model' => $model,
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'cached_tokens' => 0,
            'cost_cents' => 0.0,
            'duration_ms' => (int) ($job['inference_duration_ms'] ?? 0),
        ];
    }

    /** @param list<string> $images @param array<int, string>|null $allowedActions */
    private function submitJob(string $prompt, array $context, array $images, ?array $allowedActions): int
    {
        $userContent = $prompt . "\n\nContext:\n" . json_encode($context, JSON_THROW_ON_ERROR);

        $response = $this->request('POST', '/jobs/', [
            'model' => (string) $this->config['model'],
            'system' => ProposalContract::systemPrompt($this->artifactGenerators, $allowedActions),
            'prompt' => $userContent,
            'images' => $images,
            'max_tokens' => (int) ($this->config['max_tokens'] ?? 1024),
        ]);

        $jobId = $response['job_id'] ?? null;
        if (!is_int($jobId)) {
            throw new RuntimeException('Inference registry did not return a job_id.');
        }

        return $jobId;
    }

    /**
     * Polls the job's own status until it finishes or one of two separate timeouts elapses:
     * claim_timeout_seconds for any worker to claim it at all (nobody listening right now),
     * result_timeout_seconds, measured from the moment it was actually claimed, for that worker
     * to finish (claimed but stuck, or unusually slow). Either timeout throws
     * InferenceWorkerUnavailableException, never a different exception -- this is the one
     * signal actWithFallback() treats as "move to the next tier," not a real failure.
     *
     * @return array<string, mixed>
     */
    private function awaitCompletion(int $jobId): array
    {
        $claimDeadline = microtime(true) + (int) $this->config['claim_timeout_seconds'];
        $resultDeadline = null;

        while (true) {
            $job = $this->request('GET', "/jobs/{$jobId}/");

            $status = (string) ($job['status'] ?? '');
            if ($status === 'completed' || $status === 'failed') {
                return $job;
            }

            if ($status === 'claimed' && $resultDeadline === null) {
                $resultDeadline = microtime(true) + (int) $this->config['result_timeout_seconds'];
            }

            $now = microtime(true);
            if ($resultDeadline !== null) {
                if ($now > $resultDeadline) {
                    throw new InferenceWorkerUnavailableException("Inference registry job {$jobId} was claimed but did not finish in time.");
                }
            } elseif ($now > $claimDeadline) {
                throw new InferenceWorkerUnavailableException("Inference registry job {$jobId} was not claimed by any worker in time.");
            }

            usleep(250_000);
        }
    }

    /** @param array<string, mixed>|null $body @return array<string, mixed> */
    private function request(string $method, string $path, ?array $body = null): array
    {
        $curl = curl_init(rtrim($this->config['url'], '/') . $path);
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => [
                'content-type: application/json',
                'authorization: Bearer ' . $this->config['token'],
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 15,
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_THROW_ON_ERROR);
        }
        curl_setopt_array($curl, $options);

        $raw = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if ($raw === false) {
            throw new InferenceWorkerUnavailableException("Inference registry request produced no response: {$error}");
        }
        if ($status === 401) {
            throw new RuntimeException('Inference registry rejected this consumer token.');
        }
        if ($status >= 500) {
            throw new InferenceWorkerUnavailableException("Inference registry request failed (HTTP {$status}).");
        }

        return json_decode($raw, true, flags: JSON_THROW_ON_ERROR) ?? [];
    }
}
