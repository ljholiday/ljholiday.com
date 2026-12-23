-- Phase 12f: acquisition attribution. One opaque, first-party token per link the agent
-- actually publishes; every real sale, however it is recorded into ledger_entries (this
-- business's own checkout, or a reconciliation sweep for Shelfpress/Provenance Disclosure),
-- is the single hook point a matching token's conversion is recorded against.

CREATE TABLE IF NOT EXISTS referrals (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    business_id BIGINT UNSIGNED NOT NULL,
    campaign_id BIGINT UNSIGNED NULL,
    social_publication_id BIGINT UNSIGNED NULL,
    discovery_id BIGINT UNSIGNED NULL,
    token VARCHAR(64) NOT NULL,
    target_path VARCHAR(500) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT referrals_business FOREIGN KEY (business_id) REFERENCES businesses (id),
    CONSTRAINT referrals_campaign FOREIGN KEY (campaign_id) REFERENCES campaigns (id),
    CONSTRAINT referrals_publication FOREIGN KEY (social_publication_id) REFERENCES social_publications (id),
    CONSTRAINT referrals_discovery FOREIGN KEY (discovery_id) REFERENCES discoveries (id),
    UNIQUE KEY referrals_token (token)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS referral_conversions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    referral_id BIGINT UNSIGNED NOT NULL,
    ledger_entry_id BIGINT UNSIGNED NOT NULL,
    converted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT referral_conversions_referral FOREIGN KEY (referral_id) REFERENCES referrals (id),
    CONSTRAINT referral_conversions_ledger_entry FOREIGN KEY (ledger_entry_id) REFERENCES ledger_entries (id),
    UNIQUE KEY referral_conversions_ledger_entry (ledger_entry_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
