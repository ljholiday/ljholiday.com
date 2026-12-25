-- Issue #85's audit (findings C and D, filed as corrective issue #88): neither a campaign
-- evaluation nor an engineering ticket resolution persisted anything to compare a correction's
-- outcome against. These columns let both be checked against a real, numeric before/after
-- value instead of a free-text claim.

ALTER TABLE campaign_evaluations
    ADD COLUMN primary_metric_value DECIMAL(18, 4) NOT NULL DEFAULT 0 AFTER metrics;

ALTER TABLE campaigns
    ADD COLUMN consecutive_no_improvement_evaluations SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER status;

ALTER TABLE engineering_tickets
    ADD COLUMN expected_metric_name VARCHAR(190) NULL AFTER evidence,
    ADD COLUMN baseline_metric_value DECIMAL(18, 4) NULL AFTER expected_metric_name,
    ADD COLUMN baseline_captured_at DATETIME NULL AFTER baseline_metric_value,
    ADD COLUMN verified_metric_value DECIMAL(18, 4) NULL AFTER resolution_summary,
    ADD COLUMN verified_at DATETIME NULL AFTER verified_metric_value,
    ADD COLUMN verification_outcome ENUM('effective', 'ineffective') NULL AFTER verified_at;
