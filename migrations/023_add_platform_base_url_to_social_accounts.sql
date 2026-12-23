-- Mastodon (and a self-hosted Bluesky PDS) are federated: there is no single global API
-- origin, it is a property of the specific account. NULL means "use the adapter's documented
-- default origin" (bsky.social for Bluesky; every other federated platform requires this to be
-- set explicitly before the account can ever be verified).
ALTER TABLE social_accounts ADD COLUMN platform_base_url VARCHAR(255) NULL AFTER display_handle;
