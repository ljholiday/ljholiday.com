-- Phase 12f: ProvenanceDisclosureReconciliationService now exists, mirroring the one Shelfpress
-- already had when its own business row was marked has_local_integration = 1.
UPDATE businesses SET has_local_integration = 1 WHERE slug = 'provenance_disclosure';
