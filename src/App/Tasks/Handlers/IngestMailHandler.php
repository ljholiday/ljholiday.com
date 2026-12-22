<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Communications\ContactRepository;
use LjHoliday\App\Communications\ConversationRepository;
use LjHoliday\App\Communications\IdentityResolver;
use LjHoliday\App\Communications\ImapClient;
use LjHoliday\App\Communications\MessageParser;
use LjHoliday\App\Communications\MessageRepository;
use LjHoliday\App\Communications\SuppressionRepository;
use LjHoliday\App\Tasks\TaskHandler;
use LjHoliday\App\Tasks\TaskQueue;
use Throwable;

/**
 * Polls the shared business mailbox for mail addressed to sales@/support@/info@, threads and
 * records it, and folds bounce notifications back onto the outbound message they report on.
 * Self-perpetuating, same pattern as orders.reconcile.
 */
final class IngestMailHandler implements TaskHandler
{
    private const NEXT_RUN_DELAY_SECONDS = 900;
    private const BOUNCE_SENDER_PATTERN = '/mailer-daemon|postmaster|mail delivery (sub)?system/i';

    /** @param array{host: string, port: int, tls: bool, username: string, password: string, mailbox: string} $imapConfig */
    public function __construct(
        private readonly array $imapConfig,
        private readonly IdentityResolver $identities,
        private readonly ContactRepository $contacts,
        private readonly ConversationRepository $conversations,
        private readonly MessageRepository $messages,
        private readonly SuppressionRepository $suppressions,
        private readonly TaskQueue $queue,
        private readonly ActivityLog $activity,
    ) {
    }

    public function type(): string
    {
        return 'email.ingest';
    }

    public function handle(array $payload): void
    {
        if ($this->imapConfig['host'] !== '') {
            $this->ingest();
        }

        $this->queue->enqueue($this->type(), [], 'fulfillment', gmdate('Y-m-d H:i:s', time() + self::NEXT_RUN_DELAY_SECONDS));
    }

    private function ingest(): void
    {
        $client = new ImapClient();
        $client->connect($this->imapConfig['host'], $this->imapConfig['port'], $this->imapConfig['tls']);
        $client->login($this->imapConfig['username'], $this->imapConfig['password']);
        $client->selectMailbox($this->imapConfig['mailbox']);

        foreach ($client->searchUnseenUids() as $uid) {
            try {
                $this->processOne($client->fetchRaw($uid));
            } catch (Throwable $error) {
                $this->activity->record(
                    category: 'communications',
                    summary: "Ingesting UID {$uid} failed.",
                    level: 'warning',
                    detail: ['error' => $error->getMessage()],
                    requiresOwnerAttention: true,
                );
            }
            $client->markSeen($uid);
        }

        $client->logout();
    }

    private function processOne(string $raw): void
    {
        $parsed = MessageParser::parse($raw);
        $messageId = $parsed['message_id'] !== '' ? $parsed['message_id'] : hash('sha256', $raw);

        if ($this->messages->existsByMessageId($messageId)) {
            return;
        }

        if (preg_match(self::BOUNCE_SENDER_PATTERN, $parsed['from'])) {
            $this->processBounce($raw, $parsed);

            return;
        }

        $identity = $this->identities->resolve($parsed['headers'], $parsed['to']);
        $contact = $this->contacts->findOrCreate($parsed['from'], $parsed['from_name']);
        $threadKey = $this->conversations->threadKeyFor($messageId, $parsed['subject'], $parsed['references'], $parsed['in_reply_to']);
        $conversation = $this->conversations->findOrCreate($identity, (int) $contact['id'], $parsed['subject'], $threadKey);

        $inserted = $this->messages->recordInbound(
            (int) $conversation['id'],
            $messageId,
            $parsed['in_reply_to'],
            $parsed['from'],
            $parsed['to'],
            $parsed['subject'],
            $parsed['body'],
        );

        if ($inserted !== null) {
            $this->activity->record(
                category: 'communications',
                summary: "New message from {$parsed['from']} in the {$identity} mailbox.",
                subjectType: 'conversation',
                subjectId: (string) $conversation['id'],
                requiresOwnerAttention: true,
            );
        }
    }

    /** @param array{headers: array<string, string>} $parsed */
    private function processBounce(string $raw, array $parsed): void
    {
        preg_match_all('/Message-ID:\s*<([^>]+)>/i', $raw, $matches);

        foreach ($matches[1] as $originalMessageId) {
            $recipient = $this->messages->markBouncedByMessageId($originalMessageId);
            if ($recipient !== null) {
                $this->suppressions->suppress($recipient, 'bounced');
                $this->activity->record(
                    category: 'communications',
                    summary: "Mail to {$recipient} bounced; suppressed.",
                    level: 'warning',
                    requiresOwnerAttention: true,
                );

                return;
            }
        }

        $this->activity->record(
            category: 'communications',
            summary: 'Received a bounce notification that could not be matched to a sent message.',
            level: 'warning',
            detail: ['from' => $parsed['headers']['from'] ?? ''],
            requiresOwnerAttention: true,
        );
    }
}
