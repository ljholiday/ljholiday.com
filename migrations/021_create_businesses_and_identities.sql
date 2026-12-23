-- Phase 12a: multi-business foundation. Every business LJHoliday operates (its own, plus a
-- registry entry for each other business whose acquisition this engine measures) gets one row
-- here; every other acquisition table scopes to business_id. Existing single-business data
-- (products, objectives) is backfilled to the "ljholiday" row so nothing already built changes
-- behavior.

CREATE TABLE IF NOT EXISTS businesses (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    slug VARCHAR(64) NOT NULL UNIQUE,
    name VARCHAR(255) NOT NULL,
    website_url VARCHAR(255) NOT NULL,
    brand_voice TEXT NULL,
    value_proposition TEXT NULL,
    -- Whether this engine has a real, locally-reconcilable integration with the business's own
    -- application (Shelfpress and, once Phase 12f lands, Provenance Disclosure) versus a
    -- registry-only entry with no local commerce integration of its own.
    has_local_integration TINYINT(1) NOT NULL DEFAULT 0,
    status ENUM('active', 'archived') NOT NULL DEFAULT 'active',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO businesses (slug, name, website_url, has_local_integration, status) VALUES
    ('ljholiday', 'LJHoliday', 'https://ljholiday.com', 1, 'active'),
    ('shelfpress', 'Shelfpress', 'https://shelfpress.ljholiday.com', 1, 'active'),
    ('provenance_disclosure', 'Provenance Disclosure', 'https://provenancedisclosure.com', 0, 'active');

UPDATE businesses SET value_proposition = 'Signed, formal AI-use disclosure documents for authors and publishers; free and paid tiers.'
    WHERE slug = 'provenance_disclosure';

ALTER TABLE products ADD COLUMN business_id BIGINT UNSIGNED NULL AFTER id;
-- The existing "shelfpress" redirect product *is* the Shelfpress business's own offering,
-- surfaced through the shared storefront; every other existing product predates multi-business
-- support and was always LJHoliday's own.
UPDATE products SET business_id = (SELECT id FROM businesses WHERE slug = 'shelfpress') WHERE slug = 'shelfpress';
UPDATE products SET business_id = (SELECT id FROM businesses WHERE slug = 'ljholiday') WHERE business_id IS NULL;
ALTER TABLE products MODIFY COLUMN business_id BIGINT UNSIGNED NOT NULL;
ALTER TABLE products ADD CONSTRAINT products_business FOREIGN KEY (business_id) REFERENCES businesses (id);
ALTER TABLE products ADD INDEX products_business (business_id);

ALTER TABLE objectives ADD COLUMN business_id BIGINT UNSIGNED NULL AFTER id;
UPDATE objectives SET business_id = (SELECT id FROM businesses WHERE slug = 'ljholiday') WHERE business_id IS NULL;
ALTER TABLE objectives MODIFY COLUMN business_id BIGINT UNSIGNED NOT NULL;
ALTER TABLE objectives ADD CONSTRAINT objectives_business FOREIGN KEY (business_id) REFERENCES businesses (id);
ALTER TABLE objectives ADD INDEX objectives_business (business_id);

CREATE TABLE IF NOT EXISTS identities (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NOT NULL,
    email VARCHAR(254) NOT NULL UNIQUE,
    -- A test identity may post through loopback fixtures and development accounts only; only
    -- a business_representative identity may ever be used against a real platform account.
    classification ENUM('test', 'business_representative') NOT NULL,
    bio TEXT NULL,
    avatar_path VARCHAR(255) NULL,
    status ENUM('active', 'suspended') NOT NULL DEFAULT 'active',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS identity_business_affiliations (
    identity_id BIGINT UNSIGNED NOT NULL,
    business_id BIGINT UNSIGNED NOT NULL,
    role VARCHAR(64) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (identity_id, business_id),
    CONSTRAINT identity_affiliation_identity FOREIGN KEY (identity_id) REFERENCES identities (id) ON DELETE CASCADE,
    CONSTRAINT identity_affiliation_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The owner's existing cross-application test identity (per the owner's own assignment: "John
-- James is our existing cross-application test identity"). No business_representative identity
-- is seeded for any business -- that is a real person's real information the owner must
-- actually provide before any authorized public participation, never a placeholder invented
-- here.
INSERT INTO identities (first_name, last_name, email, classification, status) VALUES
    ('John', 'James', 'jj@elonara.com', 'test', 'active');

INSERT INTO identity_business_affiliations (identity_id, business_id, role)
    SELECT i.id, b.id, 'test'
    FROM identities i
    JOIN businesses b ON b.slug IN ('ljholiday', 'shelfpress', 'provenance_disclosure')
    WHERE i.email = 'jj@elonara.com';
