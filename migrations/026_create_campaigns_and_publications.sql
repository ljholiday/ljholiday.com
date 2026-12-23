-- Phase 12d: campaign management and content production.

CREATE TABLE IF NOT EXISTS campaigns (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    business_id BIGINT UNSIGNED NOT NULL,
    objective_id BIGINT UNSIGNED NOT NULL,
    product_id BIGINT UNSIGNED NULL,
    name VARCHAR(190) NOT NULL,
    acquisition_hypothesis TEXT NOT NULL,
    audience TEXT NULL,
    channels JSON NOT NULL,
    content_strategy TEXT NULL,
    schedule JSON NULL,
    resource_allocation_cents INT UNSIGNED NOT NULL DEFAULT 0,
    success_criteria TEXT NULL,
    status ENUM('draft', 'active', 'paused', 'completed', 'terminated') NOT NULL DEFAULT 'draft',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT campaigns_business FOREIGN KEY (business_id) REFERENCES businesses (id),
    CONSTRAINT campaigns_objective FOREIGN KEY (objective_id) REFERENCES objectives (id),
    CONSTRAINT campaigns_product FOREIGN KEY (product_id) REFERENCES products (id),
    INDEX campaigns_business_status (business_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS campaign_social_accounts (
    campaign_id BIGINT UNSIGNED NOT NULL,
    social_account_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (campaign_id, social_account_id),
    CONSTRAINT campaign_accounts_campaign FOREIGN KEY (campaign_id) REFERENCES campaigns (id) ON DELETE CASCADE,
    CONSTRAINT campaign_accounts_account FOREIGN KEY (social_account_id) REFERENCES social_accounts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS campaign_evaluations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    campaign_id BIGINT UNSIGNED NOT NULL,
    evaluated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    metrics JSON NOT NULL,
    narrative TEXT NOT NULL,
    decision ENUM('continue', 'adjust', 'expand', 'terminate') NOT NULL,
    CONSTRAINT campaign_evaluations_campaign FOREIGN KEY (campaign_id) REFERENCES campaigns (id) ON DELETE CASCADE,
    INDEX campaign_evaluations_campaign_time (campaign_id, evaluated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS social_publications (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    campaign_id BIGINT UNSIGNED NULL,
    social_account_id BIGINT UNSIGNED NOT NULL,
    discovery_id BIGINT UNSIGNED NULL,
    content_type ENUM('post', 'reply', 'media') NOT NULL,
    body TEXT NOT NULL,
    media_refs JSON NULL,
    -- Structural duplicate-prevention for content, distinct from discoveries' own
    -- (platform_key, external_post_id) uniqueness: this stops the same drafted content from
    -- being queued twice for the same account, before anything is ever sent.
    dedup_key VARCHAR(190) NOT NULL,
    external_post_id VARCHAR(255) NULL,
    external_url VARCHAR(500) NULL,
    status ENUM('queued', 'published', 'failed', 'uncertain') NOT NULL DEFAULT 'queued',
    last_error TEXT NULL,
    published_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT social_publications_campaign FOREIGN KEY (campaign_id) REFERENCES campaigns (id),
    CONSTRAINT social_publications_account FOREIGN KEY (social_account_id) REFERENCES social_accounts (id),
    CONSTRAINT social_publications_discovery FOREIGN KEY (discovery_id) REFERENCES discoveries (id),
    UNIQUE KEY social_publications_dedup (social_account_id, dedup_key),
    INDEX social_publications_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
