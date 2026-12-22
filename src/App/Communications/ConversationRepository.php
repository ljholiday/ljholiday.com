<?php

declare(strict_types=1);

namespace LjHoliday\App\Communications;

use PDO;

/** Threads messages by a stable key: the root of the References chain, or a normalized subject. */
final class ConversationRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * The anchor is the thread's root message_id: the first entry in References when present,
     * else what this message is replying to, else (for a brand-new thread) this message's own
     * id -- so a later reply, whose References names that same id, converges on one key.
     */
    public function threadKeyFor(string $messageId, string $subject, array $references = [], ?string $inReplyTo = null): string
    {
        $root = $references[0] ?? $inReplyTo ?? ($messageId !== '' ? $messageId : null);
        if ($root !== null && $root !== '') {
            return 'ref:' . $root;
        }

        $normalized = strtolower(trim((string) preg_replace('/^(re|fwd|fw)\s*:\s*/i', '', $subject)));

        return 'subject:' . $normalized;
    }

    /** @return array<string, mixed> */
    public function findOrCreate(string $identity, int $contactId, string $subject, string $threadKey): array
    {
        $select = $this->db->prepare('SELECT * FROM conversations WHERE identity = ? AND thread_key = ?');
        $select->execute([$identity, $threadKey]);
        $conversation = $select->fetch();
        if ($conversation !== false) {
            return $conversation;
        }

        $this->db->prepare('INSERT IGNORE INTO conversations (identity, contact_id, subject, thread_key) VALUES (?, ?, ?, ?)')
            ->execute([$identity, $contactId, $subject, $threadKey]);
        $select->execute([$identity, $threadKey]);

        return $select->fetch();
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $select = $this->db->prepare('SELECT * FROM conversations WHERE id = ?');
        $select->execute([$id]);

        $conversation = $select->fetch();

        return $conversation === false ? null : $conversation;
    }
}
