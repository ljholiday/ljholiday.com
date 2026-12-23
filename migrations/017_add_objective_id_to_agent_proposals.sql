-- Which objective (if any) a proposal was reasoning about, so a reasoning cycle can see and
-- detect repetition in its own objective's real history, never another objective's -- an
-- ad-hoc agent:act call (no objective) leaves this NULL.
ALTER TABLE agent_proposals
    ADD COLUMN objective_id BIGINT UNSIGNED NULL AFTER task_type,
    ADD CONSTRAINT agent_proposals_objective FOREIGN KEY (objective_id) REFERENCES objectives (id),
    ADD INDEX agent_proposals_objective_idx (objective_id);
