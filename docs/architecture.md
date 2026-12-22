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
Provider-agnostic throughout: nothing in `AgentService` or
`AgentActionExecutor` names Anthropic; `AnthropicProvider` is one
implementation of the `AiProvider` interface, not a dependency of it.

- `objectives`, `opportunities` tables (migration 005) — a persistent
  business objective, the opportunities proposed and evaluated under it, and
  (once approved) the product created from one.
- `agent_proposals` table (migration 004, hardened in 006) — every proposal,
  decided or not: its task, context, provider, model, token counts and a
  `DECIMAL(12,4)` cost, so a sub-cent charge never silently rounds to zero.
- `AgentProposalRepository::reserve()` — atomic budget enforcement. Takes a
  MariaDB named lock, sums already-committed cost (settled proposals, plus
  any reservation still within its five-minute window) against both
  ceilings, and only if the worst-case cost of this call still fits does it
  insert a placeholder row and release the lock, all before the provider is
  ever called. Two concurrent calls can never together overspend either
  ceiling. A rejected or failed-but-billed proposal still counts its real
  cost — rejecting the proposed action is not a refund of the inference call
  that produced it.
- `AgentService::act()` — refuses to call the provider at all if the owner
  has suspended discretionary activity, if today's `ai_daily_budget_cents`
  would be exceeded, or if the total `total_operating_capital_cents` ($100
  by default, across AI cost and every ledger expense together) would be
  exceeded. `$context` is supplied by the calling code, never the model, and
  is the sole source the executor trusts for a reply's or outreach's
  recipient — the model drafts content, never picks who it goes to.
- `AgentActionExecutor` — the closed action set, one bounded tool per
  capability: `note`, `reply` (fulfillment — composes through Phase 3's
  `OutboundMessageService` into the conversation `$context` authorized, not
  one the model names), `outreach` (discretionary customer acquisition — a
  new conversation with the contact `$context` authorized), `set_objective`,
  `propose_opportunity`, `evaluate_opportunity`, `create_product` (only from
  an *approved* opportunity), `update_product_price`, `publish_product`,
  `retire_product`. Any other `action_type`, or a payload that fails
  validation, is rejected before execution.
- `AnthropicProvider` — the one real `AiProvider` implemented today. Fails
  closed: both `ai_input_price_cents_per_1k` and `ai_output_price_cents_per_1k`
  must be positive before it will estimate a cost or make a call at all, so
  unset pricing can never look like free inference. `AI_API_BASE` is
  overridable so tests run against a loopback fixture instead of the real API.
- `AgentReasoningHandler` (`agent.reason`) — the actual autonomy: a
  self-perpetuating Phase 1 task, same pattern as `orders.reconcile`, that
  takes one bounded step on every active objective due (a 30-minute
  per-objective cooldown) through the same `AgentService::act()` path manual
  use goes through. Its context includes `financial_performance` (ledger
  totals, overall and by product) for financial evaluation and strategy
  adjustment. Manual CLI invocation alone was judged insufficient for
  autonomous operation; this is what makes it actually run unattended.
- Messages carry a `category` (migration 007): a reply to an existing
  conversation is `fulfillment`; agent-initiated outreach is `discretionary`,
  so suspension actually holds it. `SendOutboundMailHandler` revalidates
  suppression unconditionally and suspension for discretionary mail
  immediately before sending, not only at compose time.
- `bin/console agent:act TASK_TYPE PROMPT ['{"json":"context"}']`,
  `agent:proposals`, `agent:objective:set|list`, `agent:report` (a
  deterministic aggregation — owner reporting never itself costs an
  inference call). `preflight` additionally checks that a non-zero AI budget
  has `AI_API_KEY`/`AI_MODEL`/positive pricing actually configured.

Tested by `composer test:agent` against a loopback fixture standing in for
the Anthropic Messages API — no network access and no real AI credential.
Covers every action type, atomic reservation under real concurrency (two
`agent:act` processes against a one-reservation budget), fractional-cent
cost, fail-closed pricing, a reply/outreach bound to its authorized
recipient regardless of what the model proposes, the discretionary/
fulfillment split with suspension and suppression revalidated at send time,
and scheduled reasoning (including its cooldown) running with no CLI
invocation. Blocked only on a real hosted AI credential, confirmation of
which provider to use in production, and the owner setting a non-zero
`ai_daily_budget_cents`.

**Known gap:** "commercial research" has no external web-search tool behind
it — no search provider was specified or authorized, so the reasoning step's
only research is the business's own data (`financial_performance`, recent
proposals, the objective/opportunity it is working from). Wiring a real
external research capability needs the owner to choose and authorize a
provider, the same way Phase 4 itself needed an AI credential.

## Phase 5 — Shelfpress reconciliation (implemented)

Evaluated whether LJHoliday can independently reconcile Shelfpress
transactions through Stripe using identifiers Shelfpress already generates:
yes, with zero coupling and no Shelfpress code change. Shelfpress's own
`Store::checkout()` already tags every Checkout Session and PaymentIntent it
creates with `metadata.store_product = 'shelfpress_offline_v1'`
(`shelfpress.ljholiday.local/src/Store.php`) — enough on its own to identify
its transactions straight from Stripe.

- `ShelfpressReconciliationService` — `reconcileOne($paymentIntentId)` for a
  specific transaction, or `reconcileRecent($since)` searching Stripe
  directly for Shelfpress's metadata. Records gross revenue, the Stripe fee,
  and any refund/dispute as separate `ledger_entries` rows
  (`source = 'shelfpress'`, `external_reference = 'shelfpress:{id}'`,
  idempotent), attributed to no LJHoliday product — no competing order or
  fulfillment record is ever created. Shelfpress remains solely responsible
  for delivering what it sold.
- `ReconcileShelfpressHandler` (`shelfpress.reconcile`, migration 008) — a
  self-perpetuating Phase 1 task, same pattern as `orders.reconcile`,
  sweeping Stripe on a schedule past a watermark
  (`shelfpress_reconciled_until`). If LJHoliday and Shelfpress ever turn out
  to be on different Stripe accounts, the search simply returns nothing — a
  safe no-op either way, so running it unconditionally carries no risk.
- `LedgerRepository::totalsExcludingSource('shelfpress')` — Shelfpress's
  reconciled history is excluded from the figure Phase 4's $100
  operating-capital ceiling checks against; that cap bounds what the
  autonomous agent itself spends, not a pre-existing, independently-run
  storefront it does not control.
- `bin/console shelfpress:reconcile PAYMENT_INTENT_ID` for a specific
  transaction on demand.

Tested by `composer test:shelfpress` against a loopback Stripe fixture with
payment intents written directly as files, standing in for transactions
Shelfpress already created in Stripe — LJHoliday only ever reads them, and
no connection to the real Shelfpress application or database is made.

## Phase 6 — Autonomous expansion (implemented)

The full product lifecycle — discovering, evaluating, creating, pricing,
publishing, selling, fulfilling, measuring and retiring — is exercised
end to end in `composer test:e2e`, in one continuous narrative rather than
each mechanism proven only in isolation: an objective is received, the agent
identifies and evaluates an opportunity, creates a `digital` product from the
approved one, prices and publishes it, acquires a simulated customer through
`outreach`, a simulated buyer completes Checkout and is fulfilled through the
real Phase 2 path (not the agent's own — a customer buying is not something
the agent does on anyone's behalf), financial results land in the ledger,
and — using those real results — the agent retires the product and closes
the objective. Suspension, the daily AI budget ceiling, the
opportunity-approval authorization boundary (a product cannot be created
from an opportunity nobody evaluated), and failure recovery (a replayed
fulfillment, as a retried webhook would cause, never double-records revenue)
are all verified mid-cycle in this same run, not only in each phase's own
isolated test.

Live commercial evidence (Phase 2 transactions, Phase 5's reconciled
Shelfpress history) will inform actual business decisions once real traffic
exists; it was never a prerequisite for building any of the above.

## Operating authority

`operational_settings.suspended` is the global switch: `bin/console suspend`
stops new discretionary task claims (including `agent.reason` and
agent-initiated `outreach` mail) while fulfillment tasks — existing
obligations, including a reply to someone who already reached out — keep
running; `resume` lifts it. `ai_daily_budget_cents` paces the agent's AI
spend per day; `total_operating_capital_cents` ($100 by default) is the
lifetime ceiling across AI cost and every LJHoliday-originated ledger
expense together (Shelfpress's own reconciled history is excluded — see
Phase 5). Both are enforced atomically, before the agent ever calls a
provider, by `AgentProposalRepository::reserve()`.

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
  the agent to actually spend on inference. A real external research/search
  provider, if commercial research should ever go beyond the business's own
  data (see Phase 4's known gap above).
- **Phase 5:** confirmation of whether LJHoliday's and Shelfpress's Stripe
  accounts are actually the same one — `ReconcileShelfpressHandler`'s
  scheduled sweep only finds anything if they are; a specific
  `payment_intent` can always be reconciled on demand either way via
  `shelfpress:reconcile`.
- **Production, when ready:** GreenGeeks (chi208) deployment access, the
  production `.env` values for the above, and explicit authorization to push
  to `origin/main` and pull on production — none of this repository's local
  development requires it.
