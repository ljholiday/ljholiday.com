-- Self-perpetuating, same pattern as orders.reconcile and email.ingest: its handler
-- re-enqueues the next run, so only this one seed row is needed.
INSERT INTO tasks (task_type, category, payload, run_at)
SELECT 'shelfpress.reconcile', 'fulfillment', '{}', NOW()
WHERE NOT EXISTS (SELECT 1 FROM tasks WHERE task_type = 'shelfpress.reconcile' AND status IN ('pending', 'running'));
