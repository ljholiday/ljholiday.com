<?php

declare(strict_types=1);

namespace LjHoliday\App\Communications;

use DomainException;
use LjHoliday\App\Tasks\TaskQueue;

/** The one path allowed to originate outbound correspondence: authorizes, records, then queues delivery. */
final class OutboundMessageService
{
    public function __construct(
        private readonly ContactRepository $contacts,
        private readonly ConversationRepository $conversations,
        private readonly MessageRepository $messages,
        private readonly SuppressionRepository $suppressions,
        private readonly TaskQueue $queue,
        private readonly bool $outboundEnabled,
        /** @var array<string, string> */
        private readonly array $identities,
    ) {
    }

    /** Composes, authorizes and queues one message. Returns the new message id. */
    public function compose(
        string $identity,
        string $toEmail,
        string $subject,
        string $body,
        ?int $conversationId = null,
        ?string $inReplyTo = null,
        string $category = 'fulfillment',
    ): int {
        if (!in_array($category, ['fulfillment', 'discretionary'], true)) {
            throw new DomainException("Unknown correspondence category: {$category}");
        }
        if (!$this->outboundEnabled) {
            throw new DomainException('Outbound mail is disabled for this environment.');
        }
        if (!isset($this->identities[$identity])) {
            throw new DomainException("Unknown sending identity: {$identity}");
        }
        if ($this->suppressions->isSuppressed($toEmail)) {
            throw new DomainException("{$toEmail} is suppressed and cannot receive mail.");
        }

        $messageId = bin2hex(random_bytes(16)) . '@ljholiday.com';

        if ($conversationId !== null) {
            $conversation = $this->conversations->find($conversationId);
        } else {
            $contact = $this->contacts->findOrCreate($toEmail);
            $threadKey = $this->conversations->threadKeyFor($messageId, $subject, [], $inReplyTo);
            $conversation = $this->conversations->findOrCreate($identity, (int) $contact['id'], $subject, $threadKey);
        }
        if ($conversation === null) {
            throw new DomainException("Conversation {$conversationId} does not exist.");
        }

        $from = $this->identities[$identity];
        $messageDbId = $this->messages->recordOutboundQueued(
            (int) $conversation['id'],
            $messageId,
            $inReplyTo,
            $from,
            $toEmail,
            $subject,
            $body,
            $category,
        );

        $this->queue->enqueue('email.outbound', ['message_id' => $messageDbId], $category);

        return $messageDbId;
    }
}
