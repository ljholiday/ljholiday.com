-- Phase 13: each business function (acquisition, market research, product development,
-- business strategy, site maintenance) gets its own persistent reasoning schedule, failure
-- streak and share of the daily AI budget, replacing the single cross-objective reasoning
-- loop's "whatever the model picks" allocation with one the business can see and adjust.
CREATE TABLE IF NOT EXISTS functional_areas (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    area_key VARCHAR(32) NOT NULL UNIQUE,
    label VARCHAR(100) NOT NULL,
    allocation_percent DECIMAL(5,2) NOT NULL,
    last_reasoned_at DATETIME NULL,
    consecutive_failure_count INT UNSIGNED NOT NULL DEFAULT 0,
    last_failure_reason TEXT NULL,
    last_reallocated_at DATETIME NULL,
    last_reallocation_rationale TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO functional_areas (area_key, label, allocation_percent) VALUES
    ('acquisition', 'Customer acquisition', 45.00),
    ('market_research', 'Market research', 20.00),
    ('product_development', 'Product development', 20.00),
    ('business_strategy', 'Business strategy', 10.00),
    ('site_maintenance', 'Site maintenance', 5.00);
