<?php

declare(strict_types=1);

namespace LjHoliday\App\Acquisition;

use RuntimeException;

/** Shared JSON-over-HTTPS request helper for the credential/approval-gated platform adapters. */
trait CurlJsonRequestTrait
{
    /** @param list<string> $headers @param array<string, mixed>|null $jsonBody @return array<string, mixed> */
    private function jsonRequest(string $method, string $url, array $headers, ?array $jsonBody = null): array
    {
        $curl = curl_init($url);
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
        ];
        $headers[] = 'accept: application/json';
        if ($jsonBody !== null) {
            $headers[] = 'content-type: application/json';
            $options[CURLOPT_POSTFIELDS] = json_encode($jsonBody, JSON_THROW_ON_ERROR);
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($curl, $options);

        $raw = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if ($raw === false) {
            throw new RuntimeException(static::class . " request could not be completed: {$error}");
        }

        $decoded = json_decode((string) $raw, true);
        if ($status < 200 || $status >= 300) {
            $message = is_array($decoded) ? json_encode($decoded) : (string) $raw;
            throw new RuntimeException(static::class . " request failed (HTTP {$status}): {$message}");
        }

        return is_array($decoded) ? $decoded : [];
    }

    private function requiredEnv(string $key): string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? '';
        if (!is_string($value) || $value === '') {
            throw new RuntimeException("Credential environment variable is not set: {$key}");
        }

        return $value;
    }

    /** @param array{credential_env_ref: ?string} $account */
    private function requiredCredentialRef(array $account): string
    {
        $ref = $account['credential_env_ref'] ?? null;
        if ($ref === null || $ref === '') {
            throw new RuntimeException('No credential is configured for this account.');
        }

        return $ref;
    }
}
