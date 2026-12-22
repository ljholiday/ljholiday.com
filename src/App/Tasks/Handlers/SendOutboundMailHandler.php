<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Communications\Mailer;
use LjHoliday\App\Communications\MessageRepository;
use LjHoliday\App\Communications\SuppressionRepository;
use LjHoliday\App\Tasks\TaskHandler;
use RuntimeException;

/**
 * Delivers one queued outbound message. Retries, with backoff, come from the dispatcher that
 * calls this. Suppression and, for discretionary mail, suspension are revalidated here, right
 * before sending: both can change in the interval between composing and this handler running.
 */
final class SendOutboundMailHandler implements TaskHandler
{
    public function __construct(
        private readonly MessageRepository $messages,
        private readonly Mailer $mailer,
        private readonly SuppressionRepository $suppressions,
        private readonly OperationalSettings $settings,
    ) {
    }

    public function type(): string
    {
        return 'email.outbound';
    }

    public function handle(array $payload): void
    {
        $message = $this->messages->find((int) $payload['message_id']);
        if ($message === null) {
            throw new RuntimeException("Outbound message #{$payload['message_id']} no longer exists.");
        }

        if ($this->suppressions->isSuppressed((string) $message['email_to'])) {
            $this->messages->markFailed((int) $message['id']);

            return;
        }

        if ($message['category'] === 'discretionary' && $this->settings->isSuspended()) {
            throw new RuntimeException("Business is suspended; holding discretionary message #{$message['id']}.");
        }

        $sent = $this->mailer->send(
            (string) $message['email_from'],
            (string) $message['email_to'],
            (string) $message['subject'],
            (string) $message['body_text'],
            (string) $message['message_id'],
            $message['in_reply_to'] !== null ? (string) $message['in_reply_to'] : null,
        );

        if (!$sent) {
            $this->messages->markFailed((int) $message['id']);

            throw new RuntimeException("The mail transport refused message #{$message['id']}.");
        }

        $this->messages->markSent((int) $message['id']);
    }
}
