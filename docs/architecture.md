# LJHoliday business architecture

LJHoliday is the business operator running at `ljholiday.com`. Shelfpress is its
first product and stays on its own domain and deployment; this repository tracks
Shelfpress commercially (sales, acquisition, profitability) without touching its
code. New products are published as database-registered slugs under
`ljholiday.com/{slug}/`, not as new domains or deployments.

## Phase 1 — Business infrastructure (implemented)

- `migrations/` — numbered, checksummed SQL, applied by `bin/console migrate:up`
  (`src/App/Database/Migrator.php`). Refuses to run against any database other
  than the dedicated `ljholiday` schema.
- `products` table + `ProductRepository` — the product/service registry: slug,
  name, type, JSON metadata, and a draft → published → retired lifecycle. A
  fixed reserved-slug list stops a product from shadowing an application route
  or public asset path.
- `ProductController` + a catch-all `/{slug}` route — dynamic routing straight
  from the registry; only `published` products resolve, everything else 404s.
  Two product types exist today: `redirect` (an externally hosted product,
  e.g. Shelfpress) and `page` (a simple rendered description).
- `ledger_entries` table + `LedgerRepository` — revenue/expense attributed to a
  product (nullable for business-level entries), with an optional
  `external_reference` so replaying the same payment notification never
  double-counts.
- `tasks` table + `TaskQueue` + `Dispatcher` — a persistent, durable task
  queue. Tasks are `fulfillment` or `discretionary`. The dispatcher takes a
  MariaDB named lock so overlapping cron runs no-op instead of racing, reclaims
  tasks orphaned by a killed process, and retries a failing task with
  exponential backoff up to its `max_attempts` before marking it `failed`.
- `operational_settings` table + `OperationalSettings` — runtime-mutable
  settings such as the global suspension flag, distinct from deployment
  config in `.env`.
- `activity_log` table + `ActivityLog` — structured history of what happened
  and why; failures and suspensions set `requires_owner_attention` so
  `bin/console activity:attention` surfaces exactly what needs a human.
- `bin/console` — the single administration/diagnostics CLI (`migrate:*`,
  `product:*`, `ledger:report`, `task:*`, `queue:work`, `settings:*`,
  `suspend`/`resume`, `activity:attention`, `preflight`).
- `bin/console queue:work` is the single cron entry point. On GreenGeeks'
  15-minute minimum interval, schedule:
  `*/15 * * * * php /path/to/bin/console queue:work >> storage/logs/cron.log 2>&1`

Tested by `composer test` (framework) and `composer test:business` (schema,
registry, ledger, dispatcher, suspension — against the real `ljholiday`
database, self-cleaning so it leaves no residue).

## Phase 2 — Commerce (implemented)

Generalizes Shelfpress's own Stripe Checkout/webhook/reconciliation pattern
(`Shelfpress\Store`, `Operations`) into product-agnostic LJHoliday services,
reusing Phase 1's product registry, ledger and task queue rather than
building parallel infrastructure:

- `orders`, `order_reversals`, `checkout_rate_limits` tables (migration 002).
- `CheckoutService` — creates a Stripe Checkout Session for a `digital`
  product's configured price, with a provisional order and a privacy-
  preserving (HMAC-bucketed, no raw IP stored) hourly rate limit.
- `FulfillmentService` — verifies a completed session against the order and
  product it claims (price, amount, currency, line items), then records a
  deterministic ledger revenue entry keyed by `payment_intent`. A replayed
  confirmation is a no-op, never a duplicate; the AI-must-never-confirm-
  payment rule is structural here, not a policy note — only Stripe's own
  response decides, and this service is pure verification, nothing else.
  Reversal (`reverse()`) records a refund/dispute as a full ledger expense
  and blocks further downloads, keyed the same idempotent way.
- `StripeWebhookController` (`POST /stripe/webhook`) — verifies the signature
  (`Stripe\Webhook::constructEvent`) before anything else runs; a failed
  handler logs to `activity_log` with owner attention rather than losing the
  event silently.
- `OrderController` — the buyer's own order page confirms payment immediately
  on return from Stripe (best-effort, the webhook/reconcile task still backs
  it up) and serves the protected download once paid, from
  `storage/products/` (outside the web root; path-traversal-checked).
- `ReconcileOrdersHandler` (`orders.reconcile`) — a self-perpetuating Phase 1
  task: the "fulfillment retry" for an order whose redirect or webhook never
  confirmed payment, re-checking Stripe directly rather than waiting.
- `ProductController` gained a `digital` product type: a buy page posting to
  `/buy/{slug}`.

Tested by `composer test:commerce` against a loopback Stripe Checkout fixture
(`tests/fixtures/stripe-server.php`) — Checkout creation, immediate
confirmation, signed webhook fulfillment, an invalid signature, a refund
reversal, protected download, and rate limiting. No network access and no
real Stripe account are used. Blocked only on a restricted Stripe API key, a
webhook signing secret, and at least one real test-mode Price ID to register
an actual LJHoliday product with.

## Phase 3 — Communications

IMAP ingestion and SMTP delivery for `sales@`, `support@` and `info@`, each
its own conversation thread with customer history, duplicate/bounce/
suppression handling, and an audit trail in `activity_log`. Needs a dedicated
mailbox receiving copies of the existing forwards; the owner's personal inbox
is never touched. Incoming mail is untrusted data: it can create a task or an
activity-log entry, never grant authority.

## Phase 4 — Autonomous agent

A reasoning/execution split: an AI provider interface (configurable per task,
with cost/usage accounting) proposes actions; `OperationalSettings`,
`ProductRepository` and the ledger validate authorization, budget and
business rules before anything executes through the task queue. No shell
access, raw credentials, or arbitrary SQL for the model. Needs a hosted AI API
credential; the interface and the queue it proposes work into are Phase 1
infrastructure already.

## Phase 5 — Shelfpress commercial operation

Uses the ledger, product registry and (once Shelfpress itself is wired to it)
Phase 2's order/fulfillment model to attribute verified Shelfpress sales,
acquisition sources and costs, and Phase 4's agent to act on that
evidence (outreach, inquiry response, strategy adjustment) inside the
operating-authority limits below. The `shelfpress` product is already
registered (`redirect` → `https://shelfpress.ljholiday.com/`) so ledger
attribution has somewhere to point today.

## Phase 6 — Autonomous business expansion

Opportunity evaluation, demand validation and cost/return estimation feed new
`ProductRepository` entries through the same draft → published → retired
lifecycle. A product needing new executable code follows a separate, tested
release process; one that can be served as a `page`/`redirect` (or a future
registered type) can be created and published by the agent within its
authorized limits using only Phase 1 infrastructure.

## Operating authority

`operational_settings.suspended` is the global switch: `bin/console suspend`
stops new discretionary task claims while fulfillment tasks (existing
obligations) keep running; `resume` lifts it. The $100 initial-capital limit,
spend authorization and the rest of the operating boundaries become
enforceable application logic once Phase 2's ledger carries real transactions
and Phase 4's agent proposes spending — the mechanism (settings + ledger +
task categories) is already in place; the policy values are not yet wired to
anything that spends money, because nothing spends money yet.

## Provisioning checklist — owner-only

Nothing below blocks further development; each unblocks exactly the phase named.

- **Phase 2:** a restricted Stripe secret key, webhook signing secret, and one
  or more test-mode Price IDs for LJHoliday's own products (separate from
  Shelfpress's).
- **Phase 3:** a dedicated mailbox (IMAP/SMTP credentials) receiving copies of
  `sales@`, `support@`, `info@` — alongside the existing personal forwarding,
  not replacing it.
- **Phase 4:** a hosted AI API credential, and confirmation of which provider.
- **Production, when ready:** GreenGeeks (chi208) deployment access, the
  production `.env` values for the above, and explicit authorization to push
  to `origin/main` and pull on production — none of this repository's local
  development requires it.
