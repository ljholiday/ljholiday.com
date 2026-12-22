-- Cached input tokens were always computed for pricing but never persisted, on a settled call
-- or a failed one -- added so the real usage a provider actually reported is never discarded.
ALTER TABLE agent_proposals
    ADD COLUMN cached_tokens INT UNSIGNED NOT NULL DEFAULT 0 AFTER completion_tokens;
