-- Customer-acquisition measurement (Section 13 of the owner's operating mandate): the
-- business agent cannot distinguish "no demand" from "no visitors" from "visitors, no sales"
-- without knowing whether a published page is actually being visited at all. One row per
-- subject per calendar day, incremented on each real page view -- never one row per visit, so
-- this carries no IP address, session identifier or other visitor-identifying data at all.
CREATE TABLE IF NOT EXISTS page_views (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    subject_type ENUM('product', 'site') NOT NULL,
    subject_slug VARCHAR(80) NOT NULL,
    view_date DATE NOT NULL,
    view_count INT UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE KEY page_views_subject_date_unique (subject_type, subject_slug, view_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
