-- Phase 13e: the hourly cheap-tier discovery triage sweep. Seeded once, the same way every
-- other self-perpetuating task is seeded.
INSERT INTO tasks (task_type, category, payload, run_at)
SELECT 'acquisition.discovery_triage', 'discretionary', '{}', NOW()
WHERE NOT EXISTS (SELECT 1 FROM tasks WHERE task_type = 'acquisition.discovery_triage' AND status IN ('pending', 'running'));
