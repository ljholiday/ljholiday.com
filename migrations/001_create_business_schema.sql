-- Product registry, transaction ledger, task queue, activity history and
-- operational settings for the LJHoliday business operator.

CREATE TABLE IF NOT EXISTS products (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    slug VARCHAR(64) NOT NULL UNIQUE,
    name VARCHAR(255) NOT NULL,
    product_type VARCHAR(32) NOT NULL,
    status ENUM('draft', 'published', 'retired') NOT NULL DEFAULT 'draft',
    metadata JSON NULL,
    published_at DATETIME NULL,
    retired_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX products_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ledger_entries (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    product_id BIGINT UNSIGNED NULL,
    entry_type ENUM('revenue', 'expense') NOT NULL,
    amount_cents INT UNSIGNED NOT NULL,
    currency CHAR(3) NOT NULL DEFAULT 'usd',
    description VARCHAR(255) NOT NULL,
    source VARCHAR(32) NOT NULL DEFAULT 'manual',
    external_reference VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL UNIQUE,
    occurred_at DATETIME NOT NULL,
    recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT ledger_entries_product FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE SET NULL,
    INDEX ledger_product_type (product_id, entry_type),
    INDEX ledger_occurred (occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tasks (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    task_type VARCHAR(64) NOT NULL,
    category ENUM('fulfillment', 'discretionary') NOT NULL DEFAULT 'discretionary',
    payload JSON NOT NULL,
    status ENUM('pending', 'running', 'done', 'failed') NOT NULL DEFAULT 'pending',
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    max_attempts TINYINT UNSIGNED NOT NULL DEFAULT 5,
    run_at DATETIME NOT NULL,
    locked_at DATETIME NULL,
    last_error TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX tasks_dispatch_queue (status, run_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS activity_log (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    category VARCHAR(32) NOT NULL,
    subject_type VARCHAR(64) NULL,
    subject_id VARCHAR(64) NULL,
    level ENUM('info', 'warning', 'error') NOT NULL DEFAULT 'info',
    summary VARCHAR(500) NOT NULL,
    detail JSON NULL,
    requires_owner_attention TINYINT(1) NOT NULL DEFAULT 0,
    INDEX activity_category (category, occurred_at),
    INDEX activity_owner_attention (requires_owner_attention, occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS operational_settings (
    setting_key VARCHAR(64) PRIMARY KEY,
    setting_value VARCHAR(255) NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO operational_settings (setting_key, setting_value) VALUES ('suspended', 'false');
