-- Phase 12e: conversation management. Mirrors the shape ConversationRepository/MessageRepository
-- already use for email threads, applied to social replies only.

CREATE TABLE IF NOT EXISTS social_conversations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    business_id BIGINT UNSIGNED NOT NULL,
    social_account_id BIGINT UNSIGNED NOT NULL,
    discovery_id BIGINT UNSIGNED NULL,
    platform_key VARCHAR(40) NOT NULL,
    external_thread_id VARCHAR(255) NOT NULL,
    counterpart_handle VARCHAR(190) NOT NULL,
    status ENUM('open', 'awaiting_reply', 'declined', 'closed', 'converted') NOT NULL DEFAULT 'open',
    last_interaction_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    declined_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT social_conversations_business FOREIGN KEY (business_id) REFERENCES businesses (id),
    CONSTRAINT social_conversations_account FOREIGN KEY (social_account_id) REFERENCES social_accounts (id),
    CONSTRAINT social_conversations_discovery FOREIGN KEY (discovery_id) REFERENCES discoveries (id),
    UNIQUE KEY social_conversations_thread (social_account_id, external_thread_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS social_messages (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    conversation_id BIGINT UNSIGNED NOT NULL,
    direction ENUM('inbound', 'outbound') NOT NULL,
    external_message_id VARCHAR(255) NULL,
    social_publication_id BIGINT UNSIGNED NULL,
    body TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT social_messages_conversation FOREIGN KEY (conversation_id) REFERENCES social_conversations (id) ON DELETE CASCADE,
    CONSTRAINT social_messages_publication FOREIGN KEY (social_publication_id) REFERENCES social_publications (id),
    INDEX social_messages_conversation_time (conversation_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
