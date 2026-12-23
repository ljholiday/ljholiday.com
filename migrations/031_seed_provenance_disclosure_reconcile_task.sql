-- Self-perpetuating, same pattern as shelfpress.reconcile: its handler re-enqueues the next
-- run, so only this one seed row is needed.
INSERT INTO tasks (task_type, category, payload, run_at)
SELECT 'provenance_disclosure.reconcile', 'fulfillment', '{}', NOW()
WHERE NOT EXISTS (SELECT 1 FROM tasks WHERE task_type = 'provenance_disclosure.reconcile' AND status IN ('pending', 'running'));
