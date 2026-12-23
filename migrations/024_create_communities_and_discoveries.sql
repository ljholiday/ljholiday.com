-- Phase 12c: continuous social listening and community intelligence.

CREATE TABLE IF NOT EXISTS communities (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    platform_key VARCHAR(32) NOT NULL,
    community_key VARCHAR(190) NOT NULL,
    business_id BIGINT UNSIGNED NULL,
    purpose TEXT NULL,
    audience TEXT NULL,
    rules TEXT NULL,
    commercial_participation_restrictions TEXT NULL,
    designated_promotional_opportunities TEXT NULL,
    relevant_subjects JSON NULL,
    last_moderator_feedback TEXT NULL,
    status ENUM('active', 'avoid', 'archived') NOT NULL DEFAULT 'active',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT communities_business FOREIGN KEY (business_id) REFERENCES businesses (id),
    UNIQUE KEY communities_platform_key (platform_key, community_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS discoveries (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    business_id BIGINT UNSIGNED NOT NULL,
    objective_id BIGINT UNSIGNED NULL,
    platform_key VARCHAR(32) NOT NULL,
    community_id BIGINT UNSIGNED NULL,
    external_post_id VARCHAR(255) NOT NULL,
    external_url VARCHAR(500) NOT NULL,
    author_handle VARCHAR(190) NULL,
    published_at DATETIME NULL,
    expressed_problem TEXT NULL,
    commercial_relevance ENUM('none', 'low', 'medium', 'high') NULL,
    purchase_intent ENUM('none', 'low', 'medium', 'high') NULL,
    applicable_rules TEXT NULL,
    potential_response TEXT NULL,
    status ENUM('new', 'evaluated', 'responded', 'skipped', 'irrelevant') NOT NULL DEFAULT 'new',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT discoveries_business FOREIGN KEY (business_id) REFERENCES businesses (id),
    CONSTRAINT discoveries_objective FOREIGN KEY (objective_id) REFERENCES objectives (id),
    CONSTRAINT discoveries_community FOREIGN KEY (community_id) REFERENCES communities (id),
    -- The structural duplicate-prevention the owner's mandate asks for: the same real post,
    -- on the same platform, is never inserted or evaluated twice.
    UNIQUE KEY discoveries_platform_post (platform_key, external_post_id),
    INDEX discoveries_business_status (business_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
