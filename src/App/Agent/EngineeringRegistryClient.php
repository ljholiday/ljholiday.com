<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use RuntimeException;

/**
 * This application's only path into the engineering capability (Issue #83): submit a job to
 * one of lonnholiday.com's two physically separate job queues, or read one back. Never polls
 * to completion the way InferenceRegistryProvider does -- a patch-and-test cycle can run far
 * longer than a single reasoning call should block for, so EngineeringReasoningHandler submits
 * a job in one cycle and checks its result in a later one, the same way any other
 * asynchronous, real-world process (a human engineer, a CI run) is checked on rather than
 * waited for.
 *
 * This client, and therefore this whole application, never holds a GitHub credential or SSH
 * access -- those exist only in worker/engineering-deployer.php's own environment, which this
 * class has no path to at all.
 */
final class EngineeringRegistryClient
{
    /** @param array{sandbox_url: string, sandbox_token: string, deploy_url: string, deploy_token: string} $config */
    public function __construct(private readonly array $config)
    {
    }

    public function configured(): bool
    {
        return $this->config['sandbox_url'] !== '' && $this->config['sandbox_token'] !== ''
            && $this->config['deploy_url'] !== '' && $this->config['deploy_token'] !== '';
    }

    /** @param array<string, mixed> $payload */
    public function submitSandboxJob(string $jobType, array $payload): int
    {
        return $this->submit($this->config['sandbox_url'], $this->config['sandbox_token'], $jobType, $payload);
    }

    /** @return array<string, mixed>|null */
    public function sandboxJob(int $id): ?array
    {
        return $this->fetch($this->config['sandbox_url'], $this->config['sandbox_token'], $id);
    }

    /** @param array<string, mixed> $payload */
    public function submitDeployJob(string $jobType, array $payload): int
    {
        return $this->submit($this->config['deploy_url'], $this->config['deploy_token'], $jobType, $payload);
    }

    /** @return array<string, mixed>|null */
    public function deployJob(int $id): ?array
    {
        return $this->fetch($this->config['deploy_url'], $this->config['deploy_token'], $id);
    }

    /** @param array<string, mixed> $payload */
    private function submit(string $baseUrl, string $token, string $jobType, array $payload): int
    {
        if ($baseUrl === '' || $token === '') {
            throw new RuntimeException('The engineering registry is not configured.');
        }

        $response = $this->request('POST', $baseUrl . '/jobs/', $token, ['job_type' => $jobType, 'payload' => $payload]);
        $jobId = $response['body']['job_id'] ?? null;
        if ($response['status'] !== 201 || !is_int($jobId)) {
            throw new RuntimeException('Engineering registry refused job_type ' . $jobType . ': ' . json_encode($response['body']));
        }

        return $jobId;
    }

    /** @return array<string, mixed>|null */
    private function fetch(string $baseUrl, string $token, int $id): ?array
    {
        if ($baseUrl === '' || $token === '') {
            throw new RuntimeException('The engineering registry is not configured.');
        }

        $response = $this->request('GET', $baseUrl . "/jobs/{$id}/", $token);
        if ($response['status'] === 404) {
            return null;
        }
        if ($response['status'] !== 200) {
            throw new RuntimeException("Engineering registry returned HTTP {$response['status']} for job #{$id}.");
        }

        return $response['body'];
    }

    /** @param array<string, mixed>|null $payload @return array{status: int, body: array<string, mixed>} */
    private function request(string $method, string $url, string $token, ?array $payload = null): array
    {
        $curl = curl_init($url);
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['content-type: application/json', "authorization: Bearer {$token}"],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 15,
        ];
        if ($payload !== null) {
            $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_THROW_ON_ERROR);
        }
        curl_setopt_array($curl, $options);

        $raw = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if ($raw === false) {
            throw new RuntimeException("Engineering registry request produced no response: {$error}");
        }

        return ['status' => (int) $status, 'body' => json_decode($raw, true) ?? []];
    }
}
