-- Tracks each objective's own consecutive scheduled-reasoning failure streak and the real
-- reason for the most recent one, so AgentReasoningHandler can automatically block an
-- objective after repeated failures (preventing further spend on it) and the admin dashboard
-- can show owners why, without inferring either from activity_log text.
ALTER TABLE objectives
    ADD COLUMN consecutive_failure_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER last_reasoned_at,
    ADD COLUMN last_failure_reason TEXT NULL AFTER consecutive_failure_count;
