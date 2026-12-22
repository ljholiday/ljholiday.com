-- A billable provider call made outside any agent_proposals task -- a manual or diagnostic
-- verification against a real AI or search provider, the kind bin/console model:diagnostic and
-- administrative:record make -- is still real spend against total_operating_capital_cents. It
-- cannot be an agent_proposals row (there is no task, action or rationale to put there) and
-- cannot be a ledger_entries row (amount_cents there is whole cents; provider usage is billed
-- in fractional cents). This table exists so such a call is recorded exactly once, with the
-- same sub-cent precision agent_proposals.cost_cents already uses, rather than either being
-- lost or forcing a fabricated proposal/ledger entry to hold it.
CREATE TABLE IF NOT EXISTS administrative_expenses (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    provider VARCHAR(32) NOT NULL,
    model VARCHAR(64) NULL,
    description VARCHAR(255) NOT NULL,
    prompt_tokens INT UNSIGNED NOT NULL DEFAULT 0,
    completion_tokens INT UNSIGNED NOT NULL DEFAULT 0,
    -- 'estimated' is a worst-case figure reserved before the real call is made or before its
    -- real outcome is known; 'confirmed' is the provider's own actually-billed amount.
    -- Everything here counts toward total_operating_capital_cents regardless of status, the
    -- same discipline agent_proposals already applies to an unsettled reservation.
    status ENUM('estimated', 'confirmed') NOT NULL DEFAULT 'estimated',
    cost_cents DECIMAL(12, 4) UNSIGNED NOT NULL DEFAULT 0,
    occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX administrative_expenses_status_idx (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
