-- Persistent business objectives and the opportunities proposed under them, plus the
-- total lifetime operating-capital ceiling across every spending category.

CREATE TABLE IF NOT EXISTS objectives (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    description TEXT NOT NULL,
    status ENUM('active', 'completed', 'blocked') NOT NULL DEFAULT 'active',
    priority INT NOT NULL DEFAULT 0,
    last_reasoned_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS opportunities (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    objective_id BIGINT UNSIGNED NULL,
    description TEXT NOT NULL,
    evaluation_score TINYINT UNSIGNED NULL,
    evaluation_rationale TEXT NULL,
    status ENUM('proposed', 'approved', 'rejected') NOT NULL DEFAULT 'proposed',
    product_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT opportunities_objective FOREIGN KEY (objective_id) REFERENCES objectives (id),
    CONSTRAINT opportunities_product FOREIGN KEY (product_id) REFERENCES products (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The $100 total authorized operating capital, across AI inference cost and every ledger
-- expense together -- not the daily AI budget, which is a separate, narrower pacing limit.
INSERT INTO operational_settings (setting_key, setting_value)
SELECT 'total_operating_capital_cents', '10000'
WHERE NOT EXISTS (SELECT 1 FROM operational_settings WHERE setting_key = 'total_operating_capital_cents');

-- Self-perpetuating, same pattern as orders.reconcile and email.ingest: its handler
-- re-enqueues the next run, so scheduled autonomous reasoning needs only this one seed row.
INSERT INTO tasks (task_type, category, payload, run_at)
SELECT 'agent.reason', 'discretionary', '{}', NOW()
WHERE NOT EXISTS (SELECT 1 FROM tasks WHERE task_type = 'agent.reason' AND status IN ('pending', 'running'));
