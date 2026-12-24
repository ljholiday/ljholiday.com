-- Phase 13: whether a discovery has been through the cheap-tier classification pass yet, and
-- what it found -- 'pending' (not yet triaged; the real, true state of every discovery until
-- DiscoveryTriageHandler actually runs), 'promising' (worth AcquisitionReasoningHandler's own
-- frontier-tier evaluate_discovery), or 'discarded' (triage judged it noise; its own status
-- column is separately set to 'irrelevant' at the same time, so frontier never sees it at all).
ALTER TABLE discoveries
    ADD COLUMN triage_status ENUM('pending', 'promising', 'discarded') NOT NULL DEFAULT 'pending' AFTER status;
