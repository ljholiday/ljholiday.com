# Production deployment

This covers getting LJHoliday onto a production host in a **suspended** state —
installed, verified, and with every discretionary or externally-visible
capability off — and the procedures for keeping it there safely afterward.
Nothing here authorizes turning any of those capabilities on; that is a
separate, later, owner decision (see "Independent activation controls"
below).

## 1. Production configuration template

`.env.example` is the configuration template; copy it to `.env` on the
production host and fill in real values. It is already written so that a
direct copy, before anything else is changed, leaves every discretionary or
external-activity control off:

| Variable | Template default | Production value |
| --- | --- | --- |
| `APP_ENV` | `development` | `production` |
| `APP_DEBUG` | `true` | `false` |
| `APP_URL` | `https://ljholiday.local` | the real public URL |
| `DB_HOST`/`DB_PORT`/`DB_DATABASE`/`DB_USERNAME`/`DB_PASSWORD` | local dev values | the production database's own credentials |
| `CHECKOUT_ENABLED` | `false` | leave `false` until Phase 2 is provisioned and the owner is ready to accept real payment |
| `STRIPE_SECRET_KEY` / `STRIPE_WEBHOOK_SECRET` | blank | the real restricted key and webhook secret, once provisioned — **test-mode** (`sk_test_`/`rk_test_`) until `COMMERCE_LIVE_AUTHORIZED` is separately set |
| `COMMERCE_LIVE_AUTHORIZED` | `false` | leave `false` until live Stripe charges are explicitly authorized (see below) |
| `OUTBOUND_MAIL_ENABLED` | `false` | leave `false` until the dedicated business mailbox exists |
| `MAIL_IDENTITY_*` | `*@ljholiday.com` | confirm these match the real mailbox's accepted addresses |
| `IMAP_*` | blank | the real mailbox's IMAP credentials, once provisioned |
| `MODEL_FRONTIER_NAME` / `MODEL_FRONTIER_*_PRICE_PER_MILLION` | blank/0 | the frontier tier's real model name and its actual per-million-token pricing, once provisioned (legacy `AI_MODEL`/`AI_*_PRICE_CENTS_PER_1K` still work if already set) |
| `MODEL_TIMEOUT_SECONDS` | `180` | raise further if a reasoning-capable model at `MODEL_OUTPUT_TOKENS` still times out; a request that is still running server-side when the client gives up produces a real, billable `uncertain` proposal with no usable result (see "Cron configuration" below) |
| `ANTHROPIC_API_KEY` / `OPENAI_API_KEY` / `OLLAMA_URL` | blank/blank/`http://127.0.0.1:11434` | whichever provider credential(s) the enabled tiers' `MODEL_*_PROVIDER` values actually need, once provisioned |
| `SEARCH_API_KEY` / `SEARCH_COST_CENTS_PER_QUERY` | blank/0 | the real search provider credential and its actual per-query cost under the configured plan |
| `PAGESPEED_API_KEY` / `WEBSITE_INSPECTION_COST_CENTS_PER_CALL` | blank/0 | PageSpeed Insights works unauthenticated at a low rate limit; add a real Google API key and its quota's actual per-call cost (likely still `0`, as the API is free) if `inspect_website` needs a higher rate limit than the default quota gives |
| `MODEL_IMAGE_TOKENS_PER_IMAGE` | `1500` | a conservative, flat estimate used only to size the worst-case budget reservation for a call that attaches an image; the real settled cost always comes from the provider's own reported usage, never this estimate |
| `PAGE_FETCHER_ALLOW_PRIVATE_HOSTS` | `false` | **never** set this in real configuration — it exists only for `tests/agent.php`/`tests/e2e.php`'s own loopback fixture and disables `PageContentFetcher`'s SSRF protection entirely; `preflight` fails outright if it is ever true |

Values that are host-identity (database credentials, API keys, the public
URL) belong in `.env` and are set once at deployment time, alongside the
process that deploys them. Values that gate discretionary or
externally-visible behavior (`ai_daily_budget_cents`, `research_enabled`,
`publication_enabled`, and `suspended` itself) are **not** in `.env` — they
live in `operational_settings`, mutable at runtime by the owner without a
redeploy, and default to off/suspended on any fresh database (migration
010). `OUTBOUND_MAIL_ENABLED`, `CHECKOUT_ENABLED` and
`COMMERCE_LIVE_AUTHORIZED` are the three exceptions that do live in `.env`,
because each pairs with host-identity values that are themselves only
meaningful once their real credential exists (a mailbox to send through, a
Stripe account to charge against) — see "Independent activation controls".

## 2. Environment and dependency preflight

`vendor/` is committed (see `ENGINEERING.md`'s shared-hosting standard:
production receives a complete, runnable app and never needs to run
Composer itself) -- running `composer install` against it anyway does
nothing useful and only rewrites a handful of its own generated files
(`vendor/composer/installed.json`, `autoload_static.php`, ...) with this
install's own timestamp and absolute path, leaving them permanently
"modified" against git for no functional reason. Composer runs only in
development, when a dependency actually changes; its result (`vendor/`
and `composer.lock`) is committed as part of that same change, and
production simply receives it.

Before relying on the environment at all:

```bash
php --version          # must be 8.2 or newer
php bin/console preflight
```

`preflight` checks PHP itself, that every migration has actually been
applied, that commerce/communications/agent configuration is internally
consistent (e.g. a non-zero AI budget requires the frontier reasoning tier
to actually resolve to a usable, priced provider — checked through
`ModelRouter` exactly as a real call would be, whether that tier is
configured via the legacy `AI_*` keys or the per-tier `MODEL_FRONTIER_*`
ones; a non-test Stripe key requires `COMMERCE_LIVE_AUTHORIZED`), that
every table the application relies on actually exists (including
`administrative_expenses` and `admin_login_attempts`), that a configured
`ADMIN_PASSWORD_HASH` actually looks like `password_hash()` output rather
than a plaintext password pasted in by mistake, that
`PAGE_FETCHER_ALLOW_PRIVATE_HOSTS` (test-only; disables research
page-retrieval's SSRF protection) is not set, and exits non-zero on the
first problem found.
Run it again after any `.env` change and after every deployment, before
`queue:work` is ever allowed to run unattended.

## 3. Database migration and backup procedure

Every deployment that includes new migrations:

```bash
# 1. Back up first. Never run a migration against production without a
#    restorable backup taken immediately before it. Also back up .env,
#    since it is host-identity configuration with no copy in git.
cp .env ".env.bak-$(date +%Y%m%d%H%M%S)"
mysqldump --single-transaction --routines --triggers \
  -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USERNAME" -p "$DB_DATABASE" \
  | gzip > "backups/ljholiday-$(date +%Y%m%d%H%M%S).sql.gz"

# 2. Prune both to the most recent 5 -- a deployment this frequent
#    otherwise accumulates these forever; nothing else ever removes them.
ls -1t backups/ljholiday-*.sql.gz 2>/dev/null | tail -n +6 | xargs -r rm --
ls -1t .env.bak-* 2>/dev/null | tail -n +6 | xargs -r rm --

# 3. See what is pending before applying it.
php bin/console migrate:status

# 4. Apply.
php bin/console migrate:up

# 5. Confirm the application still starts clean.
php bin/console preflight
```

`Migrator::assertExpectedDatabase()` refuses to run against any database
whose name does not match `DB_MIGRATION_NAME_PATTERN` (an optional
account-style prefix plus `ljholiday`), so a misconfigured `DB_DATABASE`
fails loudly instead of migrating the wrong schema. Migration files are
checksummed once applied (`src/App/Database/Migrator.php`) and can never be
edited after the fact — a correction is always a new migration file, never
an edit to one already applied.

**Rollback:** this project writes no automatic down-migrations — restore
the pre-migration backup taken in step 1, then redeploy the prior release
(see "Deployment and rollback procedure" below). This is deliberate: a
hand-written down-migration for schema already holding real transactional
data is itself a risk the backup-and-restore path avoids.

## 4. Deployment and rollback procedure

Production never originates commits and pulls only from GitHub
(`origin/main`), consistent with this workspace's standing deployment
discipline.

**Deploy:**

```bash
cd /path/to/ljholiday.com
git fetch origin
git log HEAD..origin/main --oneline   # review what is about to be applied
git pull --ff-only origin main
php bin/console migrate:status        # see step 3 above for the full migration procedure
php bin/console migrate:up
php bin/console preflight
php bin/console verify:suspended      # see section 6 below
```

If the web server runs PHP as a long-lived process (PHP-FPM, an opcode
cache), restart/reload it after deploying so the new code is actually
served:

```bash
sudo systemctl reload php8.2-fpm      # adjust to the host's actual service name
```

**Rollback**, if a deployed revision turns out to be bad:

```bash
cd /path/to/ljholiday.com
git fetch origin
git checkout <last-known-good-commit>   # or: git reset --hard <sha>, with the same caution
php bin/console preflight
```

If the bad revision included a forward migration that must also be
undone, restore the backup taken immediately before that migration ran
(section 3) rather than hand-writing a reverse migration. A rollback is a
revert-and-redeploy of known-good source plus a restore of the matching
backup, never a live edit to the running database.

## 5. Cron configuration

`bin/console queue:work` is the single cron entry point — it drains every
scheduled task (`agent.reason`, `email.ingest`, `email.outbound`,
`orders.reconcile`, `shelfpress.reconcile`,
`owner_notification.six_hourly`, `owner_notification.daily`,
`owner_notification.immediate`), each self-perpetuating (or, for the
immediate notification, one-shot) on its own schedule. The dispatcher
takes a MariaDB named lock, so overlapping cron invocations are always
safe no-ops, never a race:

```cron
*/15 * * * * cd /path/to/ljholiday.com && php bin/console queue:work >> storage/logs/cron.log 2>&1
```

Fifteen minutes matches GreenGeeks' minimum cron interval; use the host's
actual shortest allowed interval. `queue:work` running on schedule is
itself harmless while the business stays suspended and every activation
control is off (Section 6) — a scheduled `agent.reason` tick simply finds
nothing authorized to do and records a `note`; it is the owner's later,
explicit activation decisions that make it do anything externally visible.

A single `queue:work` invocation has no wall-clock limit of its own (no
`set_time_limit()`, no cron `timeout` wrapper, no PHP CLI
`max_execution_time` override) and the dispatcher's `GET_LOCK(..., 0)`
takes no wait at all — a second cron firing while the first is still
running sees the lock held and returns immediately as a no-op, never
blocking or piling up concurrent work. This is why raising
`MODEL_TIMEOUT_SECONDS` well above the 15-minute cron interval (see
Section 1) is safe: a slow provider call just makes the *next* overlapping
tick a fast no-op, not a pileup or a race.
Enable the cron job as part of initial deployment, not after activation.

## 6. Verification of initial suspended state

After every fresh install, and after any deployment, confirm the
application is actually suspended before leaving it unattended:

```bash
php bin/console verify:suspended
```

This checks eleven independent conditions and fails if even one of them is
not in its safe/off state: `suspended=true`, `ai_daily_budget_cents<=0`,
`research_enabled=false`, `publication_enabled=false`,
`OUTBOUND_MAIL_ENABLED=false`, `CHECKOUT_ENABLED=false`,
`COMMERCE_LIVE_AUTHORIZED=false`, `shelfpress_reconciliation_enabled=false`,
`provenance_disclosure_reconciliation_enabled=false`,
`social_listening_enabled=false`, `social_publication_enabled=false`
(Phase 12). It exits `0` only when every condition
passes, printing `ok`/`FAIL` per line either way — so a single control left
on by mistake fails the whole check even if every other control is
correctly off. Migration 010 sets `suspended=true` and seeds
`ai_daily_budget_cents`/`research_enabled`/`publication_enabled` to their
safe defaults on any database that has never had them set, so a genuinely
fresh installation already passes this check before the owner changes
anything; `verify:suspended` is what confirms that, rather than assuming it.

## 7. Independent activation controls

Nine capabilities are gated independently of one another, so turning one on
never implies any of the others are also on:

| Capability | Control | Where | How to check | How to turn on |
| --- | --- | --- | --- | --- |
| AI inference | `ai_daily_budget_cents` | `operational_settings` (runtime) | `bin/console settings:get ai_daily_budget_cents` | `bin/console settings:set ai_daily_budget_cents <cents>` |
| Commercial research (including `inspect_website`) | `research_enabled` | `operational_settings` (runtime) | `bin/console settings:get research_enabled` | `bin/console settings:set research_enabled true` |
| Correspondence | `OUTBOUND_MAIL_ENABLED` | `.env` (deployment) | read `.env`, or `preflight`'s communications check | edit `.env` once the business mailbox is provisioned, then redeploy |
| Publication (products and sites, via `publish_site`) | `publication_enabled` | `operational_settings` (runtime) | `bin/console settings:get publication_enabled` | `bin/console settings:set publication_enabled true` |
| Commerce | `CHECKOUT_ENABLED` (accept payment) + `COMMERCE_LIVE_AUTHORIZED` (charge for real) | `.env` (deployment) | read `.env`, or `preflight`'s commerce check | edit `.env` once Stripe is provisioned (and, separately, once ready to leave test mode), then redeploy |
| Shelfpress reconciliation | `shelfpress_reconciliation_enabled` | `operational_settings` (runtime) | `bin/console settings:get shelfpress_reconciliation_enabled` | `bin/console settings:set shelfpress_reconciliation_enabled true` |
| Provenance Disclosure reconciliation (Phase 12f) | `provenance_disclosure_reconciliation_enabled` | `operational_settings` (runtime) | `bin/console settings:get provenance_disclosure_reconciliation_enabled` | `bin/console settings:set provenance_disclosure_reconciliation_enabled true`, once `PROVENANCE_DISCLOSURE_STRIPE_SECRET_KEY` is also provisioned |
| Social listening (Phase 12c) | `social_listening_enabled` | `operational_settings` (runtime) | `bin/console settings:get social_listening_enabled` | `bin/console settings:set social_listening_enabled true`, once at least one social account exists (`bin/console social:account:add`) |
| Social publication (Phase 12d) | `social_publication_enabled` | `operational_settings` (runtime) | `bin/console settings:get social_publication_enabled` | `bin/console settings:set social_publication_enabled true` |

Runtime-mutable controls (`ai_daily_budget_cents`, `research_enabled`,
`publication_enabled`, `shelfpress_reconciliation_enabled`,
`provenance_disclosure_reconciliation_enabled`, `social_listening_enabled`,
`social_publication_enabled`) are deliberately **not** in `.env`: the
owner flips them without a redeploy, the same way `suspend`/`resume`
already works. Deployment-time controls (`OUTBOUND_MAIL_ENABLED`,
`CHECKOUT_ENABLED`, `COMMERCE_LIVE_AUTHORIZED`,
`PROVENANCE_DISCLOSURE_STRIPE_SECRET_KEY`, and each platform's own
`credential_env_ref`-named secrets) pair with host-identity values that
are only meaningful once their real credential exists, so they travel
with the deployment that provisions that credential. A social account's
own `social_accounts.status` (set via `bin/console
social:account:disable|resume`) is a further, per-account/per-platform
control layered under `social_listening_enabled`/`social_publication_enabled`
— one platform's failure or suspension never disables another's.

Suspension (`suspended`) sits above all nine: it stops new discretionary
task claims — including `agent.reason` itself and agent-initiated
`outreach` — regardless of which of the nine are individually on, while
existing fulfillment obligations (replying to someone who already reached
out, delivering what was already sold) keep running. The nine controls
above decide what the agent is *allowed* to attempt once resumed;
`suspend`/`resume` decides whether it is allowed to attempt anything at
all.

## 8. Owner provisioning checklist

Nothing below blocks the application from running correctly while
suspended; each item unblocks exactly the capability named, and none of
them should be provisioned with the expectation that it takes effect
immediately — every one of the independent activation controls above stays
off until the owner explicitly turns it on, separately, after confirming
things look right.

Everything **not** listed here — schema and migrations, the code for every
capability below, local/test-mode defaults, the runtime settings
(`bin/console settings:set ...`) that flip a control once its real
credential exists — is already in place; none of it needs the owner.
What follows is only what genuinely cannot be done without the owner: a
real credential only they can obtain, or a business decision (go live,
start spending, start publishing) only they can make.

- [ ] **Database.** Production MariaDB credentials in `.env`
  (`DB_HOST`/`DB_PORT`/`DB_DATABASE`/`DB_USERNAME`/`DB_PASSWORD`), granted
  only on the `ljholiday` schema itself (never a wildcard grant).
- [ ] **Initial deployment.** GreenGeeks (or the chosen host) deployment
  access; `git pull --ff-only origin main` works from the production
  checkout, giving a complete app including `vendor/` with no Composer
  step of its own; `migrate:up` applies cleanly; `preflight` and
  `verify:suspended` both pass (Sections 2–6).
- [ ] **Cron.** `queue:work` scheduled at the host's shortest allowed
  interval (Section 5).
- [ ] **Commerce (Phase 2), when ready to accept payment:** a restricted
  Stripe secret key (test mode to start) with Section 9's default, minimum
  permissions (Products/Prices/Checkout Sessions — nothing Shelfpress-
  related, unless reconciliation below is also being turned on at the same
  time), and its webhook signing secret — LJHoliday provisions its own
  Products and Prices once the key exists (`StripeProductService`; no
  separate Price IDs to hand over). Run `bin/console stripe:verify` once
  the key is in `.env` to confirm its read access before relying on it,
  then set `CHECKOUT_ENABLED=true` only once `preflight` also passes with
  it configured.
- [ ] **Commerce, live charges:** a separate, explicit decision to set
  `COMMERCE_LIVE_AUTHORIZED=true` and replace the Stripe key with a live
  restricted key carrying the same Section 9 permissions — never bundled
  with the step above. Run `bin/console stripe:verify` again against the
  live key before relying on it.
- [ ] **Communications (Phase 3):** a dedicated mailbox (IMAP/SMTP
  credentials) receiving copies of `sales@`/`support@`/`info@`, alongside
  existing personal forwarding, not replacing it. Set
  `OUTBOUND_MAIL_ENABLED=true` only once this is real.
- [ ] **AI inference (Phase 4):** the frontier reasoning tier's provider
  credential (`ANTHROPIC_API_KEY`, `OPENAI_API_KEY` or `OLLAMA_URL`,
  matching `MODEL_FRONTIER_PROVIDER`; Anthropic, OpenAI and Ollama are all
  implemented), its model name and its actual per-million-token pricing.
  `cheap`/`in_house` are optional and independently opt-in
  (`MODEL_CHEAP_ENABLED`/`MODEL_IN_HOUSE_ENABLED`) for routine reasoning or
  self-hosted inference; leave them disabled to use frontier for
  everything. Leave `ai_daily_budget_cents` at `0` until ready for the
  agent to actually spend, then `bin/console settings:set
  ai_daily_budget_cents <cents>` -- `preflight` confirms the frontier tier
  actually resolves before that budget is relied on. A manual verification
  against the real provider (`bin/console model:diagnostic TIER
  MAX_COST_CENTS PROMPT`) is itself real spend: it is recorded in
  `administrative_expenses`, which counts toward
  `total_operating_capital_cents` exactly like a settled `agent_proposals`
  row does, never as a fabricated proposal. A charge that happened some
  other way (outside this command) can be reconciled afterward with
  `bin/console administrative:record PROVIDER MODEL_OR_- COST_CENTS
  DESCRIPTION [PROMPT_TOKENS] [COMPLETION_TOKENS]`. `agent:report` shows
  the running administrative total alongside the AI and ledger totals it
  already reported.
- [ ] **Commercial research:** a Brave Search API key (or confirmation of a
  different provider) and its real per-query cost in
  `SEARCH_COST_CENTS_PER_QUERY` (`0` is the correct, honest value for a
  free-tier plan — not a placeholder). Leave `research_enabled=false`
  until ready, then `bin/console settings:set research_enabled true`.
- [ ] **Publication:** once a product's first deliverable and price are
  ready to actually go live, `bin/console settings:set publication_enabled
  true`.
- [ ] **Shelfpress reconciliation (Phase 5):** confirmation of whether
  LJHoliday's and Shelfpress's Stripe accounts are the same one, and —
  only once that is confirmed — adding Section 9's three Shelfpress-only
  read permissions (Payment Intents, Charges, Balance Transactions) to the
  restricted key. Disabled by default (migration 011); once both are done,
  `bin/console settings:set shelfpress_reconciliation_enabled true`, then
  `bin/console stripe:verify` to confirm the added permissions actually
  took. Shelfpress itself is never modified, queried or required for this,
  and the sweep remains a read-only search of Stripe's own records.
- [ ] **Provenance Disclosure reconciliation (Phase 12f):** a restricted
  Stripe secret key for Provenance Disclosure's own account (it has never
  shared LJHoliday's) as `PROVENANCE_DISCLOSURE_STRIPE_SECRET_KEY`, with
  the same three read-only permissions (Payment Intents, Charges, Balance
  Transactions) as Shelfpress's. Disabled by default (migration 030);
  once provisioned, `bin/console settings:set
  provenance_disclosure_reconciliation_enabled true`, then `bin/console
  stripe:verify` to confirm the second gateway's access. Provenance
  Disclosure's own flat-file `storage/pending/`/`storage/issued/` records
  are never modified, queried or required for this.
- [ ] **A real person to speak for the business, before any account can
  be registered:** `social:account:add` refuses outright unless the
  identity given is already `classification=business_representative`
  (checked against the real identity row, not assumed). `identity:list`
  shows what exists — the seeded John James identity starts as `test`,
  same as every other identity until explicitly promoted; promoting it
  (rather than creating a new one) is a legitimate choice when it is
  genuinely the same real person who already stands behind it elsewhere,
  not a reason to skip thinking about who it is. `bin/console
  identity:promote ID "real bio"` makes the change (refuses an empty
  bio); `bin/console identity:affiliate ID BUSINESS_SLUG representative`
  records which business they speak for. Neither step is reversible by
  itself — `identity:suspend` is how to stop using one afterward.
- [ ] **Social platform credentials (Phase 12b), per platform the owner
  actually wants to use:** Bluesky (an app password —
  `BLUESKY_<HANDLE>_APP_PASSWORD`) and Mastodon (an instance access token
  — `MASTODON_<HANDLE>_ACCESS_TOKEN`) are free and self-service today;
  Reddit's adapter is complete but its self-service "script" app
  registration is currently closed (see `docs/acquisition-platforms.md`)
  so it has no credential to provision yet; Facebook, Instagram,
  Pinterest, YouTube, LinkedIn and X each additionally require a
  business-verification or paid-API step documented per platform in that
  same file, with no shortcut around it. Add each account with
  `bin/console social:account:add` (owner-only; the credential is read
  from `.env` at call time and never stored in the database, logged, or
  placed in agent/reasoning context) once its identity is promoted per
  the item above, then `social:account:verify` it against the real
  platform before relying on it (this itself requires the credential to
  already be in `.env`). Leave `social_listening_enabled`/
  `social_publication_enabled` off until ready to turn either on across
  every connected account at once (Section 7); an individual account can
  still be disabled independently afterward without touching the others.
- [ ] **Admin dashboard login:** a real owner password, hashed with
  `php -r "echo password_hash('your password', PASSWORD_DEFAULT);"` and
  the output (never the plaintext) set as `ADMIN_PASSWORD_HASH`. Nothing
  else to provision — session, CSRF, rate limiting and expiration are all
  already in place and need no credential of their own. Leave it blank to
  keep the dashboard unreachable.
- [ ] **Owner reporting:** the owner's own real email address set as
  `OWNER_NOTIFICATION_EMAIL`. Leave it blank to receive no six-hourly,
  daily or immediate reports yet — every call site already fails closed
  (silently skips sending) rather than erroring while it is unset. Once
  set, run `bin/console owner_notification:test` to confirm delivery
  before relying on it.
- [ ] **Backups.** A `backups/` directory (or equivalent) outside the web
  root, writable by the deployment user, with the dump command in Section 3
  actually run before every migration.
- [ ] **Autonomous business operations.** No credential or configuration
  of its own — `bin/console resume` is the owner's standing decision that
  `agent.reason` and agent-initiated `outreach` may run at all, on top of
  whichever individual capabilities above are separately on. Nothing above
  requires it (every capability can be provisioned, and even verified,
  while still suspended); it is the last switch, flipped only once the
  owner is satisfied with everything already turned on.

## 9. Stripe restricted key permissions

LJHoliday and Shelfpress share one Stripe merchant account but must never
share the full account's access: `STRIPE_SECRET_KEY` must always be a
**restricted** key (`rk_test_...`/`rk_live_...`), scoped to exactly what
the code below actually calls — never the account's full secret key
(`sk_...`), which would also hand LJHoliday every permission Shelfpress'
own integration needs and more.

LJHoliday's own commerce and reporting — independent of Shelfpress, and
of whether reconciliation is ever turned on — needs only these four
permissions. This is the **default, minimum key**: create it with these,
and no others, to run LJHoliday's commerce and admin dashboard on its own:

| Resource | Permission | Used by |
| --- | --- | --- |
| Products | Write | `StripeProductService::ensureProduct()` — searches and creates LJHoliday's own Products |
| Prices | Write | `StripeProductService::ensureProductAndPrice()` — lists by `lookup_keys`, deactivates the old Price, creates the new one |
| Checkout Sessions | Write | `CheckoutService::create()` (creates) and `FulfillmentService::fulfillFromSession()` (retrieves, with `line_items` expanded) |
| Balance | Read | `AdminDashboardController::stripeBalance()` — retrieves the account's real available/pending balance for display on the admin dashboard; read-only, never written |

Both provisioning calls above verify, against `metadata.ljholiday_slug`,
that any existing Stripe Product or Price they find before reusing or
modifying it is actually LJHoliday's own, refusing instead of touching a
same-named or same-lookup-key resource that turns out to belong to another
application on the shared account (`StripeProductService::assertOwnedByLjHoliday()`).

Three more permissions exist **only** for the independently-gated,
disabled-by-default Shelfpress reconciliation sweep (Section 7); add them
to the key only once `shelfpress_reconciliation_enabled` is actually
turned on, never before:

| Resource | Permission | Used by |
| --- | --- | --- |
| Payment Intents | Read | `ShelfpressReconciliationService` — `retrieve()`/`search()`, read-only, to identify and record Shelfpress's own transactions |
| Charges | Read | reached via `expand: ['latest_charge']` on the Payment Intent calls above — never called directly |
| Balance Transactions | Read | reached via `expand: ['latest_charge.balance_transaction']` on the same calls — never called directly |

Nothing in this codebase creates a Refund, resolves a Dispute, or reads
Customers, Payouts, Webhook Endpoints or any other Stripe resource beyond
Balance above — leave all of those **None** on the restricted key,
whether or not Shelfpress reconciliation is enabled.
`charge.refunded`/`charge.dispute.created` are handled entirely from the
webhook event payload and the Charge fields the expands above already
retrieve (`amount_refunded`, `disputed`); no separate Refunds or Disputes
permission is ever exercised.

**Verify it:**

```bash
php bin/console stripe:verify
```

This makes one safe, read-only call per resource LJHoliday independently
requires — a `limit=1` list call for Products/Prices/Checkout Sessions, a
plain retrieve for Balance, which has no list endpoint — and reports
`ok`/`FAIL` for each; it checks the three Shelfpress-only resources too, but only when
`shelfpress_reconciliation_enabled` is actually on, printing `skip` for
them otherwise — a key carrying only the default, minimum permissions
above still passes this command while that setting is off, its default.
It never creates, updates or deletes anything, so it is safe to run
against a live key at any time, including before `COMMERCE_LIVE_AUTHORIZED`
is set (`StripeGateway::client()`'s own test-mode enforcement still
applies to it exactly as it does to every
other caller). It can only confirm **read** access this way: Stripe gives
no API to introspect a restricted key's own write permissions, so
confirming Products/Prices/Checkout Sessions **write** access is left to
the Dashboard's own display of the key's configured scopes — the command
says this explicitly rather than silently skipping it. Run it once after
creating the key and again after rotating it, before setting
`CHECKOUT_ENABLED` or `COMMERCE_LIVE_AUTHORIZED`.
