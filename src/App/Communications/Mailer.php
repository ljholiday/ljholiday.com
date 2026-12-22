<?php

declare(strict_types=1);

namespace LjHoliday\App\Communications;

use RuntimeException;

/** Sends one piece of correspondence using the configured transport: the same mail()/spool pattern Shelfpress uses. */
final class Mailer
{
    /** @param array{mail_spool: string, mail_envelope_from: string} $config */
    public function __construct(private readonly array $config)
    {
    }

    public function check(): void
    {
        $spool = $this->config['mail_spool'];
        if ($spool !== '') {
            if (!is_dir($spool) || !is_writable($spool)) {
                throw new RuntimeException('The local mail fixture directory is unavailable.');
            }

            return;
        }

        if (!function_exists('mail') || !trim((string) ini_get('sendmail_path'))) {
            throw new RuntimeException('PHP needs mail() and a configured sendmail_path.');
        }
    }

    public function send(string $from, string $to, string $subject, string $body, string $messageId, ?string $inReplyTo): bool
    {
        $this->check();

        if ($spool = $this->config['mail_spool']) {
            $headers = "To: {$to}\nFrom: {$from}\nMessage-ID: <{$messageId}>\n"
                . ($inReplyTo !== null ? "In-Reply-To: <{$inReplyTo}>\n" : '')
                . "Subject: {$subject}\n\n{$body}";
            $path = rtrim($spool, '/') . '/' . $messageId . '.eml';

            return file_put_contents($path, $headers, LOCK_EX) === strlen($headers);
        }

        $envelope = $this->config['mail_envelope_from'];
        $flags = $envelope !== '' ? '-f' . $envelope : '';

        return mail($to, $subject, quoted_printable_encode(str_replace("\n", "\r\n", $body)), array_filter([
            'From' => $from,
            'Message-ID' => "<{$messageId}>",
            'In-Reply-To' => $inReplyTo !== null ? "<{$inReplyTo}>" : null,
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Transfer-Encoding' => 'quoted-printable',
        ]), $flags);
    }
}
