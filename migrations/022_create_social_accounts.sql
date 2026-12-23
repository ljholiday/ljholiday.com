-- Phase 12b: the platform-independent social account registry. Credentials themselves live
-- only in .env (credential_env_ref names the variable; the secret itself is never stored,
-- logged, or placed in agent/reasoning context) -- this table holds account metadata and
-- operational state only, mirroring how Stripe/AI/search credentials are already kept out of
-- the database entirely in this codebase.

CREATE TABLE IF NOT EXISTS social_accounts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    identity_id BIGINT UNSIGNED NOT NULL,
    business_id BIGINT UNSIGNED NOT NULL,
    platform_key VARCHAR(32) NOT NULL,
    display_handle VARCHAR(190) NOT NULL,
    credential_env_ref VARCHAR(128) NULL,
    status ENUM('active', 'needs_reauth', 'rate_limited', 'suspended', 'disabled') NOT NULL DEFAULT 'disabled',
    last_verified_at DATETIME NULL,
    last_error TEXT NULL,
    rate_limit_reset_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT social_accounts_identity FOREIGN KEY (identity_id) REFERENCES identities (id),
    CONSTRAINT social_accounts_business FOREIGN KEY (business_id) REFERENCES businesses (id),
    UNIQUE KEY social_accounts_platform_handle (platform_key, business_id, display_handle),
    INDEX social_accounts_status (status),
    INDEX social_accounts_business_platform (business_id, platform_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
