-- Backs the admin dashboard's login rate limiting: a sliding window of recent failures per
-- address, counted and pruned entirely within LoginAttemptRepository, with no separate
-- scheduled housekeeping task needed for a table this small and self-bounding.
CREATE TABLE IF NOT EXISTS admin_login_attempts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ip_address VARCHAR(45) NOT NULL,
    succeeded TINYINT(1) NOT NULL,
    occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX admin_login_attempts_ip_time (ip_address, occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
