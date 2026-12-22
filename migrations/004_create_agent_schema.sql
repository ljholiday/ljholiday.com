-- Every proposal the agent's AI provider makes, whether or not it was ever executed: the
-- cost/usage accounting and audit trail for Phase 4's reasoning/execution split.

CREATE TABLE IF NOT EXISTS agent_proposals (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    task_type VARCHAR(64) NOT NULL,
    context JSON NOT NULL,
    action_type VARCHAR(32) NULL,
    action_payload JSON NULL,
    rationale TEXT NULL,
    provider VARCHAR(64) NOT NULL,
    model VARCHAR(64) NOT NULL,
    prompt_tokens INT UNSIGNED NOT NULL DEFAULT 0,
    completion_tokens INT UNSIGNED NOT NULL DEFAULT 0,
    cost_cents INT UNSIGNED NOT NULL DEFAULT 0,
    status ENUM('proposed', 'rejected', 'executed', 'failed') NOT NULL DEFAULT 'proposed',
    rejection_reason VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    decided_at DATETIME NULL,
    INDEX agent_proposals_created_idx (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
