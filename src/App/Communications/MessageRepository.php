<?php

declare(strict_types=1);

namespace LjHoliday\App\Communications;

use PDO;

/** Owns message rows: the correspondence audit history, and the message_id dedup boundary. */
final class MessageRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function existsByMessageId(string $messageId): bool
    {
        $statement = $this->db->prepare('SELECT 1 FROM messages WHERE message_id = ?');
        $statement->execute([$messageId]);

        return $statement->fetchColumn() !== false;
    }

    /** Returns the new row's id, or null if this message_id was already recorded. */
    public function recordInbound(
        int $conversationId,
        string $messageId,
        ?string $inReplyTo,
        string $from,
        string $to,
        string $subject,
        string $body,
    ): ?int {
        $statement = $this->db->prepare(
            "INSERT IGNORE INTO messages
                (conversation_id, direction, message_id, in_reply_to, email_from, email_to, subject, body_text, status, occurred_at)
             VALUES (?, 'inbound', ?, ?, ?, ?, ?, ?, 'received', NOW())",
        );
        $statement->execute([$conversationId, $messageId, $inReplyTo, $from, $to, $subject, $body]);

        return $statement->rowCount() === 1 ? (int) $this->db->lastInsertId() : null;
    }

    public function recordOutboundQueued(
        int $conversationId,
        string $messageId,
        ?string $inReplyTo,
        string $from,
        string $to,
        string $subject,
        string $body,
        string $category = 'fulfillment',
    ): int {
        $statement = $this->db->prepare(
            "INSERT INTO messages
                (conversation_id, direction, category, message_id, in_reply_to, email_from, email_to, subject, body_text, status, occurred_at)
             VALUES (?, 'outbound', ?, ?, ?, ?, ?, ?, ?, 'queued', NOW())",
        );
        $statement->execute([$conversationId, $category, $messageId, $inReplyTo, $from, $to, $subject, $body]);

        return (int) $this->db->lastInsertId();
    }

    public function markSent(int $id): void
    {
        $this->db->prepare("UPDATE messages SET status = 'sent' WHERE id = ?")->execute([$id]);
    }

    public function markFailed(int $id): void
    {
        $this->db->prepare("UPDATE messages SET status = 'failed' WHERE id = ?")->execute([$id]);
    }

    /** Marks an earlier outbound message bounced by its own message_id. Returns its recipient, if any. */
    public function markBouncedByMessageId(string $messageId): ?string
    {
        $select = $this->db->prepare("SELECT id, email_to FROM messages WHERE message_id = ? AND direction = 'outbound'");
        $select->execute([$messageId]);
        $message = $select->fetch();
        if ($message === false) {
            return null;
        }

        $this->db->prepare("UPDATE messages SET status = 'bounced' WHERE id = ?")->execute([$message['id']]);

        return $message['email_to'];
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $select = $this->db->prepare('SELECT * FROM messages WHERE id = ?');
        $select->execute([$id]);

        $message = $select->fetch();

        return $message === false ? null : $message;
    }

    /** @return list<array<string, mixed>> */
    public function recent(int $limit = 25): array
    {
        $statement = $this->db->prepare('SELECT * FROM messages ORDER BY occurred_at DESC, id DESC LIMIT ?');
        $statement->bindValue(1, $limit, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }
}
