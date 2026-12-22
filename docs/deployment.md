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
| `AI_API_KEY` / `AI_MODEL` / `AI_*_PRICE_CENTS_PER_1K` | blank/0 | the real Anthropic credential and its actual per-1k pricing, once provisioned |
| `SEARCH_API_KEY` / `SEARCH_COST_CENTS_PER_QUERY` | blank/0 | the real search provider credential and its actual per-query cost under the configured plan |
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

Before relying on the environment at all:

```bash
php --version          # must be 8.2 or newer
composer install --no-dev --optimize-autoloader
php bin/console preflight
```

`preflight` checks PHP itself, that every migration has actually been
applied, that commerce/communications/agent configuration is internally
consistent (e.g. a non-zero AI budget requires `AI_API_KEY`/`AI_MODEL`/real
positive pricing to actually be set; a non-test Stripe key requires
`COMMERCE_LIVE_AUTHORIZED`), that `PAGE_FETCHER_ALLOW_PRIVATE_HOSTS` (test-
only; disables research page-retrieval's SSRF protection) is not set, and
exits non-zero on the first problem found.
Run it again after any `.env` change and after every deployment, before
`queue:work` is ever allowed to run unattended.

## 3. Database migration and backup procedure

Every deployment that includes new migrations:

```bash
# 1. Back up first. Never run a migration against production without a
#    restorable backup taken immediately before it.
mysqldump --single-transaction --routines --triggers \
  -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USERNAME" -p "$DB_DATABASE" \
  | gzip > "backups/ljholiday-$(date +%Y%m%d%H%M%S).sql.gz"

# 2. See what is pending before applying it.
php bin/console migrate:status

# 3. Apply.
php bin/console migrate:up

# 4. Confirm the application still starts clean.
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
composer install --no-dev --optimize-autoloader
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
composer install --no-dev --optimize-autoloader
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
`orders.reconcile`, `shelfpress.reconcile`), each self-perpetuating on its
own schedule. The dispatcher takes a MariaDB named lock, so overlapping
cron invocations are always safe no-ops, never a race:

```cron
*/15 * * * * cd /path/to/ljholiday.com && php bin/console queue:work >> storage/logs/cron.log 2>&1
```

Fifteen minutes matches GreenGeeks' minimum cron interval; use the host's
actual shortest allowed interval. `queue:work` running on schedule is
itself harmless while the business stays suspended and every activation
control is off (Section 6) — a scheduled `agent.reason` tick simply finds
nothing authorized to do and records a `note`; it is the owner's later,
explicit activation decisions that make it do anything externally visible.
Enable the cron job as part of initial deployment, not after activation.

## 6. Verification of initial suspended state

After every fresh install, and after any deployment, confirm the
application is actually suspended before leaving it unattended:

```bash
php bin/console verify:suspended
```

This checks seven independent conditions and fails if even one of them is
not in its safe/off state: `suspended=true`, `ai_daily_budget_cents<=0`,
`research_enabled=false`, `publication_enabled=false`,
`OUTBOUND_MAIL_ENABLED=false`, `CHECKOUT_ENABLED=false`,
`COMMERCE_LIVE_AUTHORIZED=false`. It exits `0` only when every condition
passes, printing `ok`/`FAIL` per line either way — so a single control left
on by mistake fails the whole check even if every other control is
correctly off. Migration 010 sets `suspended=true` and seeds
`ai_daily_budget_cents`/`research_enabled`/`publication_enabled` to their
safe defaults on any database that has never had them set, so a genuinely
fresh installation already passes this check before the owner changes
anything; `verify:suspended` is what confirms that, rather than assuming it.

## 7. Independent activation controls

Five capabilities are gated independently of one another, so turning one on
never implies any of the others are also on:

| Capability | Control | Where | How to check | How to turn on |
| --- | --- | --- | --- | --- |
| AI inference | `ai_daily_budget_cents` | `operational_settings` (runtime) | `bin/console settings:get ai_daily_budget_cents` | `bin/console settings:set ai_daily_budget_cents <cents>` |
| Commercial research | `research_enabled` | `operational_settings` (runtime) | `bin/console settings:get research_enabled` | `bin/console settings:set research_enabled true` |
| Correspondence | `OUTBOUND_MAIL_ENABLED` | `.env` (deployment) | read `.env`, or `preflight`'s communications check | edit `.env` once the business mailbox is provisioned, then redeploy |
| Publication | `publication_enabled` | `operational_settings` (runtime) | `bin/console settings:get publication_enabled` | `bin/console settings:set publication_enabled true` |
| Commerce | `CHECKOUT_ENABLED` (accept payment) + `COMMERCE_LIVE_AUTHORIZED` (charge for real) | `.env` (deployment) | read `.env`, or `preflight`'s commerce check | edit `.env` once Stripe is provisioned (and, separately, once ready to leave test mode), then redeploy |

Runtime-mutable controls (`ai_daily_budget_cents`, `research_enabled`,
`publication_enabled`) are deliberately **not** in `.env`: the owner flips
them without a redeploy, the same way `suspend`/`resume` already works.
Deployment-time controls (`OUTBOUND_MAIL_ENABLED`, `CHECKOUT_ENABLED`,
`COMMERCE_LIVE_AUTHORIZED`) pair with host-identity values that are only
meaningful once their real credential exists, so they travel with the
deployment that provisions that credential.

Suspension (`suspended`) sits above all five: it stops new discretionary
task claims — including `agent.reason` itself and agent-initiated
`outreach` — regardless of which of the five are individually on, while
existing fulfillment obligations (replying to someone who already reached
out, delivering what was already sold) keep running. The five controls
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

- [ ] **Database.** Production MariaDB credentials in `.env`
  (`DB_HOST`/`DB_PORT`/`DB_DATABASE`/`DB_USERNAME`/`DB_PASSWORD`), granted
  only on the `ljholiday` schema itself (never a wildcard grant).
- [ ] **Initial deployment.** GreenGeeks (or the chosen host) deployment
  access; `git pull --ff-only origin main` works from the production
  checkout; `composer install --no-dev` succeeds; `migrate:up` applies
  cleanly; `preflight` and `verify:suspended` both pass (Sections 2–6).
- [ ] **Cron.** `queue:work` scheduled at the host's shortest allowed
  interval (Section 5).
- [ ] **Commerce (Phase 2), when ready to accept payment:** a restricted
  Stripe secret key (test mode to start), webhook signing secret, and one
  or more test-mode Price IDs for LJHoliday's own products — separate from
  Shelfpress's. Set `CHECKOUT_ENABLED=true` only once these are real and
  `preflight` passes with them configured.
- [ ] **Commerce, live charges:** a separate, explicit decision to set
  `COMMERCE_LIVE_AUTHORIZED=true` and replace the Stripe key with a live
  one — never bundled with the step above.
- [ ] **Communications (Phase 3):** a dedicated mailbox (IMAP/SMTP
  credentials) receiving copies of `sales@`/`support@`/`info@`, alongside
  existing personal forwarding, not replacing it. Set
  `OUTBOUND_MAIL_ENABLED=true` only once this is real.
- [ ] **AI inference (Phase 4):** an Anthropic API key and its actual
  per-1k token pricing (`AnthropicProvider` is implemented against it
  already; confirm if a different provider is actually wanted). Leave
  `ai_daily_budget_cents` at `0` until ready for the agent to actually
  spend, then `bin/console settings:set ai_daily_budget_cents <cents>`.
- [ ] **Commercial research:** a Brave Search API key (or confirmation of a
  different provider) and its real per-query cost in
  `SEARCH_COST_CENTS_PER_QUERY` (`0` is the correct, honest value for a
  free-tier plan — not a placeholder). Leave `research_enabled=false`
  until ready, then `bin/console settings:set research_enabled true`.
- [ ] **Publication:** once a product's first deliverable and price are
  ready to actually go live, `bin/console settings:set publication_enabled
  true`.
- [ ] **Shelfpress reconciliation (Phase 5):** confirmation of whether
  LJHoliday's and Shelfpress's Stripe accounts are the same one —
  `ReconcileShelfpressHandler`'s scheduled sweep only finds anything if
  they are; harmless either way if not.
- [ ] **Backups.** A `backups/` directory (or equivalent) outside the web
  root, writable by the deployment user, with the dump command in Section 3
  actually run before every migration.
