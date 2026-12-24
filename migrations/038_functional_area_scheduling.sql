-- Issue #81: replace the fixed daily-dollar-share concept with a scheduling weight (Smooth
-- Weighted Round Robin), and carry the SWRR algorithm's own running state. The column's
-- values (45/20/20/10/5) are unchanged -- only what they mean changes, from a percentage of
-- a dollar budget to a relative scheduling weight.
ALTER TABLE functional_areas
    CHANGE COLUMN allocation_percent weight_percent DECIMAL(5,2) NOT NULL,
    ADD COLUMN current_weight DECIMAL(12,4) NOT NULL DEFAULT 0 AFTER weight_percent;

-- Real compute time for a call, measured separately from dollar cost so a free or
-- heavily-cached call is never mistaken for zero effort.
ALTER TABLE agent_proposals
    ADD COLUMN duration_ms INT UNSIGNED NOT NULL DEFAULT 0 AFTER cost_cents;
