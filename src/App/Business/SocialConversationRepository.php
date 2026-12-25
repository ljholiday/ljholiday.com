<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

use DomainException;
use PDO;

/**
 * The social analogue of ConversationRepository/MessageRepository for email: one row per
 * external thread, keyed by (social_account_id, external_thread_id) so the same thread is
 * always the same conversation no matter how many times it is touched. 'declined' is terminal
 * and never reopened automatically -- the structural suppression a reply-queuing action must
 * check before ever addressing that thread again.
 */
final class SocialConversationRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function openOrContinue(
        int $businessId,
        int $socialAccountId,
        ?int $discoveryId,
        string $platformKey,
        string $externalThreadId,
        string $counterpartHandle,
    ): int {
        $existing = $this->findByThread($socialAccountId, $externalThreadId);
        if ($existing !== null) {
            $statement = $this->db->prepare('UPDATE social_conversations SET last_interaction_at = NOW() WHERE id = ?');
            $statement->execute([$existing['id']]);

            return (int) $existing['id'];
        }

        $statement = $this->db->prepare(
            'INSERT INTO social_conversations (business_id, social_account_id, discovery_id, platform_key, external_thread_id, counterpart_handle)
             VALUES (?, ?, ?, ?, ?, ?)',
        );
        $statement->execute([$businessId, $socialAccountId, $discoveryId, $platformKey, $externalThreadId, $counterpartHandle]);

        return (int) $this->db->lastInsertId();
    }

    /** @throws DomainException if the conversation is declined -- outbound messages must never be recorded against a declined thread */
    public function recordMessage(int $conversationId, string $direction, string $body, ?string $externalMessageId = null, ?int $socialPublicationId = null): int
    {
        if (!in_array($direction, ['inbound', 'outbound'], true)) {
            throw new DomainException("Unknown message direction: {$direction}");
        }

        $conversation = $this->find($conversationId);
        if ($conversation === null) {
            throw new DomainException("No social conversation is registered with id: {$conversationId}");
        }
        if ($direction === 'outbound' && $conversation['status'] === 'declined') {
            throw new DomainException("Conversation {$conversationId} has declined further communication; no outbound message may be sent.");
        }

        $statement = $this->db->prepare(
            'INSERT INTO social_messages (conversation_id, direction, external_message_id, social_publication_id, body) VALUES (?, ?, ?, ?, ?)',
        );
        $statement->execute([$conversationId, $direction, $externalMessageId, $socialPublicationId, $body]);

        $newStatus = $direction === 'outbound' ? 'awaiting_reply' : 'open';
        $updateStatus = $this->db->prepare(
            "UPDATE social_conversations SET last_interaction_at = NOW(), status = ? WHERE id = ? AND status NOT IN ('declined', 'closed', 'converted')",
        );
        $updateStatus->execute([$newStatus, $conversationId]);

        return (int) $this->db->lastInsertId();
    }

    public function markDeclined(int $conversationId): void
    {
        $statement = $this->db->prepare("UPDATE social_conversations SET status = 'declined', declined_at = NOW() WHERE id = ?");
        $statement->execute([$conversationId]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException("No social conversation is registered with id: {$conversationId}");
        }
    }

    public function close(int $conversationId): void
    {
        $statement = $this->db->prepare("UPDATE social_conversations SET status = 'closed' WHERE id = ?");
        $statement->execute([$conversationId]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException("No social conversation is registered with id: {$conversationId}");
        }
    }

    public function markConverted(int $conversationId): void
    {
        $statement = $this->db->prepare("UPDATE social_conversations SET status = 'converted' WHERE id = ?");
        $statement->execute([$conversationId]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException("No social conversation is registered with id: {$conversationId}");
        }
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $statement = $this->db->prepare('SELECT * FROM social_conversations WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    public function findByThread(int $socialAccountId, string $externalThreadId): ?array
    {
        $statement = $this->db->prepare('SELECT * FROM social_conversations WHERE social_account_id = ? AND external_thread_id = ?');
        $statement->execute([$socialAccountId, $externalThreadId]);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array<string, mixed>> */
    public function messagesFor(int $conversationId): array
    {
        $statement = $this->db->prepare('SELECT * FROM social_messages WHERE conversation_id = ? ORDER BY created_at, id');
        $statement->execute([$conversationId]);

        return $statement->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    public function forBusiness(int $businessId, ?string $status = null): array
    {
        if ($status === null) {
            $statement = $this->db->prepare('SELECT * FROM social_conversations WHERE business_id = ? ORDER BY last_interaction_at DESC');
            $statement->execute([$businessId]);
        } else {
            $statement = $this->db->prepare('SELECT * FROM social_conversations WHERE business_id = ? AND status = ? ORDER BY last_interaction_at DESC');
            $statement->execute([$businessId, $status]);
        }

        return $statement->fetchAll();
    }

    /** Issue #81's hasBacklog() signal for acquisition: is there a conversation anywhere awaiting a reply right now? */
    public function existsAwaitingReply(): bool
    {
        return $this->db->query("SELECT 1 FROM social_conversations WHERE status = 'awaiting_reply' LIMIT 1")->fetchColumn() !== false;
    }

    /** Issue #85 corrective action (#86): has this specific business ever had a conversation of its own, any status, any time. */
    public function existsForBusiness(int $businessId): bool
    {
        $statement = $this->db->prepare('SELECT 1 FROM social_conversations WHERE business_id = ? LIMIT 1');
        $statement->execute([$businessId]);

        return $statement->fetchColumn() !== false;
    }
}
