-- Issue #83: engineering becomes a sixth weighted functional area, able to carry one open
-- ticket through investigation, a patch, a test run, a PR, a merge and a deploy, tracked here
-- only as which job is currently outstanding on which queue -- the job's own live status is
-- always read fresh from the registry (EngineeringRegistryClient), never cached stale here.
ALTER TABLE engineering_tickets
    ADD COLUMN stage VARCHAR(32) NOT NULL DEFAULT 'open' AFTER status,
    ADD COLUMN sandbox_job_id BIGINT UNSIGNED NULL AFTER stage,
    ADD COLUMN deploy_job_id BIGINT UNSIGNED NULL AFTER sandbox_job_id,
    ADD COLUMN pr_number INT UNSIGNED NULL AFTER deploy_job_id,
    ADD COLUMN last_job_note TEXT NULL AFTER pr_number;

INSERT INTO functional_areas (area_key, label, weight_percent) VALUES
    ('engineering', 'Engineering', 10.00);
