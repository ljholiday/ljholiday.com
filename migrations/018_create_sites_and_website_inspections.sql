-- Declarative, agent-authored public presentation: real sites and pages under their own
-- directories, and the structured + visual record of inspecting a URL (its own published
-- work, or a competitor's). Content is always data here, never application code -- a
-- deterministic renderer turns a validated spec into markup, the model never writes HTML.

CREATE TABLE IF NOT EXISTS sites (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    slug VARCHAR(80) NOT NULL,
    name VARCHAR(255) NOT NULL,
    theme_key VARCHAR(32) NOT NULL DEFAULT 'minimal',
    nav JSON NOT NULL,
    status ENUM('draft', 'published', 'retired') NOT NULL DEFAULT 'draft',
    -- The permanent storefront site (slug 'website') seeded on first use by
    -- SiteRepository::findOrCreatePermanentWebsiteSite(): always published, never retireable,
    -- and the only site whose pages hold a presentation skin rather than full page sections --
    -- it already has its own dedicated controller, routes and real commerce logic.
    is_permanent TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY sites_slug_unique (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_pages (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    site_id BIGINT UNSIGNED NOT NULL,
    slug VARCHAR(80) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT site_pages_site FOREIGN KEY (site_id) REFERENCES sites (id),
    UNIQUE KEY site_pages_site_slug_unique (site_id, slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Insert-only, never updated or deleted: a page's "current" content is simply its highest
-- version_number row, and rollback (revert_site_page) is just inserting a new version whose
-- spec copies an older one's -- full history always stays on file, by construction, with no
-- separate "is_current" flag that could ever fall out of sync with reality.
CREATE TABLE IF NOT EXISTS site_page_versions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    site_page_id BIGINT UNSIGNED NOT NULL,
    version_number INT UNSIGNED NOT NULL,
    spec JSON NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT site_page_versions_page FOREIGN KEY (site_page_id) REFERENCES site_pages (id),
    UNIQUE KEY site_page_versions_page_version_unique (site_page_id, version_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A WebsiteInspector (PageSpeed Insights/Lighthouse) call against a URL the agent names --
-- its own public pages or a competitor's. reviewed_at is set once a reasoning cycle has
-- actually attached this inspection's screenshot to a call for the model to see; only
-- unreviewed rows are attached, so the same screenshot's image-token cost is never paid twice.
CREATE TABLE IF NOT EXISTS website_inspections (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    objective_id BIGINT UNSIGNED NULL,
    url VARCHAR(2048) NOT NULL,
    target ENUM('self', 'competitor') NOT NULL,
    status ENUM('fetched', 'failed') NOT NULL,
    scores JSON NULL,
    issues JSON NULL,
    screenshot_data_uri LONGTEXT NULL,
    reviewed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT website_inspections_objective FOREIGN KEY (objective_id) REFERENCES objectives (id),
    INDEX website_inspections_objective_idx (objective_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
