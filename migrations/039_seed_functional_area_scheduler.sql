-- Issue #81: one shared scheduler replaces the five independently self-perpetuating
-- agent.reason.<area> tasks. Delete their pending rows (nothing dispatches that task type
-- any more) and seed the one scheduler task the same way every other self-perpetuating task
-- has been seeded all session.
DELETE FROM tasks
WHERE task_type IN (
    'agent.reason.acquisition', 'agent.reason.market_research', 'agent.reason.product_development',
    'agent.reason.business_strategy', 'agent.reason.site_maintenance'
) AND status = 'pending';

INSERT INTO tasks (task_type, category, payload, run_at)
SELECT 'agent.reason.scheduler', 'discretionary', '{}', NOW()
WHERE NOT EXISTS (SELECT 1 FROM tasks WHERE task_type = 'agent.reason.scheduler' AND status IN ('pending', 'running'));
