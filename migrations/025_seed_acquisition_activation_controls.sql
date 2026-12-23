-- Phase 12g: two more independent activation controls, same pattern as research_enabled and
-- publication_enabled -- a fresh install (and this one, retroactively) stays off until the
-- owner separately opts in, independent of suspend/resume and of each other.
INSERT IGNORE INTO operational_settings (setting_key, setting_value) VALUES
    ('social_listening_enabled', 'false'),
    ('social_publication_enabled', 'false');
