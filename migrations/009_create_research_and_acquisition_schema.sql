-- Evidence from real external research, and the prospective customers discovered from it --
-- the grounding that lets opportunity discovery and customer acquisition be more than the
-- model inventing both out of nothing.

CREATE TABLE IF NOT EXISTS research_evidence (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    objective_id BIGINT UNSIGNED NULL,
    query VARCHAR(500) NOT NULL,
    provider VARCHAR(64) NOT NULL,
    source_url VARCHAR(2048) NOT NULL,
    title VARCHAR(500) NOT NULL,
    snippet TEXT NOT NULL,
    retrieved_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT research_evidence_objective FOREIGN KEY (objective_id) REFERENCES objectives (id),
    INDEX research_evidence_objective_idx (objective_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per email, globally -- never per product -- so acquisition history is naturally
-- coordinated across every product: a prospect already discovered, qualified or contacted
-- under one objective is the same row a different objective's research would otherwise
-- rediscover, and contacted_at makes a second contact attempt structurally impossible.
CREATE TABLE IF NOT EXISTS prospects (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(255) NOT NULL,
    channel VARCHAR(32) NOT NULL DEFAULT 'email',
    research_evidence_id BIGINT UNSIGNED NOT NULL,
    rationale TEXT NOT NULL,
    status ENUM('discovered', 'qualified', 'contacted', 'disqualified') NOT NULL DEFAULT 'discovered',
    qualification_rationale TEXT NULL,
    contacted_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT prospects_evidence FOREIGN KEY (research_evidence_id) REFERENCES research_evidence (id),
    UNIQUE KEY prospects_email_unique (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A provider call that never produced an HTTP response at all (a timeout, a dropped
-- connection) leaves billing genuinely uncertain -- the request may or may not have reached
-- the provider and been charged. Such a proposal is never settled to a guessed cost; it stays
-- 'uncertain', still counted at its full worst-case reservation against both budget ceilings,
-- until the owner reconciles it against the provider's own billing record.
ALTER TABLE agent_proposals
    MODIFY COLUMN status ENUM('proposed', 'rejected', 'executed', 'failed', 'uncertain') NOT NULL DEFAULT 'proposed';
