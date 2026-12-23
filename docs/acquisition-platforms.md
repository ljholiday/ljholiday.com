# Acquisition platforms — research record (Phase 12)

Per-platform findings behind each `src/App/Acquisition/*Adapter.php`'s own class docblock,
recorded here once rather than re-stated at every call site. Current as of this writing
(2026-12-23); platform API terms change without notice, so this needs re-confirming before any
real credential is ever provisioned against it, not assumed current indefinitely.

Every adapter below is built to its platform's real, documented API shape and is
independently testable against its own loopback fixture (`tests/fixtures/*-server.php` /
inline fixtures in `tests/acquisition.php`) regardless of whether a real credential exists in
this environment. None has ever made a real network call during development. An adapter that
cannot pass its platform's access gate today still fails closed
(`UnavailablePlatformAdapter`, or a `RuntimeException` from a method the platform itself does
not support) rather than silently pretending to work.

## Bluesky — built to full depth

- **Access:** Free, self-service. An app password
  (`console.bsky.app/settings/app-passwords`) is the only credential; no business
  verification, no app review, no approval queue.
- **Cost:** Free.
- **Capabilities implemented:** search, discover, read, publish, reply, verify, metrics.
- **Credential:** one app password per account
  (`credential_env_ref` names a single env var, the app password itself).
- **Automation policy:** AT Protocol has no stated restriction on automated posting beyond
  Bluesky's general community guidelines (no spam, no harassment, no coordinated inauthentic
  behavior) — this codebase's own permanent operating principles (no unsolicited DMs, no
  fabricated engagement, no repetitive promotional posting) are already stricter than the
  platform requires.
- **Remaining dependency to go live:** one real app password, provisioned by the owner.

## Mastodon — built to full depth

- **Access:** Free, self-service. A user-authorized access token from the account's own
  instance; no business verification, no app review. Federated — there is no single API
  origin, so every account must carry its own instance origin
  (`social_accounts.platform_base_url`, e.g. `https://mastodon.social`).
- **Cost:** Free.
- **Capabilities implemented:** search, discover, read, publish, reply, verify, metrics.
- **Credential:** one access token per account.
- **Automation policy:** governed entirely by the chosen instance's own server rules (which
  vary instance to instance) plus Mastodon's general anti-spam norms; no platform-wide
  automated-posting review process exists the way Meta's or LinkedIn's does.
- **Remaining dependency to go live:** one real instance + access token, provisioned by the
  owner; the instance's own rules should be read once before the first real post.

## Reddit — built to full depth, access gate changed since the original plan

- **Access:** Was free, self-service "script" app registration as recently as 2025. Reddit's
  2025–2026 policy changes closed that path: creating a new OAuth app now requires review
  under Reddit's Responsible Builder Policy, and Reddit has separately signaled intent to wind
  down third-party public API access over time. This is a material correction to this
  project's original plan, which (incorrectly) described Reddit as having the same
  free/self-service depth as Bluesky and Mastodon.
- **Cost:** Free where access is granted at all; no metered per-call pricing has been
  introduced.
- **Capabilities implemented:** search, discover, read, reply, verify. **Not** publish — Reddit
  has no undifferentiated "post anywhere" action (a submission requires choosing a specific
  subreddit, a title, and checking that subreddit's own posting rules first); `publish()`
  always throws by design, and `capabilities()` correctly excludes `PUBLISH` so
  `PublicationService` can never authorize an action certain to fail.
  `reply()` is real and complete.
- **Credential:** four secrets per account — `credential_env_ref` names a prefix (e.g.
  `REDDIT_JJ`), reading `{prefix}_CLIENT_ID`, `{prefix}_CLIENT_SECRET`, `{prefix}_USERNAME`,
  `{prefix}_PASSWORD` (OAuth2 password grant).
- **Automation policy:** subreddit-level rules (checked via `CommunityRepository`'s own
  recorded `commercial_participation_restrictions`) plus Reddit's site-wide self-promotion and
  spam rules, which are stricter than most platforms about ratio of promotional-to-genuine
  participation.
- **Remaining dependency to go live:** a Responsible Builder Policy application approved by
  Reddit, then the four credentials above. Until approved, this adapter stays built and
  tested but unreachable in production — `UnavailablePlatformAdapter` is not used here since
  the real adapter already exists and simply cannot authenticate without that approval.

## Generic forum/RSS adapter — built to full depth, read-only by design

- **Access:** Free — reads a community's own public RSS/Atom feed over plain HTTP, no
  credential, no API key, no platform-specific registration at all.
- **Cost:** Free.
- **Capabilities implemented:** search, discover, read. No publish, no reply, by design — a
  forum's own posting conventions vary too much to automate responsibly without a
  platform-specific adapter; this one only ever surfaces evidence for a human (or a future,
  forum-specific adapter) to act on.
- **Credential:** none. `platform_base_url` is the feed URL itself.
- **Automation policy:** n/a — read-only.
- **Remaining dependency to go live:** none; already fully usable for listening the moment a
  `social_accounts` row is created with a real feed URL.

## Facebook Pages (Graph API) — built, credential/approval-gated

- **Access:** Requires a Page access token from an app that has completed Meta's Business
  Verification and, for page-posting permissions specifically, Meta's App Review — a
  discretionary, documented-use-case review, not free self-service.
- **Cost:** Free once approved (no per-call API pricing).
- **Capabilities implemented:** publish, reply, media, verify, metrics. **No search/discover**
  at all — Graph API has no general public-content search endpoint for third-party apps, with
  or without approval, so organic listening on Facebook is categorically out of reach of this
  API regardless of approval status.
- **Credential:** `{prefix}_PAGE_TOKEN`.
- **Automation policy:** subject to Meta's Platform Terms and its Automated Behavior/spam
  policies; page-posting permissions are reviewed per declared use case.
- **Remaining dependency to go live:** Business Verification, then App Review approval for the
  specific page-posting permission, then a provisioned Page access token.

## Instagram (Graph API, business accounts) — built, credential/approval-gated

- **Access:** The same Meta Business Verification as Facebook, plus App Review for
  `instagram_business_content_publish`, an advanced-access permission. Business/creator
  account required (personal accounts are not supported by this API at all).
- **Cost:** Free once approved.
- **Capabilities implemented:** publish, reply, media, verify, metrics. **No search/discover**
  — no public-content search endpoint exists for third-party apps. Publishing is a two-step
  container-then-publish flow and requires a real, publicly reachable image/video URL — there
  is no text-only post on Instagram, structurally.
- **Credential:** `{prefix}_PAGE_TOKEN`.
- **Automation policy:** same Meta Platform Terms as Facebook.
- **Remaining dependency to go live:** Business Verification, App Review for
  `instagram_business_content_publish`, a provisioned token, and a publicly reachable media
  host for anything it publishes.

## Pinterest (API v5) — built, approval-gated

- **Access:** New apps start in a "Trial" access tier; creating Pins in production requires
  approval to Pinterest's Standard access tier — a reviewed application, not free self-service.
- **Cost:** Free once approved.
- **Capabilities implemented:** publish, media, verify, metrics. **No search/discover** —
  Pinterest's v5 API exposes no cross-account public-content search to third-party apps; it
  can only read the authorized account's own boards/pins, which is not useful for discovering
  prospective customers.
- **Credential:** `{prefix}_ACCESS_TOKEN`.
- **Automation policy:** Pinterest's Developer Guidelines prohibit spam/low-quality automated
  Pinning; Standard-tier approval is itself conditioned on a legitimate declared use case.
- **Remaining dependency to go live:** Standard access tier approval, then a provisioned
  access token.

## YouTube (Data API v3) — built, partially free

- **Access:** Public search (`search.list`) needs only a free Google Cloud API key — no
  business review — but is capped by a 10,000-unit/day quota, and each search call costs 100
  units (100 searches/day on the default quota before a quota-increase request). Posting a new
  top-level comment thread (`commentThreads.insert`, OAuth-authorized) is likewise generally
  available without review. Replying to an *existing* comment (`comments.insert`) is, as of
  this writing, limited to a pilot of specifically approved Google Cloud projects — not
  generally available.
- **Cost:** Free within quota; a quota increase is a free request to Google, not a paid tier.
- **Capabilities implemented:** search, discover, read, reply, verify, metrics. `reply()`
  always creates a new top-level comment thread under a video (never a reply to an existing
  comment) precisely because that specific endpoint is pilot-gated — this is a deliberate
  scope limit in the adapter, not a bug.
- **Credential:** `{prefix}_API_KEY` (search) and `{prefix}_OAUTH_TOKEN` (posting).
- **Automation policy:** YouTube's standard comment/spam policies apply; no separate
  automated-posting review beyond normal API Terms of Service compliance.
- **Remaining dependency to go live:** a free Google Cloud API key plus an OAuth-authorized
  channel token; a quota increase request only if listening volume exceeds the default
  10,000-unit/day allowance.

## LinkedIn (Community Management API) — built, approval-gated, most restricted

- **Access:** Requires acceptance into LinkedIn's Community Management partner program — a
  discretionary review — into a time-limited Development access tier, with a wholly separate
  Standard-tier application needed afterward just to lift call-volume limits. The
  member-social read permission (`r_member_social`) is, as of this writing, a closed
  permission not accepting new requests at all.
- **Cost:** Free once approved (no metered API pricing), but access itself is the scarce
  resource.
- **Capabilities implemented:** publish, media, verify. **No search/discover/reply** — no
  public-content search API exists for third-party apps, and the one read permission that
  would support discovery is closed to new applicants; this adapter only originates a post as
  the authorized organization or member.
- **Credential:** `{prefix}_ACCESS_TOKEN`.
- **Automation policy:** reviewed as part of partner-program acceptance; LinkedIn is
  explicit that automated engagement/scraping outside the approved API surface violates its
  terms.
- **Remaining dependency to go live:** Community Management partner-program acceptance
  (Development tier), a separate Standard-tier application for production call volume, then a
  provisioned access token. This is the platform least likely to become available without a
  dedicated, owner-led application process.

## X (API v2) — built, now genuinely metered, not just approval-gated

- **Access:** Since February 2026, X's default access model for new developers is pay-per-use
  with no free tier at all — publishing a post, reading a post, and recent search each bill
  per call against the account's own configured payment method. This is a material change from
  X's earlier tiered-but-partially-free model the original plan assumed.
- **Cost:** Metered per call; `X_SEARCH_COST_CENTS_PER_CALL` (`config/config.php`,
  `acquisition.listening_cost_cents_per_call['x']`, default `0.5`) is reserved against the
  same `AgentProposalRepository`/`administrative_expenses` budget ceilings every other billable
  AI/search call already uses, *before* the call is made — this is the one platform in this
  registry where ordinary organic listening is itself real spending, not merely an
  access/approval gate, and `SocialListeningService` treats it accordingly (see
  `bootstrap/app.php`'s `SocialListeningService` binding).
- **Capabilities implemented:** search, publish, reply, verify, metrics.
- **Credential:** `{prefix}_OAUTH_TOKEN`.
- **Automation policy:** X's Developer Agreement and Automation Rules require clear bot
  disclosure for fully automated accounts and prohibit spam/coordinated inauthentic behavior;
  this codebase's existing disclosure-of-commercial-affiliation requirement already satisfies
  the bot-disclosure expectation for any account the agent posts through here.
- **Remaining dependency to go live:** a funded developer payment method (since every call is
  billed), a confirmed current per-call rate from X's own billing page to replace the
  placeholder default above, then a provisioned OAuth token.

## Summary table

| Platform   | Search/listen | Publish | Reply | Access gate                         | Metered cost |
|------------|:---:|:---:|:---:|--------------------------------------|:---:|
| Bluesky    | yes | yes | yes | none (free, self-service)             | no  |
| Mastodon   | yes | yes | yes | none (free, self-service, per-instance)| no  |
| Reddit     | yes | no  | yes | Responsible Builder Policy review     | no  |
| Forum/RSS  | yes | no  | no  | none                                   | no  |
| Facebook   | no  | yes | yes | Business Verification + App Review    | no  |
| Instagram  | no  | yes | yes | Business Verification + App Review    | no  |
| Pinterest  | no  | yes | n/a | Standard access tier approval         | no  |
| YouTube    | yes | yes (new thread only) | pilot-gated | free API key + OAuth; reply-to-comment is pilot-only | no (quota-limited) |
| LinkedIn   | no  | yes | n/a | Community Management partner program  | no  |
| X          | yes | yes | yes | none beyond a funded payment method    | **yes, per call** |
