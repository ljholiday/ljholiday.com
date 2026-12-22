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

## Phase 3 — Communications (implemented)

- `contacts`, `conversations`, `messages`, `suppressions` tables (migration
  003). A conversation's `thread_key` anchors on the root Message-ID of its
  References chain (falling back to its own id for a brand-new thread, then
  to a normalized subject only if no id exists at all), so a reply always
  lands in the same conversation whichever side sent the message it replies
  to (`ConversationRepository::threadKeyFor()`).
- `ImapClient` — a minimal IMAP4rev1 client written directly over a TLS
  socket rather than PHP's `imap` extension, which is deprecated, often
  absent on shared hosting, and not present in this development
  environment either. Just enough of the protocol to log in, select a
  mailbox, search for unseen mail, fetch one whole message and mark it seen.
- `MessageParser` — turns a raw RFC 822 email into headers, a decoded
  text/plain body and threading fields (Message-ID, In-Reply-To,
  References). Attachments and other MIME parts are not business
  correspondence content and are not extracted.
- `IdentityResolver` — resolves which of `sales@`/`support@`/`info@` a
  message was addressed to from `Delivered-To`/`X-Original-To`/`To`,
  defaulting to `info` for anything unmatched.
- `IngestMailHandler` (`email.ingest`) — a self-perpetuating Phase 1 task,
  the same pattern as `orders.reconcile`: polls the shared business mailbox,
  threads and records each new message (`messages.message_id` is unique, so
  a message already seen is always a no-op), and folds bounce notifications
  back onto the outbound message they report on by matching a quoted
  Message-ID in the bounce body, suppressing that recipient. A message
  addressed to an unrecognized identity is not dropped; it is recorded under
  `info` for a human to redirect. No reply is ever generated automatically;
  Phase 3 records and threads, later phases decide what to say.
- `Mailer` — the same `mail()`/local-spool transport Shelfpress's
  `DeliveryMail` uses, generalized to send from any of the three identities
  and to carry `Message-ID`/`In-Reply-To` for threading.
- `OutboundMessageService` — the only path allowed to originate outbound
  correspondence: refuses a disabled environment, an unknown identity or a
  suppressed recipient before a message row ever exists, then records it and
  queues `SendOutboundMailHandler` (`email.outbound`) for delivery with the
  same retry/backoff as any other Phase 1 task.
- `bin/console mail:send`, `conversations:list`, `suppressions:list|add|remove`.
  `queue:work` also runs `email.outbound` and `email.ingest`; `preflight`
  additionally checks the communications tables and, when
  `OUTBOUND_MAIL_ENABLED` is set, that mail is actually deliverable.

Tested by `composer test:communications` against a local mail-spool fixture
standing in for `mail()` and a loopback IMAP fixture
(`tests/fixtures/imap-server.php`) standing in for the business mailbox — no
network access and no real credentials. Covers composition and delivery,
reply threading, inbound ingestion and conversation threading, duplicate
prevention, bounce correlation and suppression, and outbound authorization.
Blocked only on the dedicated business mailbox itself: until its IMAP/SMTP
credentials are provisioned, `IMAP_HOST` stays blank and `email.ingest` runs
as a harmless no-op on its normal schedule.

## Phase 4 — Autonomous agent (implemented)

The reasoning/execution split: `AiProvider` proposes one action for a task;
`AgentService` validates authorization before anything executes, and the
model's output is never code, SQL or a shell command — only an
`action_type` from a fixed, closed list plus a small, type-checked payload.

- `agent_proposals` table (migration 004) — every proposal, decided or not:
  its task, context, provider, model, token counts and cost, so usage and
  spend are fully accounted for whether or not a proposal was ever executed.
- `AgentService::act()` — checks `OperationalSettings` suspension and
  today's cumulative cost against `ai_daily_budget_cents` (an owner-set
  runtime setting, defaulting to 0: no budget means no provider call is ever
  attempted) before calling the provider at all. A malformed or
  unrecognized-action reply is never trusted: it is recorded `failed` or
  `rejected`, and nothing it named ever runs.
- `AgentActionExecutor` — the closed action set: `reply` (composes through
  Phase 3's `OutboundMessageService`, reusing its own suppression/
  authorization checks and its conversation) and `note` (an activity-log
  entry only, for when no action is warranted). Any other `action_type` is
  rejected before execution.
- `AnthropicProvider` — the one real `AiProvider` implemented today, calling
  the Anthropic Messages API and requiring its reply to be exactly the
  proposal contract as JSON. `AI_API_BASE` is overridable so tests run
  against a loopback fixture instead of the real API.
- `bin/console agent:act TASK_TYPE PROMPT ['{"json":"context"}']`,
  `agent:proposals`. `preflight` additionally checks that a non-zero AI
  budget has `AI_API_KEY`/`AI_MODEL` actually configured.

Tested by `composer test:agent` against a loopback fixture standing in for
the Anthropic Messages API — no network access and no real AI credential.
Covers the suspension and spending-ceiling checks both blocking a call
before it happens, a `note` action, a `reply` action that reuses Phase 3's
real outbound pipeline, a malformed provider reply, an unrecognized action
type, and a reply naming a conversation that does not exist. Blocked only on
a real hosted AI credential, confirmation of which provider to use in
production, and the owner setting a non-zero `ai_daily_budget_cents`.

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
- **Phase 4:** an Anthropic API key (`AnthropicProvider` is implemented
  against it already; confirm if a different provider is actually wanted),
  and the owner setting a non-zero `ai_daily_budget_cents`
  (`bin/console settings:set ai_daily_budget_cents <cents>`) once ready for
  the agent to actually spend on inference.
- **Production, when ready:** GreenGeeks (chi208) deployment access, the
  production `.env` values for the above, and explicit authorization to push
  to `origin/main` and pull on production — none of this repository's local
  development requires it.
