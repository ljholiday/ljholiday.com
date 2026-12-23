<?php

declare(strict_types=1);

namespace LjHoliday\App\Acquisition;

use RuntimeException;

final class Bluesky
{
    public static function record(string $body, string $url): array
    {
        $prefix = "LJHoliday (automated) - $body\n";
        $text = $prefix . $url;
        if (strlen($text) > 300 || !str_starts_with($url, 'https://')) {
            throw new RuntimeException('Invalid link or oversized post.');
        }

        return [
            '$type' => 'app.bsky.feed.post',
            'text' => $text,
            'createdAt' => gmdate('Y-m-d\TH:i:s.000\Z'),
            'facets' => [[
                'index' => ['byteStart' => strlen($prefix), 'byteEnd' => strlen($text)],
                'features' => [['$type' => 'app.bsky.richtext.facet#link', 'uri' => $url]],
            ]],
        ];
    }

    public function publish(string $did, string $password, array $record): string
    {
        $session = $this->request('com.atproto.server.createSession', [
            'identifier' => $did, 'password' => $password,
        ]);
        if (($session['did'] ?? null) !== $did || empty($session['accessJwt'])) {
            throw new RuntimeException('Account verification failed.');
        }
        $result = $this->request('com.atproto.repo.createRecord', [
            'repo' => $did, 'collection' => 'app.bsky.feed.post', 'record' => $record,
        ], $session['accessJwt']);
        if (!str_starts_with($result['uri'] ?? '', "at://$did/app.bsky.feed.post/")) {
            throw new RuntimeException('Missing post confirmation.');
        }
        return $result['uri'];
    }

    private function request(string $method, array $data, ?string $token = null): array
    {
        $headers = ['Content-Type: application/json'];
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        $ch = curl_init('https://bsky.social/xrpc/' . $method);
        curl_setopt_array($ch, [
            CURLOPT_POSTFIELDS => json_encode($data, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
        ]);
        $body = curl_exec($ch);
        if (!is_string($body) || curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200) {
            throw new RuntimeException('Bluesky request failed.');
        }
        return json_decode($body, true, 32, JSON_THROW_ON_ERROR);
    }
}
