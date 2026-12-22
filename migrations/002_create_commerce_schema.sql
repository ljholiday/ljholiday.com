-- Orders, payment reversals (refunds/disputes) and checkout abuse limits,
-- shared across every product that sells through Stripe Checkout.

CREATE TABLE IF NOT EXISTS orders (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    access_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    product_id BIGINT UNSIGNED NOT NULL,
    session_id VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL UNIQUE,
    payment_intent VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL UNIQUE,
    email VARCHAR(254) NULL,
    amount_total_cents INT UNSIGNED NULL,
    currency CHAR(3) NOT NULL DEFAULT 'usd',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    paid_at DATETIME NULL,
    reconcile_at DATETIME NULL,
    downloads INT UNSIGNED NOT NULL DEFAULT 0,
    CONSTRAINT orders_product FOREIGN KEY (product_id) REFERENCES products (id),
    INDEX orders_product (product_id),
    INDEX orders_reconcile_queue (paid_at, reconcile_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_reversals (
    payment_intent VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    order_id BIGINT UNSIGNED NOT NULL,
    reason VARCHAR(32) NOT NULL,
    amount_cents INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT order_reversals_order FOREIGN KEY (order_id) REFERENCES orders (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS checkout_rate_limits (
    bucket CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    hour_start DATETIME NOT NULL,
    hits INT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (bucket, hour_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A self-perpetuating recurring task: its handler re-enqueues the next run when it finishes.
INSERT INTO tasks (task_type, category, payload, run_at)
SELECT 'orders.reconcile', 'fulfillment', '{}', NOW()
WHERE NOT EXISTS (SELECT 1 FROM tasks WHERE task_type = 'orders.reconcile' AND status IN ('pending', 'running'));
