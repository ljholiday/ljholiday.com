-- Phase 13d: a free, scheduled social-listening sweep, independent of acquisition's own
-- reasoning cycle. Seeded once, the same way every other self-perpetuating task is seeded.
INSERT INTO tasks (task_type, category, payload, run_at)
SELECT 'social.listening_sweep', 'discretionary', '{}', NOW()
WHERE NOT EXISTS (SELECT 1 FROM tasks WHERE task_type = 'social.listening_sweep' AND status IN ('pending', 'running'));
