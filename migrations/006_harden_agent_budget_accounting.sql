-- Cost must survive many small fractional-cent charges without rounding to zero, and the
-- reservation window needs a cheap index to sum quickly under the budget lock.
ALTER TABLE agent_proposals
    MODIFY COLUMN cost_cents DECIMAL(12, 4) UNSIGNED NOT NULL DEFAULT 0;

CREATE INDEX agent_proposals_status_created_idx ON agent_proposals (status, created_at);
