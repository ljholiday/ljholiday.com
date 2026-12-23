-- Two closed, general-purpose mechanisms, neither specific to any one product:
--
-- 1. A product's own commercial presentation -- headline, description, highlights -- separate
--    from its core identity row (slug/name/type/price/deliverable) and insert-only versioned,
--    exactly like site_page_versions, so every product the agent ever creates can carry real
--    sales copy, not just a name and a price.
-- 2. A durable queue the business agent uses to report a technical limitation directly, so an
--    engineering process can receive, prioritize and resolve it without the owner copying
--    text between agents.

-- Insert-only, never updated or deleted: a product's "current" presentation is its highest
-- version_number row; revert_product_presentation is just inserting a new version whose spec
-- copies an older one's -- full history always stays on file.
CREATE TABLE IF NOT EXISTS product_presentation_versions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    product_id BIGINT UNSIGNED NOT NULL,
    version_number INT UNSIGNED NOT NULL,
    spec JSON NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT product_presentation_versions_product FOREIGN KEY (product_id) REFERENCES products (id),
    UNIQUE KEY product_presentation_versions_product_version_unique (product_id, version_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS engineering_tickets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    objective_id BIGINT UNSIGNED NULL,
    description VARCHAR(2000) NOT NULL,
    evidence TEXT NULL,
    -- A fixed-length hash of the normalized description, used only to refuse a near-duplicate
    -- report while an equivalent ticket is still open -- never shown to anyone, never the
    -- ticket's own identity.
    dedup_key CHAR(64) NOT NULL,
    status ENUM('open', 'resolved') NOT NULL DEFAULT 'open',
    resolution_summary VARCHAR(2000) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    resolved_at DATETIME NULL,
    CONSTRAINT engineering_tickets_objective FOREIGN KEY (objective_id) REFERENCES objectives (id),
    INDEX engineering_tickets_status (status, created_at),
    INDEX engineering_tickets_dedup (dedup_key, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
