# Organic campaigns

Run `php bin/organic preview` without credentials or a database. Review all six posts and destinations before activation. The config is the finite queue. Keep published account, campaign and content keys immutable. Add a new content key for new material.

For a staging database run `php bin/organic install` once. This creates a separate table outside the app migrator. Inspect it with `php bin/organic status`. A REVIEW result freezes the queue. Verify account history first. Record the confirmed AT URI in organic_posts.remote_uri or remove only a confirmed unsent row before retrying.

Publishing is off by default. For an authorized account hosted on bsky.social the private environment keys are JJ_BSKY_DID and JJ_BSKY_APP_PASSWORD. Never commit credentials. Both JJ_BSKY_ENABLED and ORGANIC_ENABLED must equal true. The business must be resumed and publication enabled. Keep the test account disabled unless deliberately authorized for public use.

Schedule `php bin/organic tick` separately only after staging validation. Each run submits at most one original post, with a shared 24-hour interval. No replies, mentions or direct messages. Removing the schedule or disabling ORGANIC_ENABLED stops new sends. Campaign links carry UTM tags. Destination analytics and purchase attribution are separate work.
