-- Phase 13: which business function a proposal belongs to, and which model tier actually
-- produced it -- two independent breakdowns of the same spend. Nullable and never backfilled:
-- a proposal made before this column existed genuinely has no functional area or tier on
-- record, which is a true fact about it, not a gap to guess at.
ALTER TABLE agent_proposals
    ADD COLUMN functional_area VARCHAR(32) NULL AFTER task_type,
    ADD COLUMN model_tier VARCHAR(16) NULL AFTER provider,
    ADD INDEX agent_proposals_functional_area_idx (functional_area),
    ADD INDEX agent_proposals_model_tier_idx (model_tier);
