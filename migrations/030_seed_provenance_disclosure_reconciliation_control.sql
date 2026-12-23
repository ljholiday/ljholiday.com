-- Phase 12f: same pattern as shelfpress_reconciliation_enabled (migration 011) -- off by
-- default until the owner opts in to the recurring Stripe sweep.
INSERT IGNORE INTO operational_settings (setting_key, setting_value) VALUES
    ('provenance_disclosure_reconciliation_enabled', 'false');
