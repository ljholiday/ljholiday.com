-- Correspondents, threaded conversations, every inbound/outbound message and the
-- suppression list, shared across the sales@/support@/info@ identities.

CREATE TABLE IF NOT EXISTS contacts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(254) NOT NULL UNIQUE,
    display_name VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS conversations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    identity VARCHAR(16) NOT NULL,
    contact_id BIGINT UNSIGNED NOT NULL,
    subject VARCHAR(255) NOT NULL,
    thread_key VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status ENUM('open', 'closed') NOT NULL DEFAULT 'open',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT conversations_contact FOREIGN KEY (contact_id) REFERENCES contacts (id),
    UNIQUE KEY conversations_thread (identity, thread_key),
    INDEX conversations_contact_idx (contact_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS messages (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    conversation_id BIGINT UNSIGNED NOT NULL,
    direction ENUM('inbound', 'outbound') NOT NULL,
    message_id VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    in_reply_to VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL,
    email_from VARCHAR(254) NOT NULL,
    email_to VARCHAR(254) NOT NULL,
    subject VARCHAR(255) NOT NULL,
    body_text MEDIUMTEXT NOT NULL,
    status ENUM('received', 'queued', 'sent', 'failed', 'bounced') NOT NULL,
    occurred_at DATETIME NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT messages_conversation FOREIGN KEY (conversation_id) REFERENCES conversations (id),
    INDEX messages_conversation_idx (conversation_id, occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS suppressions (
    email VARCHAR(254) PRIMARY KEY,
    reason VARCHAR(32) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Self-perpetuating, same pattern as orders.reconcile: its handler re-enqueues the next run.
INSERT INTO tasks (task_type, category, payload, run_at)
SELECT 'email.ingest', 'fulfillment', '{}', NOW()
WHERE NOT EXISTS (SELECT 1 FROM tasks WHERE task_type = 'email.ingest' AND status IN ('pending', 'running'));
