-- Retrieval and evaluation of original sources: a search result's title/snippet alone is the
-- search engine's own claim about a page, not the page itself. retrieval_status/retrieved_excerpt
-- record whether the source was actually fetched, so a commercial decision can be gated on real
-- content, not an unverified listing.
ALTER TABLE research_evidence
    ADD COLUMN retrieval_status ENUM('pending', 'fetched', 'failed') NOT NULL DEFAULT 'pending' AFTER snippet,
    ADD COLUMN retrieved_excerpt MEDIUMTEXT NULL AFTER retrieval_status;

-- Which evidence actually backed an opportunity's approval -- an auditable record of what was
-- evaluated, not just that an evaluation happened.
ALTER TABLE opportunities
    ADD COLUMN evidence_ids JSON NULL AFTER evaluation_rationale;

-- Prospect authorization, independent of whatever rationale text the model wrote: the specific
-- approved opportunity contact is permitted for (permitted purpose), the evidence source it came
-- from (source), and the exact phrase in that source's own retrieved content that constitutes an
-- actual invitation to be contacted (contact invitation) -- all three checked in code against
-- real rows before a prospect can ever be discovered, not trusted from the proposal's prose.
ALTER TABLE prospects
    ADD COLUMN opportunity_id BIGINT UNSIGNED NULL AFTER research_evidence_id,
    ADD COLUMN source_url VARCHAR(2048) NULL AFTER opportunity_id,
    ADD COLUMN contact_invitation_signal VARCHAR(100) NULL AFTER source_url,
    ADD CONSTRAINT prospects_opportunity FOREIGN KEY (opportunity_id) REFERENCES opportunities (id);

-- A fresh installation must default to suspended, with discretionary external activity
-- disabled, until the owner explicitly activates each capability.
UPDATE operational_settings SET setting_value = 'true' WHERE setting_key = 'suspended';

INSERT INTO operational_settings (setting_key, setting_value)
SELECT 'ai_daily_budget_cents', '0'
WHERE NOT EXISTS (SELECT 1 FROM operational_settings WHERE setting_key = 'ai_daily_budget_cents');

-- Independent activation controls: research and publication are each off by default,
-- separately from suspension and from each other, so resuming discretionary activity alone
-- never implies either is authorized.
INSERT INTO operational_settings (setting_key, setting_value)
SELECT 'research_enabled', 'false'
WHERE NOT EXISTS (SELECT 1 FROM operational_settings WHERE setting_key = 'research_enabled');

INSERT INTO operational_settings (setting_key, setting_value)
SELECT 'publication_enabled', 'false'
WHERE NOT EXISTS (SELECT 1 FROM operational_settings WHERE setting_key = 'publication_enabled');
