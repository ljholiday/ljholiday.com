-- Phase 13: the single cross-objective agent.reason loop is retired, replaced by one
-- independently-scheduled task per functional area. Remove any pending/running agent.reason
-- row first -- its handler no longer exists, and an unregistered task_type is marked failed
-- with an owner notification, which this avoids entirely -- then seed the five new tasks the
-- same way agent.reason itself was originally seeded: once, only if nothing of that type is
-- already pending or running.
DELETE FROM tasks WHERE task_type = 'agent.reason' AND status IN ('pending', 'running');

INSERT INTO tasks (task_type, category, payload, run_at)
SELECT 'agent.reason.acquisition', 'discretionary', '{}', NOW()
WHERE NOT EXISTS (SELECT 1 FROM tasks WHERE task_type = 'agent.reason.acquisition' AND status IN ('pending', 'running'));

INSERT INTO tasks (task_type, category, payload, run_at)
SELECT 'agent.reason.market_research', 'discretionary', '{}', NOW()
WHERE NOT EXISTS (SELECT 1 FROM tasks WHERE task_type = 'agent.reason.market_research' AND status IN ('pending', 'running'));

INSERT INTO tasks (task_type, category, payload, run_at)
SELECT 'agent.reason.product_development', 'discretionary', '{}', NOW()
WHERE NOT EXISTS (SELECT 1 FROM tasks WHERE task_type = 'agent.reason.product_development' AND status IN ('pending', 'running'));

INSERT INTO tasks (task_type, category, payload, run_at)
SELECT 'agent.reason.business_strategy', 'discretionary', '{}', NOW()
WHERE NOT EXISTS (SELECT 1 FROM tasks WHERE task_type = 'agent.reason.business_strategy' AND status IN ('pending', 'running'));

INSERT INTO tasks (task_type, category, payload, run_at)
SELECT 'agent.reason.site_maintenance', 'discretionary', '{}', NOW()
WHERE NOT EXISTS (SELECT 1 FROM tasks WHERE task_type = 'agent.reason.site_maintenance' AND status IN ('pending', 'running'));
