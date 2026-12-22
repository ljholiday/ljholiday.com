# ljholiday.local

A small PHP application framework with Composer PSR-4 autoloading.

## Requirements

- PHP 8.2 or newer
- Apache with `mod_rewrite`, or any web server pointed at `public/`

## Setup

```bash
cp .env.example .env
composer install
php bin/console migrate:up
composer test
composer test:business
composer test:commerce
composer test:communications
composer test:agent
composer test:shelfpress
composer test:e2e
```

The web document root must be `public/`. Application routes live in `routes/web.php`.

## Structure

- `public/` is the only web entry point.
- `src/Framework/` contains reusable HTTP, routing, container, view, and application code.
- `src/App/` contains this site's controllers and business domain code.
  - `src/App/Database/` — the PDO connection factory and SQL migration runner.
  - `src/App/Business/` — the product registry, transaction ledger, activity log and operational settings.
  - `src/App/Tasks/` — the persistent task queue and its dispatcher.
  - `src/App/Commerce/` — Stripe Checkout, order fulfillment and refund/dispute handling.
  - `src/App/Communications/` — the shared `sales@`/`support@`/`info@` mailbox: IMAP ingestion, outbound mail, conversation threading and suppression.
  - `src/App/Agent/` — the AI provider interface, proposal cost/usage ledger, and the closed set of actions a proposal may actually execute.
- `config/config.php` is the only code that reads deployment environment values.
- `templates/` contains server-rendered views.
- `migrations/` holds numbered, checksummed SQL files applied by `bin/console migrate:up`.
- `docs/architecture.md` is the six-phase LJHoliday business architecture and provisioning checklist.

## Business infrastructure (Phase 1)

LJHoliday operates as a registry of products/services, a transaction ledger, and a
persistent task queue, all in the `ljholiday` MariaDB database.

- `bin/console migrate:status` / `migrate:up` — inspect and apply schema migrations.
- `bin/console product:list|create|publish|retire` — manage the product registry.
  A product's slug is dynamically routed at `/{slug}` once published (see
  `ProductController`); a short list of reserved slugs can never be registered.
- `bin/console ledger:report` — revenue/expense totals, overall and by product.
- `bin/console task:enqueue|task:list` — inspect or schedule queued work.
- `bin/console queue:work` — the single cron entry point. Schedule it at the host's
  shortest allowed interval; overlapping invocations are safe and no-op.
- `bin/console suspend|resume|settings:get|settings:set` — the global suspension
  switch and other runtime-mutable operational settings.
- `bin/console activity:attention` — decisions and failures awaiting the owner.
- `bin/console preflight` — verifies PHP, the database schema and configuration
  before relying on an environment.

## Commerce (Phase 2)

A `digital` product sells through Stripe Checkout. Its `metadata` carries
`stripe_price_id`, `amount_cents`, `currency` and a `download_path` relative
to `storage/products/` (outside the web root; `bin/console product:create`
sets this metadata as JSON). Visiting its slug renders a buy page that posts
to `/buy/{slug}`.

- `CheckoutService` creates the Checkout Session and a provisional order,
  rate-limited per remote address.
- `/stripe/webhook` verifies the signature and calls `FulfillmentService`,
  which records a `ledger_entries` revenue row keyed by `payment_intent` (a
  replayed webhook is a no-op, never a duplicate). The order's own page also
  confirms payment immediately on the buyer's return from Stripe, without
  waiting for the webhook.
- A refund or dispute webhook records a full reversal: a ledger expense row
  and an `order_reversals` entry; a reversed order can no longer be
  downloaded.
- `orders.reconcile` is a self-perpetuating task (see Phase 1's queue) that
  re-checks any order whose Checkout redirect or webhook never confirmed
  payment — the "fulfillment retry" for commerce.
- `bin/console order:list` — read-only order/financial diagnostics.
- `composer test:commerce` runs the full Checkout → fulfillment → webhook →
  refund → download cycle against a loopback Stripe fixture
  (`tests/fixtures/stripe-server.php`); it never touches a real Stripe account.

## Communications (Phase 3)

The three identities share one business mailbox; recipient identity is
resolved per message, not per connection.

- `IngestMailHandler` (`email.ingest`) is a self-perpetuating task, the same
  pattern as `orders.reconcile`: it polls the mailbox, threads and records
  each new message under `sales`/`support`/`info` by who it was addressed
  to, and folds bounce notifications back onto the outbound message they
  report on, suppressing that recipient. `ImapClient` speaks IMAP4rev1
  directly over a socket rather than depending on PHP's deprecated `imap`
  extension.
- `OutboundMessageService::compose()` is the only path allowed to originate
  outbound mail: it refuses a disabled environment, an unknown identity or a
  suppressed recipient, then records and queues the message for
  `SendOutboundMailHandler` (`email.outbound`) to deliver with the task
  queue's normal retry and backoff.
- `bin/console mail:send IDENTITY TO SUBJECT BODY`,
  `bin/console conversations:list [identity]`,
  `bin/console suppressions:list|add|remove`.
- `composer test:communications` runs composition, delivery, reply
  threading, inbound ingestion, duplicate prevention, bounce correlation and
  outbound authorization against a local mail-spool fixture and a loopback
  IMAP fixture (`tests/fixtures/imap-server.php`); no network access or real
  mailbox credentials are used.

## Autonomous agent (Phase 4)

The model never executes anything directly. It proposes one action from a
fixed, closed list; `AgentService` validates authorization before any of it
runs, and binds a reply's or outreach's recipient from the caller's own
`$context` — the model drafts content, never picks who it goes to.

- `AgentService::act(taskType, prompt, context)` refuses to call the
  provider at all if the owner has suspended discretionary activity, if
  today's AI spending would exceed `ai_daily_budget_cents`, or if
  `total_operating_capital_cents` (a $100 lifetime ceiling by default) would
  be exceeded. Both ceilings are enforced atomically — a named-lock
  reservation taken before the provider is ever called — so concurrent
  requests can never together overspend either one.
- The closed action set: `note`, `reply` and `outreach` (fulfillment and
  discretionary correspondence respectively, through Phase 3's
  `OutboundMessageService`), `set_objective`, `propose_opportunity`,
  `evaluate_opportunity`, `create_product` (only from an approved
  opportunity), `update_product_price`, `publish_product`, `retire_product`.
  Anything else, or a payload that fails validation, is recorded `rejected`,
  never run.
- `AnthropicProvider` calls the Anthropic Messages API and requires its
  reply to be exactly the proposal contract as JSON; a malformed or
  non-JSON reply is recorded `failed`, never trusted. It fails closed on
  unset or non-positive pricing rather than ever treating inference as free.
- `AgentReasoningHandler` (`agent.reason`) is a self-perpetuating task, the
  same pattern as `orders.reconcile`, that takes one bounded step on every
  active objective due — this, not manual CLI use, is what makes the agent
  actually run unattended.
- `bin/console agent:act TASK_TYPE PROMPT ['{"json":"context"}']`,
  `agent:proposals`, `agent:objective:set|list`, `agent:report`.
- `composer test:agent` runs the full authorization and action pipeline,
  including real concurrent requests against a shared budget, against a
  loopback fixture standing in for the Anthropic API
  (`tests/fixtures/anthropic-server.php`); no network access or real AI
  credential is used.

## Shelfpress reconciliation (Phase 5)

LJHoliday reconciles Shelfpress's Stripe transactions independently, with no
Shelfpress code change: Shelfpress already tags every Checkout Session and
PaymentIntent with `metadata.store_product = 'shelfpress_offline_v1'`, which
is enough on its own to identify and record its revenue, fees and refunds as
ledger entries attributed to no LJHoliday product.

- `ShelfpressReconciliationService::reconcileOne|reconcileRecent`,
  `ReconcileShelfpressHandler` (`shelfpress.reconcile`) sweeping Stripe on a
  schedule past a stored watermark.
- `LedgerRepository::totalsExcludingSource('shelfpress')` keeps Shelfpress's
  reconciled history out of the figure Phase 4's $100 operating-capital
  ceiling checks against.
- `bin/console shelfpress:reconcile PAYMENT_INTENT_ID`.
- `composer test:shelfpress` runs it against the loopback Stripe fixture;
  no connection to Shelfpress's own application or database is made.

## End-to-end acceptance (Phase 6)

`composer test:e2e` drives the complete autonomous operating cycle in one
continuous run — objective, opportunity, product creation, pricing,
publishing, a simulated customer and purchase, fulfillment, financial
results, and retiring the product — verifying suspension, both spending
ceilings, the opportunity-approval authorization boundary and failure
recovery (a replayed fulfillment) all hold mid-cycle, not only in each
phase's own isolated test.

## Adding a page

Add a controller under `src/App/Controller`, then register it in `routes/web.php`:

```php
$app->router()->get('/about', [AboutController::class, 'index'], 'about');
```

Controller constructor dependencies are resolved through the PSR-11 container.
# Captain Lonn James Holiday


## Philosophy

- Build simple things that work.
- Design for life, not likes.
- Software should be modular, maintainable, and humane.


I live mobile—boats, vans, Airbnbs, whatever keeps me moving forward.  
Always hacking, always shipping.  

Reach me: [ljholiday.com](https://ljholiday.com) 
