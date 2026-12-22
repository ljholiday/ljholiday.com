<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use DomainException;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Communications\ContactRepository;
use LjHoliday\App\Communications\ConversationRepository;
use LjHoliday\App\Communications\OutboundMessageService;

/**
 * The closed set of things a proposal can actually do. The model's output is never code, SQL
 * or a shell command: it is an action_type from this fixed list plus a small, type-checked
 * payload, so there is no path from model text to arbitrary execution.
 */
final class AgentActionExecutor
{
    public const ACTION_TYPES = ['reply', 'note'];

    public function __construct(
        private readonly ContactRepository $contacts,
        private readonly ConversationRepository $conversations,
        private readonly OutboundMessageService $outbound,
        private readonly ActivityLog $activity,
    ) {
    }

    /**
     * Executes an already-authorized action. Throws DomainException for a payload that fails
     * validation; the caller is responsible for authorization (suspension, budget) upstream.
     *
     * @param array<string, mixed> $payload
     */
    public function execute(string $actionType, array $payload): void
    {
        match ($actionType) {
            'reply' => $this->executeReply($payload),
            'note' => $this->executeNote($payload),
            default => throw new DomainException("Unknown agent action type: {$actionType}"),
        };
    }

    /** @param array<string, mixed> $payload */
    private function executeReply(array $payload): void
    {
        $conversationId = (int) ($payload['conversation_id'] ?? 0);
        $body = trim((string) ($payload['body'] ?? ''));
        if ($conversationId <= 0 || $body === '') {
            throw new DomainException('A reply needs a conversation_id and a non-empty body.');
        }

        $conversation = $this->conversations->find($conversationId);
        if ($conversation === null) {
            throw new DomainException("Conversation {$conversationId} does not exist.");
        }

        $contact = $this->contacts->find((int) $conversation['contact_id']);
        if ($contact === null) {
            throw new DomainException("Conversation {$conversationId} has no contact on file.");
        }

        $subject = str_starts_with(strtolower((string) $conversation['subject']), 're:')
            ? (string) $conversation['subject']
            : 'Re: ' . $conversation['subject'];

        $this->outbound->compose(
            (string) $conversation['identity'],
            (string) $contact['email'],
            $subject,
            $body,
            conversationId: $conversationId,
        );
    }

    /** @param array<string, mixed> $payload */
    private function executeNote(array $payload): void
    {
        $summary = trim((string) ($payload['summary'] ?? ''));
        if ($summary === '') {
            throw new DomainException('A note needs a non-empty summary.');
        }

        $this->activity->record(category: 'agent', summary: $summary);
    }
}
