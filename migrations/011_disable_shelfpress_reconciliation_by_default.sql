-- Independent activation control, same pattern as research_enabled/publication_enabled:
-- Shelfpress is a standalone business LJHoliday does not require to operate. Reconciling its
-- Stripe transactions is read-only and never changes Shelfpress itself, but it is still an
-- external request on a recurring schedule that LJHoliday has no need to make until the owner
-- decides otherwise -- off by default, independently of suspend/resume and every other control.
INSERT INTO operational_settings (setting_key, setting_value)
SELECT 'shelfpress_reconciliation_enabled', 'false'
WHERE NOT EXISTS (SELECT 1 FROM operational_settings WHERE setting_key = 'shelfpress_reconciliation_enabled');
