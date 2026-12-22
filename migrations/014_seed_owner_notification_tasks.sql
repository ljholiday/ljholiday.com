-- Owner reporting (OwnerNotificationService/OwnerNotificationHandlers): recurring, self-
-- perpetuating tasks, same pattern as agent.reason and orders.reconcile. Deliberately
-- 'fulfillment', not 'discretionary': Dispatcher::runLocked() holds discretionary tasks while
-- suspended, but owner visibility into the business's state is exactly what the owner needs
-- while deciding whether to resume, not a commercial decision that suspension should block.
INSERT INTO tasks (task_type, category, payload, run_at)
SELECT 'owner_notification.six_hourly', 'fulfillment', '{}', NOW()
WHERE NOT EXISTS (SELECT 1 FROM tasks WHERE task_type = 'owner_notification.six_hourly' AND status IN ('pending', 'running'));

INSERT INTO tasks (task_type, category, payload, run_at)
SELECT 'owner_notification.daily', 'fulfillment', '{}', NOW()
WHERE NOT EXISTS (SELECT 1 FROM tasks WHERE task_type = 'owner_notification.daily' AND status IN ('pending', 'running'));
