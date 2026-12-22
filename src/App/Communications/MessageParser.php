<?php

declare(strict_types=1);

namespace LjHoliday\App\Communications;

/**
 * Turns a raw RFC 822 email into the plain fields the rest of Communications needs.
 * Intentionally bounded: headers and a single text/plain body. Attachments and other
 * MIME parts are not business correspondence content and are not extracted.
 */
final class MessageParser
{
    /** @return array{message_id: string, in_reply_to: ?string, references: list<string>, from: string, from_name: ?string, to: string, subject: string, body: string, headers: array<string, string>} */
    public static function parse(string $raw): array
    {
        $raw = str_replace("\r\n", "\n", $raw);
        $boundary = strpos($raw, "\n\n");
        $headerBlock = $boundary === false ? $raw : substr($raw, 0, $boundary);
        $bodyBlock = $boundary === false ? '' : substr($raw, $boundary + 2);

        $headers = self::parseHeaders($headerBlock);
        $body = self::extractBody($headers, $bodyBlock);

        [$fromAddress, $fromName] = self::splitAddress($headers['from'] ?? '');
        $references = preg_split('/\s+/', trim($headers['references'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return [
            'message_id' => trim($headers['message-id'] ?? '', '<> '),
            'in_reply_to' => isset($headers['in-reply-to']) ? trim($headers['in-reply-to'], '<> ') : null,
            'references' => array_map(static fn (string $r): string => trim($r, '<> '), $references),
            'from' => $fromAddress,
            'from_name' => $fromName,
            'to' => self::firstAddress($headers['delivered-to'] ?? $headers['x-original-to'] ?? $headers['to'] ?? ''),
            'subject' => self::decodeHeaderValue($headers['subject'] ?? '(no subject)'),
            'body' => $body,
            'headers' => $headers,
        ];
    }

    /** @return array<string, string> lower-cased header name => value, folded continuations joined */
    private static function parseHeaders(string $block): array
    {
        $headers = [];
        $name = null;
        foreach (explode("\n", $block) as $line) {
            if (($line === '' || $line[0] !== ' ' && $line[0] !== "\t") && str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $name = strtolower(trim($name));
                $headers[$name] = trim($value);
            } elseif ($name !== null && (($line[0] ?? '') === ' ' || ($line[0] ?? '') === "\t")) {
                $headers[$name] .= ' ' . trim($line);
            }
        }

        return $headers;
    }

    /** @param array<string, string> $headers */
    private static function extractBody(array $headers, string $bodyBlock): string
    {
        $contentType = strtolower($headers['content-type'] ?? 'text/plain');
        $encoding = strtolower($headers['content-transfer-encoding'] ?? '7bit');

        if (str_starts_with($contentType, 'multipart/') && preg_match('/boundary="?([^";]+)"?/i', $contentType, $match)) {
            $part = self::firstTextPlainPart($bodyBlock, $match[1]);
            if ($part !== null) {
                return self::decodeTransferEncoding($part['body'], $part['encoding']);
            }

            return '';
        }

        return self::decodeTransferEncoding($bodyBlock, $encoding);
    }

    /** @return array{body: string, encoding: string}|null */
    private static function firstTextPlainPart(string $body, string $boundary): ?array
    {
        $parts = explode('--' . $boundary, $body);
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '' || $part === '--') {
                continue;
            }
            $split = strpos($part, "\n\n");
            if ($split === false) {
                continue;
            }
            $partHeaders = self::parseHeaders(substr($part, 0, $split));
            $partType = strtolower($partHeaders['content-type'] ?? 'text/plain');
            if (str_starts_with($partType, 'text/plain')) {
                return ['body' => substr($part, $split + 2), 'encoding' => strtolower($partHeaders['content-transfer-encoding'] ?? '7bit')];
            }
        }

        return null;
    }

    private static function decodeTransferEncoding(string $body, string $encoding): string
    {
        return match ($encoding) {
            'quoted-printable' => quoted_printable_decode($body),
            'base64' => (string) base64_decode($body, true),
            default => $body,
        };
    }

    private static function decodeHeaderValue(string $value): string
    {
        $decoded = @iconv_mime_decode($value, 0, 'UTF-8');

        return $decoded !== false ? $decoded : $value;
    }

    /** @return array{0: string, 1: ?string} [address, display name] */
    private static function splitAddress(string $header): array
    {
        $header = self::decodeHeaderValue($header);
        if (preg_match('/^(.*?)<([^>]+)>/', $header, $match)) {
            $name = trim($match[1], " \t\"");

            return [trim($match[2]), $name !== '' ? $name : null];
        }

        return [trim($header), null];
    }

    private static function firstAddress(string $header): string
    {
        [$address] = self::splitAddress(explode(',', $header)[0] ?? '');

        return $address;
    }
}
