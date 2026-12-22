<?php

declare(strict_types=1);

namespace LjHoliday\App\Communications;

use RuntimeException;

/**
 * A minimal IMAP4rev1 client over a raw socket: just enough to log in, select a mailbox,
 * find unseen messages, fetch one whole and mark it seen. PHP's imap extension is
 * deprecated and not reliably present on shared hosting, so this talks the wire protocol
 * directly instead of depending on it.
 */
final class ImapClient
{
    /** @var resource */
    private $socket;
    private string $buffer = '';
    private int $tag = 0;

    public function connect(string $host, int $port, bool $tls = true): void
    {
        $scheme = $tls ? 'ssl' : 'tcp';
        $socket = @stream_socket_client("{$scheme}://{$host}:{$port}", $errno, $errstr, 10);
        if ($socket === false) {
            throw new RuntimeException("Could not connect to {$host}:{$port}: {$errstr}");
        }
        $this->socket = $socket;
        $this->readLine(); // the untagged greeting
    }

    public function login(string $username, string $password): void
    {
        $this->command('LOGIN ' . $this->quote($username) . ' ' . $this->quote($password));
    }

    public function selectMailbox(string $mailbox): void
    {
        $this->command('SELECT ' . $this->quote($mailbox));
    }

    /** @return list<int> */
    public function searchUnseenUids(): array
    {
        $lines = $this->command('UID SEARCH UNSEEN');
        foreach ($lines as $line) {
            if (str_starts_with($line, '* SEARCH')) {
                $uids = array_filter(explode(' ', trim(substr($line, strlen('* SEARCH')))));

                return array_map('intval', array_values($uids));
            }
        }

        return [];
    }

    public function fetchRaw(int $uid): string
    {
        $lines = $this->command("UID FETCH {$uid} (BODY.PEEK[])");
        foreach ($lines as $line) {
            if (is_array($line)) {
                return $line['literal'];
            }
        }

        throw new RuntimeException("UID {$uid} had no message body in the FETCH response.");
    }

    public function markSeen(int $uid): void
    {
        $this->command("UID STORE {$uid} +FLAGS.SILENT (\\Seen)");
    }

    public function logout(): void
    {
        try {
            $this->command('LOGOUT');
        } finally {
            fclose($this->socket);
        }
    }

    /** @return list<string|array{literal: string}> untagged response lines, literals unwrapped */
    private function command(string $command): array
    {
        $tag = 'A' . ++$this->tag;
        $this->write("{$tag} {$command}\r\n");

        $lines = [];
        while (true) {
            $line = $this->readLine();

            if (str_starts_with($line, "{$tag} ")) {
                if (!str_starts_with($line, "{$tag} OK")) {
                    throw new RuntimeException("IMAP command failed: {$command} -> {$line}");
                }

                return $lines;
            }

            if (preg_match('/\{(\d+)\}\r?$/', $line, $match)) {
                $literal = $this->readExact((int) $match[1]);
                $lines[] = ['literal' => $literal];
                // The rest of the physical line (e.g. a closing paren) follows the literal's
                // bytes and carries no content of its own; read and discard it.
                $this->readLine();

                continue;
            }

            $lines[] = $line;
        }
    }

    private function readLine(): string
    {
        while (($pos = strpos($this->buffer, "\r\n")) === false) {
            $chunk = fread($this->socket, 8192);
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('IMAP connection closed unexpectedly.');
            }
            $this->buffer .= $chunk;
        }

        $line = substr($this->buffer, 0, $pos);
        $this->buffer = substr($this->buffer, $pos + 2);

        return $line;
    }

    private function readExact(int $length): string
    {
        while (strlen($this->buffer) < $length) {
            $chunk = fread($this->socket, 8192);
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('IMAP connection closed while reading a literal.');
            }
            $this->buffer .= $chunk;
        }

        $literal = substr($this->buffer, 0, $length);
        $this->buffer = substr($this->buffer, $length);

        return $literal;
    }

    private function write(string $data): void
    {
        if (fwrite($this->socket, $data) === false) {
            throw new RuntimeException('Could not write to the IMAP connection.');
        }
    }

    private function quote(string $value): string
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    }
}
