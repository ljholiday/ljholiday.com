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
- `StripeProductService::ensureProductAndPrice()` (Phase 4) is what actually
  puts a real Stripe Price behind a `digital` product's `stripe_price_id`.
  Duplicate prevention is Stripe's own Price `lookup_key`
  (`'ljholiday-' . $slug`), unique only among *active* prices: re-pricing at
  an unchanged amount/currency reuses the existing price id; a changed
  amount deactivates the old price before creating a new one under the same
  key, so a product is never simultaneously priced by two active prices.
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
`AgentActionExecutor` names Anthropic, OpenAI or Ollama; `AnthropicProvider`,
`OpenAiProvider` and `OllamaProvider` are interchangeable implementations of
the `AiProvider` interface, not a dependency of it, selected per call by
reasoning tier (`ModelTier`/`ModelRouter` — see below), not by name.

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
  that produced it. The reservation itself comes from
  `AiProvider::estimateMaxCostCents($prompt, $context)`, which must account
  for the provider's own system prompt and request-envelope overhead, not
  only the caller's text — a fixed chars-per-token ratio applied to the
  prompt alone is not a safe upper bound. When a call's billing outcome is
  genuinely unknown — `curl_exec()` returned no response at all, as distinct
  from a definite non-200 (cost is zero) or a malformed 200 (cost is known
  from `usage`) — `AiProviderUncertainException` leaves the proposal
  `status='uncertain'` with its worst-case reservation untouched rather than
  settling it to any guessed amount, until the owner reconciles it against
  the provider's real billing record (`resolveUncertain()`,
  `agent:uncertain`, `agent:reconcile`).
- `AgentService::act()` — refuses to call the provider at all if the owner
  has suspended discretionary activity, if today's `ai_daily_budget_cents`
  would be exceeded, or if the total `total_operating_capital_cents` ($100
  by default, across AI cost, every ledger expense and every administrative
  expense together) would be exceeded. `$context` is supplied by the calling
  code, never the model, and
  is the sole source the executor trusts for a reply's recipient — the
  model drafts content, never picks who it goes to. There is no
  agent-initiated action that starts a new conversation of its own: email
  exists only to reply to one already underway.
- `AgentActionExecutor` — the closed action set, one bounded tool per
  capability: `note`, `reply` (fulfillment — composes through Phase 3's
  `OutboundMessageService` into the conversation `$context` authorized, not
  one the model names), `set_objective`, `propose_opportunity`,
  `evaluate_opportunity`, `research_market` (runs a real search via
  `CommercialResearchService`, persisting every result as evidence),
  `create_product` (only from an *approved* opportunity; a `digital`
  product's `content` is the model's own real deliverable text, 200–20,000
  characters, written to `storage/products/{slug}.txt` by the executor
  itself — the path is always derived from the slug server-side, never
  taken from the model's payload), `update_product_price` (provisions a
  real Stripe Product/Price via `StripeProductService` for a `digital`
  product), `publish_product`, `retire_product`. Any other `action_type`, or
  a payload that fails validation, is rejected before execution.
- `CommercialResearchService` / `SearchProvider` — a provider-independent
  commercial-research capability: `SearchProvider` is the interface,
  `BraveSearchProvider` the one concrete implementation today
  (`SEARCH_API_KEY`/`SEARCH_API_BASE`), mirroring the `AiProvider`/
  `AnthropicProvider` split so no business logic names a specific search
  provider. `research_evidence` (migration 009) persists exactly what was
  found — query, provider, source URL, title, snippet — evidence only,
  never a manufactured demand score, and never a source of contacts;
  evaluation of what that evidence means remains the model's own
  `evaluate_opportunity` judgment.
- `ProspectRepository` / `prospects` table (migration 009) — historical
  record of a retired cold-contact pipeline (`discover_prospect`,
  `qualify_prospect`, `outreach`), preserved per the owner's explicit
  instruction but no longer reachable from any agent action: the agent has
  no action that discovers, qualifies or contacts a prospect. Customer
  acquisition now happens by a buyer finding a published product through
  the public site, with no agent-initiated contact preceding it. The table
  and `bin/console prospects:list [STATUS]` remain for inspecting that
  history only.
- Reasoning tiers (architectural reference: mind.elonn.com's own tier
  design, no runtime dependency on it) — `ModelTier` (`frontier`, `cheap`,
  `in_house`) and `ModelRouter` resolve an `AiProvider` per call. Each tier
  independently configures its own provider, model, availability and
  per-million-token pricing (input, cached input, output); provider
  credentials are shared across tiers. Only `frontier` is enabled by
  default. A tier that is disabled, or enabled with no model name, falls
  back to `frontier`; if `frontier` itself cannot resolve, `ModelRouter`
  returns `UnavailableAiProvider`, which fails closed from
  `estimateMaxCostCents()` itself — before `AgentService` would ever
  reserve anything — so a fallback can never spend what a properly
  configured tier would not also have been allowed to.
  `AnthropicProvider`, `OpenAiProvider` and `OllamaProvider` are
  interchangeable implementations of the one `AiProvider` contract; business
  logic (`AgentService`, `AgentActionExecutor`) never references a provider
  or model name directly, only the contract and the tier requested.
  `ProposalContract` holds the single system prompt and JSON-proposal
  validation every provider shares, so switching providers never changes
  what counts as a valid action. `ModelPricing` fails closed exactly as
  before: a tier's input and output price per million tokens must both be
  positive before it will estimate a cost or make a call at all. Frontier
  alone falls back to the legacy `AI_API_KEY` / `AI_MODEL` / `AI_MAX_TOKENS`
  / `AI_INPUT_PRICE_CENTS_PER_1K` / `AI_OUTPUT_PRICE_CENTS_PER_1K` keys when
  its own `MODEL_FRONTIER_*` keys are unset (pricing converted to the new
  per-million unit, `ModelPricing::fromLegacyCentsPer1k`), so an
  already-configured deployment keeps working unchanged. `*_API_BASE` /
  `OLLAMA_URL` are overridable so tests run against loopback fixtures
  instead of the real APIs.
- `administrative_expenses` table (migration 012) + `AdministrativeExpenseRepository`
  — a billable provider call made outside any `agent_proposals` task: a
  manual or diagnostic verification against a real AI or search provider.
  Never a fabricated `agent_proposals` row (there is no task, action or
  rationale to put there) and never a `ledger_entries` row (`amount_cents`
  there is whole cents only; provider usage is billed in fractional cents).
  `recordEstimated()`/`confirm()` mirror `AgentProposalRepository`'s own
  reserve-then-settle lifecycle (`status`: `estimated` until the real
  outcome is known, then `confirmed` at the provider's real, sub-cent-precise
  charge — a failed-but-billed call still confirms at its real incurred
  cost, never left at zero or silently dropped); `recordConfirmed()`
  reconciles a call that already happened, with no estimate phase, at its
  real, already-known cost. Both `AgentService::act()` and
  `CommercialResearchService::research()` add this table's running total
  into the same `total_operating_capital_cents` check they already enforce,
  so an administrative call counts against the ceiling exactly like a
  settled proposal does. `bin/console model:diagnostic TIER
  MAX_COST_CENTS PROMPT` runs one real, minimal, owner-initiated call
  against a tier's resolved provider — refusing before the call, and
  recording nothing at all, if the worst-case estimate exceeds the given
  cap; otherwise recording it as estimated beforehand and confirmed
  afterward. It calls the provider's `propose()` directly, never through
  `AgentService::act()`, so nothing it returns is ever executed and the
  owner's suspension setting is never touched. `bin/console
  administrative:record PROVIDER MODEL_OR_- COST_CENTS DESCRIPTION
  [PROMPT_TOKENS] [COMPLETION_TOKENS]` records a call that already happened
  outside either command. `agent:report` shows the running administrative
  total, and how much of it is still only estimated, alongside the AI and
  ledger totals it already reported.
- `AgentReasoningHandler` (`agent.reason`) — the actual autonomy: a
  self-perpetuating Phase 1 task, same pattern as `orders.reconcile`, that
  takes one bounded step on every active objective due (a 30-minute
  per-objective cooldown) through the same `AgentService::act()` path manual
  use goes through. Its context carries enough persistent state that the
  model can determine its own next action rather than being told one:
  every existing product business-wide (slug, status, type, price,
  whether it has a deliverable), recent research evidence for the
  objective, recent proposals, and `financial_performance` (ledger totals,
  overall and by product). Manual CLI invocation alone was judged
  insufficient for autonomous operation; this is what makes it actually
  run unattended.
- Messages carry a `category` (migration 007): a reply to an existing
  conversation is `fulfillment`, the only kind of outbound correspondence
  the agent can originate, so suspension actually holds any of it that is
  discretionary. `SendOutboundMailHandler` revalidates suppression
  unconditionally and suspension for discretionary mail immediately before
  sending, not only at compose time.
- `bin/console agent:act TASK_TYPE PROMPT ['{"json":"context"}']`,
  `agent:proposals`, `agent:uncertain`, `agent:reconcile ID COST_CENTS`,
  `agent:objective:set|list`, `agent:report` (a deterministic aggregation —
  owner reporting never itself costs an inference call), `research:run
  QUERY [OBJECTIVE_ID]`, `prospects:list [STATUS]` (historical records
  only), `model:diagnostic TIER
  MAX_COST_CENTS PROMPT`, `administrative:record PROVIDER MODEL_OR_-
  COST_CENTS DESCRIPTION [PROMPT_TOKENS] [COMPLETION_TOKENS]`. `preflight`
  additionally checks that a non-zero AI budget has a usable frontier tier
  — resolved through `ModelRouter` exactly as a real call would be, legacy
  or per-tier configuration alike — and that the
  `research_evidence`/`prospects`/`administrative_expenses` tables exist.

Tested by `composer test:agent`, `composer test:model-router` and
`composer test:administrative-expenses` against loopback fixtures standing
in for the Anthropic Messages, OpenAI Responses, Ollama chat, Brave Search
and Stripe APIs — no network access and no real credential. Covers every
action type, atomic reservation under
real concurrency (two `agent:act` processes against a one-reservation
budget), fractional-cent cost, fail-closed pricing, an uncertain-outcome
reservation preserved then reconciled, a reply bound to
its authorized target regardless of what the model proposes, grounded
research (rejected without real evidence on file), real Stripe product/price provisioning and
its duplicate-prevention/re-pricing behavior, the discretionary/fulfillment
split with suspension and suppression revalidated at send time, and
scheduled reasoning (including its cooldown) running with no CLI
invocation. Blocked only on a real hosted AI credential, a real Brave
Search (or other) API key, confirmation of which providers to use in
production, and the owner setting a non-zero `ai_daily_budget_cents`.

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
  for delivering what it sold. A refund or dispute is delta-tracked, not
  recorded once: `external_reference` carries the *cumulative* refunded
  amount (`'shelfpress:{id}:refund:{totalCents}'`), so only the increase
  since the last recorded amount is ever added — a partial-then-full refund
  is two correct entries summing to the real total, and re-examining an
  unchanged transaction is a safe no-op.
- `recheckRefunds($lookbackDays = 90, $limit = 50)` — re-`retrieve()`s every
  Shelfpress revenue entry's payment intent recorded within the lookback
  window and re-runs the same recording logic on each. This is what catches
  a refund or dispute issued long after the original discovery sweep
  already passed a transaction by: `reconcileRecent()`'s own watermark
  (`shelfpress_reconciled_until`) only ever looks forward by Stripe creation
  time, so it would never re-examine something it already found once.
- `ReconcileShelfpressHandler` (`shelfpress.reconcile`, migration 008) — a
  self-perpetuating Phase 1 task, same pattern as `orders.reconcile`,
  sweeping Stripe on a schedule past the watermark and then calling
  `recheckRefunds()` on every run. If LJHoliday and Shelfpress ever turn out
  to be on different Stripe accounts, both simply return nothing — a safe
  no-op either way, so running them unconditionally carries no risk.
- `LedgerRepository::totalsExcludingSources(['shelfpress', 'provenance_disclosure'])`
  — every standalone business's reconciled history is excluded from the
  figure Phase 4's $100 operating-capital ceiling checks against; that cap
  bounds what the autonomous agent itself spends, not a pre-existing,
  independently-run storefront it does not control. See Phase 12f for
  Provenance Disclosure's own, identically structured reconciliation.
- `bin/console shelfpress:reconcile PAYMENT_INTENT_ID` for a specific
  transaction on demand — refuses the same way the scheduled sweep does
  while `shelfpress_reconciliation_enabled` is false; a manual invocation
  is never a bypass of that setting.

Tested by `composer test:shelfpress` against a loopback Stripe fixture with
payment intents written directly as files, standing in for transactions
Shelfpress already created in Stripe — LJHoliday only ever reads them, and
no connection to the real Shelfpress application or database is made.

## Phase 6 — Autonomous expansion (implemented)

The full product lifecycle — researching, discovering, evaluating,
creating, pricing, publishing, acquiring a customer, selling, fulfilling,
measuring and retiring — is exercised end to end in `composer test:e2e`,
driven entirely through the real scheduled dispatcher (`AgentReasoningHandler`
and `SendOutboundMailHandler`, the same handlers a production cron would
run), never by the test calling individual agent actions with hand-picked
payloads. The test supplies nothing but one business objective and
authorized operating limits: no finished product, no prospective customer,
and no predetermined Stripe Price ID. External conditions are simulated by
fixtures — a loopback search fixture for market conditions, a loopback
Stripe fixture for payment events, and (standing in for the AI provider's
responses, exactly as those two fixtures stand in for their own services)
`tests/fixtures/anthropic-brain-server.php`, which computes its decision
from the same context `AgentReasoningHandler` really builds. The business
logic that connects one decision to the next throughout is the real
`AgentReasoningHandler`/`AgentService`/`AgentActionExecutor` code under
test, not the fixture.

In one continuous run: the agent proposes and (grounded in persisted
research evidence) evaluates an opportunity, creates a `digital` product
with its own generated deliverable content, provisions a real Stripe price
for it, and publishes it — and only once it is published and priced does
a simulated buyer find it through the public site and complete Checkout
and get fulfilled through the real Phase 2 path (not the agent's own — a
customer buying is not something the agent does on anyone's behalf, and
no agent-initiated contact precedes it). Financial results land in the ledger, and — using those real
results — the agent retires the product and closes the objective.
Suspension, the daily AI budget ceiling, and failure recovery (a replayed
fulfillment, as a retried webhook would cause, never double-records
revenue) are all verified mid-cycle in this same run, not only in each
phase's own isolated test.

Live commercial evidence (Phase 2 transactions, Phase 5's reconciled
Shelfpress history) will inform actual business decisions once real traffic
exists; it was never a prerequisite for building any of the above.

## Phase 7 — Production hardening (implemented)

Addresses an independent review of Phase 6, ahead of a suspended production
installation. Full deployment procedure in `docs/deployment.md`.

- **Retrieval and evaluation of original sources.** `research_evidence`
  (migration 010) gained `retrieval_status`/`retrieved_excerpt`:
  `PageContentFetcher` actually fetches each search result's own URL (not
  just its snippet) the moment `CommercialResearchService` persists it.
  `evaluate_opportunity`'s approval path now *requires* a non-empty
  `evidence_ids` payload naming evidence that actually exists, was
  actually `fetched`, and belongs to the same objective — `opportunities`
  gained a matching `evidence_ids` JSON column recording exactly which
  evidence backed the decision. Rejecting an opportunity needs no evidence.
- **Prospect authorization independent of model rationale.** `prospects`
  gained `opportunity_id`, `source_url`, `contact_invitation_signal`
  columns (migration 010). `discover_prospect` required an
  `opportunity_id` in the payload and independently verified, in code, that
  the opportunity was `approved` (permitted purpose), that the cited
  evidence was `fetched` and belonged to the same objective (source), and
  that the evidence's own retrieved content actually contained a literal
  contact-invitation phrase — a fixed, auditable check against the real
  page, never the model's rationale text, which stayed purely advisory.
  `discover_prospect`, `qualify_prospect` and `outreach` were later
  retired from the action set entirely, per a permanent operating
  principle against unsolicited commercial contact of any kind: the
  `prospects` table and these columns remain only as a historical record
  of that pipeline.
- **Stripe test mode enforced structurally.** `StripeGateway::client()` —
  the single construction point the Stripe SDK goes through for both
  Checkout and product/price provisioning — refuses any `STRIPE_SECRET_KEY`
  that is not `sk_test_`/`rk_test_`-prefixed unless the new
  `COMMERCE_LIVE_AUTHORIZED` env flag is explicitly `true`, independent of
  `APP_ENV`. Live provisioning requires a separate, explicit authorization,
  never an implication of "this is production."
- **Every test isolates its own records, preserves everything else, and
  refuses to run in production.** `ljholiday` is the one local
  development/testing database — there is no separate test database.
  Every `composer test:*` suite, `test:e2e` included, scopes its own
  mutations to rows it tagged itself, captures and restores any
  `operational_settings` value it changes, and now also calls
  `refuseInProduction()` (`tests/support.php`) immediately after loading
  `bootstrap/app.php`, exiting before any query runs if `APP_ENV` is
  `production` — regardless of which database that would point at.
  `tests/e2e.php`'s own task-rescheduling (`$tick()`) is itself scoped:
  `email.outbound` acceleration only touches messages addressed to the
  test's own contact; `agent.reason` is the one global, self-perpetuating
  reasoning clock every objective already shares by design, not
  another objective's data. Order lookups (`tests/e2e.php`,
  `tests/commerce.php`) are scoped by `product_id`, never "the most
  recently created order system-wide." `operational_settings` and the
  `tasks` table are shared, global state on the one real `ljholiday`
  database, with no per-test copy of either, so the five suites that
  temporarily flip a global setting or run the task `Dispatcher`
  (`business`, `agent`, `communications`, `e2e`, `shelfpress`) each call
  `acquireSharedTestLock()` (`tests/support.php`) immediately after
  connecting, holding a single named `GET_LOCK` for the rest of the
  process. Without it, a second test process started while the first is
  still running could see the first's temporarily-enabled setting and act
  on it for real, or have its own pending tasks claimed by the first's
  `Dispatcher::run()` under those widened settings; the lock serializes
  every such process against every other one instead, so their
  settings-mutating windows never overlap. A read-only suite that touches
  neither (`commerce`, the framework `run.php`) never acquires it.
- **Research expenditure inside the operating budget; the remaining
  inference-reservation uncertainty closed.** `CommercialResearchService::research()`
  itself (not its callers) now reserves `research.cost_cents_per_query`
  against the same daily/total budget ceilings `AgentProposalRepository`
  already enforces for AI inference, refusing to run — before any provider
  call — exactly as `AgentService::act()` already did, and covering both
  the agent's own `research_market` action and the owner's manual
  `research:run` CLI equally. `SEARCH_COST_CENTS_PER_QUERY=0` is the
  correct, honest value for a free-tier plan, not a placeholder.
  `AnthropicProvider`'s cost reservation no longer estimates the request
  envelope's overhead from a guessed flat allowance; it measures the exact
  JSON request body that will actually be sent
  (`AnthropicProvider::requestBody()`), used identically by the real call
  and by `estimateMaxCostCents()`, closing the remaining source of
  uncertainty rather than tuning the guess.
- **A fresh installation defaults to suspended.** Migration 010 sets
  `suspended=true` unconditionally and seeds `ai_daily_budget_cents`,
  `research_enabled`, `publication_enabled` to their safe/off defaults —
  correcting migration 001, which had seeded `suspended=false`.
  `research_enabled` and `publication_enabled` (both
  `operational_settings`, runtime-mutable, independent of each other and of
  `suspend`/`resume`) gate `research_market` and `publish_product`
  respectively; `COMMERCE_LIVE_AUTHORIZED` (above) is a fifth, and
  `shelfpress_reconciliation_enabled` (also independent of all of these) a
  sixth. See "Operating authority" below and `docs/deployment.md` Section 7
  for the complete table.
- `bin/console verify:suspended` — checks all eight discretionary/external-
  activity conditions independently and fails if even one is not off,
  rather than assuming a fresh install is safe.
- **`PageContentFetcher` is SSRF-safe before research is ever enabled.** A
  search result's url is attacker-influenceable content, never a trusted
  internal value: the resolved address itself must be public (no
  loopback/private/link-local/reserved range, IPv4 or IPv6), the
  connection is pinned to that exact, already-checked address
  (`CURLOPT_RESOLVE`) so a later DNS change can never redirect it
  somewhere unchecked, and a redirect is followed manually, re-validating
  every hop the same way rather than letting curl follow one unchecked.
  `allow_private_hosts` (`PAGE_FETCHER_ALLOW_PRIVATE_HOSTS`) exists only
  for `tests/agent.php`/`tests/e2e.php`'s own loopback fixture; `preflight`
  fails outright if it is ever set in real configuration.

Tested by the expanded `composer test:agent` (evidence-gated opportunity
approval, the research-budget reservation, the
`research_enabled`/`publication_enabled` gates, and `StripeGateway`'s
live/test-mode enforcement) and by `composer test:e2e`, both against the
real `ljholiday` database.

## Phase 8 — Admin dashboard (implemented)

A private, single-owner login at `/admin/login`, gating every `/admin*`
route, and a dashboard at `/admin` with five sections: Financials,
Activity, Commerce, Infrastructure, and Controls. The owner
email-notification system is Phase 9, below.

- **Isolation.** `AdminAuthMiddleware` is the application's one piece of
  global middleware (`Application::middleware()`, previously unused). It
  acts only on paths starting with `/admin`; every other request —
  including the entire public storefront, which has no session or login
  concept of its own — passes through untouched and never starts a
  session.
- **Credential.** `ADMIN_PASSWORD_HASH` (`.env`) holds only
  `password_hash()` output, never the plaintext password. A blank hash
  fails every login attempt — the correct, fail-closed default before this
  is provisioned. `preflight` rejects a configured hash that does not look
  like real bcrypt/argon2 output, to catch the password itself being pasted
  in by mistake.
- **Session.** `AdminSession` wraps native PHP sessions: a dedicated cookie
  (`ljholiday_admin_session`, path `/admin`, `HttpOnly`, `SameSite=Strict`,
  `Secure` when `APP_ENV=production`), a session-bound CSRF token verified
  on every POST, session id and token regeneration on login, and both idle
  (`ADMIN_SESSION_IDLE_MINUTES`, default 30) and absolute
  (`ADMIN_SESSION_ABSOLUTE_HOURS`, default 12) expiration, either of which
  logs the session out exactly as `logout()` would.
- **Rate limiting.** `LoginAttemptRepository` records every attempt
  (success and failure) against the real client address in
  `admin_login_attempts` (migration 013) and refuses further attempts —
  including a correct password — once `ADMIN_LOGIN_MAX_ATTEMPTS` failures
  (default 5) land within the trailing `ADMIN_LOGIN_LOCKOUT_MINUTES`
  (default 15). The table prunes rows older than 24 hours on every write;
  deliberately no separate scheduled task for a table this small and
  self-bounding.
- **No accounts system.** One owner, one password, no roles, no additional
  authentication factor, no external dependency — by explicit instruction,
  not an oversight.
- **Financials.** Revenue, expenses, net profit, and remaining operating
  capital (mirroring `agent:report`'s own formula), administrative/
  diagnostic expense totals, per-product totals, recent ledger entries,
  and Stripe's own reported balance where checkout is enabled.
- **Activity.** Objectives, opportunities, recent agent decisions/actions
  (`agent_proposals`), recent research evidence, and the general
  `activity_log`.
- **Commerce.** Products, prospects, paid orders, refunds, and recent
  correspondence.
- **Infrastructure.** System load, memory and disk (Linux `/proc/meminfo`
  and `disk_free_space()`), queue health (counts by status plus recent
  failed tasks), and provider configuration/reachability — reported from
  configuration presence and the Stripe balance call already made for
  Financials, never a fresh live call made just to render this page.
- **Controls.** Suspend/resume, the AI daily budget and total operating
  capital, and objective create/update, all through a new
  `AdminControlsController`. Every control action is recorded in the same
  `ActivityLog` `bin/console suspend`/`resume` already write to, marked as
  coming from the dashboard, so the audit trail never has to guess which
  interface made a change.

Tested by `composer test:admin-auth` and `composer test:admin-dashboard`,
sharing `startAdminTestServer()`/`adminTestRequest()`/
`adminTestExtractCsrf()` (`tests/support.php`) — the only suites that
drive a real local HTTP server running the actual application rather than
calling `$app->handle()` in-process, since PHP's native session and
cookie handling only behaves faithfully across genuine HTTP requests.
`test:admin-auth` covers unauthenticated redirect, CSRF rejection (missing
and wrong token), a wrong password, rate limiting (the configured number
of tries are each checked normally; the next attempt after that many
failures is locked out, including a correct password), successful login
and dashboard access, CSRF-token rotation on login, explicit logout, and
idle-session expiration. `test:admin-dashboard` covers every section
actually rendering real data (a marked objective created for the test),
and every control action actually changing the real database — suspend/
resume, a real numeric budget saved and a non-numeric one ignored,
objective creation and update, and an invalid status value refused
without corrupting the row — restoring whatever the installation's own
suspended/budget state was beforehand.

## Phase 9 — Owner reporting (implemented)

Automatic email notifications, independent of ChatGPT or the coding agent:
every six hours (commercial progress and expenditure), daily (a financial
and operational summary), and immediately for a first sale, a critical
failure, depleted operating capital, or anything else already marked as
needing owner attention.

- **Transport.** `OwnerNotificationService::send()` composes a message and
  calls `Mailer::send()` directly — the same transport the business's own
  correspondence uses, but bypassing `OutboundMessageService` entirely.
  This is a deliberate choice: owner reporting is operational visibility,
  not autonomous business activity, so it must work regardless of
  suspension or `OUTBOUND_MAIL_ENABLED`. A blank or invalid
  `OWNER_NOTIFICATION_EMAIL` makes `send()` return `false` silently, never
  throw — every caller stays safe whether or not the address has been
  provisioned yet.
- **Immediate notifications, centralized.** Rather than instrument every
  call site that already decides something needs the owner's attention,
  `ActivityLog::record()` itself now enqueues an `owner_notification.immediate`
  task (category `fulfillment`) whenever `requiresOwnerAttention` is true.
  Every existing caller — an uncertain or failed provider call
  (`AgentService`), a task's final failure after exhausting retries
  (`Dispatcher`), an inbound-mail processing problem (`IngestMailHandler`),
  a Stripe webhook failure (`StripeWebhookController`) — now notifies the
  owner with no change of its own. Two new callers were added for this
  phase: the first paying customer, detected in
  `FulfillmentService::fulfillFromSession()` via
  `LedgerRepository::isFirstEverRevenue()` (true exactly when the entry
  just recorded was the only revenue row in the table); and the total
  operating-capital ceiling being found exhausted during scheduled
  reasoning, detected in `AgentReasoningHandler`'s existing
  `catch (DomainException)` block by checking the exception's message for
  the total-capital wording specifically (never the routine, expected
  daily-budget refusal, and never a suspension refusal).
- **Capital-depletion dedup.** Reasoning that finds capital exhausted
  notifies once per distinct ceiling value, not once per cycle: it records
  the ceiling it last notified about in `operational_settings` under
  `capital_depleted_notified_for`, and only notifies again once the owner
  changes `total_operating_capital_cents` to any other value — raising the
  ceiling to let the agent keep working requires no separate
  acknowledgment step anywhere a budget can be changed.
- **Scheduled reports.** `owner_notification.six_hourly` and
  `owner_notification.daily` are self-perpetuating recurring tasks, seeded
  once by migration 014, same pattern as `agent.reason` and
  `orders.reconcile`. Both are category `fulfillment` — a deliberate
  semantic extension of that category beyond pure order fulfillment:
  visibility into the business's state is exactly what the owner needs
  while deciding whether to resume, not a commercial decision suspension
  should block. The six-hourly report mirrors `agent:report`'s own
  operating-capital formula (duplicated, not abstracted, consistent with
  this codebase's existing triplication of that exact formula); the daily
  report covers ledger totals overall and by product, queue health by
  status, and anything still awaiting owner attention in `activity_log`.
- **Manual verification.** `bin/console owner_notification:test` sends one
  real test email through the same path, so the owner can confirm
  `OWNER_NOTIFICATION_EMAIL` is reachable without waiting for a scheduled
  report or a real event.
- **Known trade-off.** Any existing test that exercises a
  `requiresOwnerAttention: true` code path now also leaves an
  `owner_notification.immediate` row pending in the shared `tasks` table.
  This is harmless today — local development's `OWNER_NOTIFICATION_EMAIL`
  stays unconfigured, so the handler's `send()` call silently no-ops when a
  real `queue:work` run eventually claims that row — but it means safety
  here rests on that address staying unconfigured in this environment,
  not on any cleanup of test-origin rows. Consistent with this codebase's
  existing norm of never scrubbing historical `tasks`/`activity_log` rows
  across repeated test runs, no retrofit was made to every existing test
  file that touches a `requiresOwnerAttention: true` path.

Tested by `composer test:owner-notifications`: `ActivityLog`'s auto-enqueue
(and that a routine entry enqueues nothing), the capital-depletion
notification and its dedup across three distinct ceiling values (via a
real `AgentReasoningHandler` run — the reasoning-provider client is
configured against an unreachable address purely so `ModelRouter::clientFor()`
can resolve one at all; `reserve()`'s budget check still refuses before
that client's `propose()` is ever called), all three handlers actually
composing and sending mail to a local spool file and the six-hourly/daily
handlers re-enqueueing their own next run, and that a blank owner address
sends nothing. `isFirstEverRevenue()` is checked only for consistency with
the real row count, never forced true: this shared development database
already has real revenue history from other suites, and the "first sale"
trigger cannot be honestly exercised without destroying that history.

## Phase 10 — Public presence and acquisition architecture (in progress)

A deliberate shift in how LJHoliday acquires customers: not by contacting
prospects, but by publishing things worth discovering, following and
trusting. Permanent operating principles: no unsolicited sales email, no
automated direct-message campaigns, no purchased contact lists, no fake
identities or fabricated testimonials, no repetitive promotional posting,
no manufactured engagement, no disguising commercial interests, no
publication quotas that reward noise. Email remains available for
customer service, transactional correspondence, requested proposals and
replies to an established conversation — never to start one (see Phase 4's
retirement of `discover_prospect`/`qualify_prospect`/`outreach` above).
Recommended build order: a genuinely useful public website, then an
autonomous Bluesky presence, then continuous social listening and
commercial research — this phase covers only the first.

- **`/website` (`WebsiteController`).** A directory path under the existing
  domain, not a subdomain, registered ahead of the `/{slug}` catch-all
  exactly like `/admin` is; `website` is reserved in
  `ProductRepository::RESERVED_SLUGS` so a product can never claim it.
  `/website` lists the business's actual published `digital` products
  (queried live, never hardcoded) with an honest empty state when there
  are none yet, and links to the site's free resources.
- **A free interactive resource, not a lead magnet.** `/website/calculator`
  is a cash-flow forecasting calculator: given a starting cash balance,
  monthly revenue, monthly expenses and the average days customers take to
  actually pay, it projects a month-by-month cash balance and demonstrates
  that a business can be profitable every month and still go cash-negative
  purely from the collection delay. No email address or registration is
  requested or required, and nothing entered is sent anywhere — the whole
  projection runs client-side in `public/assets/calculator.js`.
- **The application's first JavaScript**, by the owner's explicit,
  precedent-setting authorization — this codebase had none before. Kept
  to exactly what the calculator needs: no framework, no build step, no
  third-party script, a single `<script defer>` file. The chart is drawn
  as a plain SVG via `document.createElementNS`, not a charting library.
- **`public/assets/website.css`** is a separate stylesheet from
  `admin.css`: the admin console is a restrained dark operations display,
  but the public site is the thing a stranger is meant to discover and
  trust, so it uses a light, readable theme of its own.

An autonomous Bluesky presence, continuous social listening/commercial
research, a persistent record of communities and their participation
rules, and acquisition attribution are now built — see Phase 12.

**Commercial ownership is the agent's, not ours.** The owner provides
infrastructure, authority, capital and constraints; the agent owns
commercial execution and quality. `AgentReasoningHandler`'s own reasoning
prompt states this explicitly: publishing a product is an action,
successfully presenting and selling it is the objective, and the agent is
expected to inspect its own public-facing work as a prospective customer
would, correct deficiencies with the capabilities it has, and report —
via `note` — any capability that prevents a satisfactory result, rather
than treat successful execution of an action as itself a satisfactory
outcome. The capabilities below exist specifically to let the agent
fulfill this responsibility, rather than only perform it in principle.

### Structured inspection and visual evaluation

`inspect_website` calls Google's PageSpeed Insights (Lighthouse) API —
free, no infrastructure of our own — for performance, accessibility, SEO
and best-practices scores plus the specific audits that failed, against
either the agent's own published pages or a competitor's. Lighthouse's
own `final-screenshot` audit already returns a real rendered screenshot
of the page, which is sufficient for genuine visual judgment; no separate
screenshot provider was introduced. `WebsiteInspectionService` reserves
and settles its cost through the same `AgentProposalRepository` ledger
every AI call uses, gated independently by `research_enabled`, and
records each inspection (scores, issues, screenshot) via
`WebsiteInspectionRepository`. `AgentReasoningHandler` surfaces each
inspection's scores and issues as text context on the next reasoning
cycle and attaches its screenshot, when present, as an image to the
reasoning call itself — the agent sees the page, not just a number.

### Image input, on the existing budget

`AiProvider::propose()`/`estimateMaxCostCents()` accept an `$images`
parameter (a list of `data:` URIs), implemented for all three providers
(OpenAI, Anthropic, Ollama) in each one's own content-block shape. There
is no separate budget pool for visual reasoning: an image's estimated
token cost (`model.image_tokens_per_image`, a conservative flat estimate
— no real tokenization formula exists for a hypothetical configured
model) is added to the same worst-case reservation every call makes
against `ai_daily_budget_cents`/`total_operating_capital_cents`, and the
real settled cost always comes from the provider's own reported usage,
exactly as it already did for text.

### Declarative site creation and presentation management

The agent never writes raw HTML, CSS or JavaScript. `create_site`,
`update_site_page`, `publish_site`, `retire_site` and `revert_site_page`
let it build independent public sites under their own directory
(`SiteRepository`/`SitePageRepository`), each page a closed, validated
grammar (`SitePresentationSchema`/`SitePresentationValidator`) of
sections — `hero`, `text_block`, `feature_grid`, `product_list`, `cta` —
rendered into trusted, escaped HTML by `SitePresentationRenderer`. There
is deliberately no testimonial section type: fabricated testimonials are
excluded by the grammar itself, not by prompt instruction. A
`product_list` section always queries real, currently published products
live; the agent can reference them but never fabricate one. Five closed
theme presets (`public/assets/themes.css`) give each site real, distinct
visual design without the agent touching CSS directly. Every page write
is a new, insert-only version (`site_page_versions`); nothing is ever
overwritten or deleted, so `revert_site_page` is itself just another new
version, and full history always stays on file.

The permanent storefront (`SiteRepository::PERMANENT_SLUG`) is one
specific site row the agent cannot retire. Its pages take a narrower
"presentation skin" (`theme_key` plus an optional headline/subcopy)
rather than full sections, layered over the existing, already-working
storefront logic — `WebsiteController`, `ProductController` and
`OrderController` read this skin for the `index`, `calculator`, `product`,
`buy` and `order` pages and fall back to their current hardcoded copy
when none has been set. This is how `update_site_page` reaches the
actual product purchase pages, bringing them inside the agent's
presentation authority alongside sites it builds from nothing. Slugs are
checked for collision across both products and agent-created sites in
both directions, so the two namespaces can never overlap.

## Phase 11 — Per-product presentation, engineering escalation and acquisition measurement

Closes three gaps a production inspection found directly: a purchase
page carrying only a product's name, price and a buy button; the owner
manually relaying the agent's own flagged capability gaps to an
engineering session; and no way to tell "no demand" apart from "no
visitors" apart from "visitors, no sales."

**Per-product commercial presentation.** The permanent storefront's
page-level skin (Phase 10) is one visual setting shared across every
product's purchase page — it was never, and still isn't, a place for
product-specific sales copy. `update_product_presentation` and
`revert_product_presentation` write a closed, bounded, insert-only
versioned spec (`ProductPresentationSchema`/`ProductPresentationValidator`/
`ProductPresentationRepository`) — a headline, a description, up to six
highlights — scoped to one real product by id, distinct from
`update_product_price`, which only sets what a customer pays, never what
they are told. No field exists for a customer quote or testimonial, for
the same structural reason `SitePresentationSchema` excludes that section
type. `ProductController` reads the product's own current version and
renders it on `product.php`/`buy.php`, taking priority over the shared
page skin's headline/subcopy whenever one exists. `AgentReasoningHandler`
now includes each product's own `name` and current `presentation` (or
`null`, when none has ever been written) in context — a reasoning cycle
that did not itself create a product can still fully evaluate and revise
what it says, rather than knowing only a slug and a price.

**Engineering escalation without owner relay.** `report_technical_limitation`
writes to a dedicated `engineering_tickets` queue
(`EngineeringTicketRepository`), deduplicated against any other still-open
report describing the same limitation, separate from the general-purpose
`note` action. `bin/console engineering:tickets` / `engineering:resolve`
are the intake and resolution interface; open and recently-resolved
tickets also appear on the admin dashboard's Infrastructure page and in
the attention strip, and both are fed back into `AgentReasoningHandler`'s
own context (`engineering_tickets.open`/`recently_resolved`), so the
agent can avoid re-reporting what is already on file and notice a
capability that has since been added. This closes the *reporting* loop
end to end without the owner ever copying diagnostic text between
agents. It does not, by itself, make *resolution* unattended: an
engineering session (interactive, like this one, or a future scheduled
one) still has to actually read the queue and act — a ticket sitting open
is accurate, not a sign the mechanism failed.

**Customer-acquisition measurement.** `page_views` records one
incrementing counter per subject (a product or an agent-created site) per
calendar day — no IP address, session id or other visitor-identifying
data at all — via `PageViewRepository::record()`, called from
`ProductController`/`SiteController` on every real page view.
`OrderRepository::paidCountsByProduct()` gives the matching real
conversion numerator. `AgentReasoningHandler`'s `products` context now
carries each product's `views_last_7_days`, `views_all_time`,
`paid_orders_all_time` and a `conversion_rate` that is `null` — not `0` —
when there have been no views at all to divide by, so the reasoning
prompt can tell a distribution problem (no views) apart from a
presentation/positioning/pricing problem (views, no sales) rather than
reaching for the same fix regardless of which is actually true. The same
numbers appear on the admin dashboard's Commerce page.

## Phase 12 — Autonomous organic customer acquisition (implemented)

Generalizes Phase 10's acquisition principles (no unsolicited contact, no
automated DMs, no purchased lists, no fabricated engagement or
testimonials, no disguised commercial interest) from one business's
website into continuous, multi-platform, multi-business participation —
the agent discovering opportunities, running campaigns, publishing and
replying, and measuring the resulting revenue, without routine owner
involvement. No paid advertising anywhere in this phase. Everything below
lives in this application and its existing `ljholiday` database; no new
repository or database was created, and no live external platform call is
ever made outside production — every adapter is proven only against its
own loopback fixture, exactly like every existing AI/search/Stripe
provider in this codebase.

**Multi-business and identity foundation.** `businesses`
(`BusinessRepository`) gives LJHoliday, Shelfpress and Provenance
Disclosure each their own row — `website_url`, brand voice, value
proposition, and whether a local reconciliation integration exists for
them — with existing `products`/`objectives` rows backfilled onto it, so
nothing before this phase changed behavior. `identities`
(`IdentityRepository`) distinguishes a `test` identity (the existing
cross-application John James identity) from a `business_representative`
identity, with `identity_business_affiliations` recording who is
authorized to speak for which business; no fabricated representative
identity is ever seeded; a real one is the owner's to add, either as a
new `identity:create ... business_representative` or, when it is
genuinely the same real person already standing behind an existing
identity elsewhere, `identity:promote` (requires a real bio; never
reversed by itself -- `identity:suspend` is how to stop using one).
`social:account:add` checks this classification before it will register
any real account, refusing a `test` identity outright.

**Social accounts and platform adapters.** `social_accounts`
(`SocialAccountRepository`) records one connected account per identity
per business per platform, with `credential_env_ref` naming an `.env`
variable — never storing, logging or placing the actual secret in agent
context, the same discipline `STRIPE_SECRET_KEY`/`AI_API_KEY` already
follow. `PlatformAdapter`/`PlatformAdapterRegistry` (mirroring
`AiProvider`/`ModelRouter`) give each platform its own adapter declaring
only the capabilities it and the account actually have. Bluesky,
Mastodon and Reddit are built to full depth against loopback fixtures; a
generic forum adapter covers read-only community intelligence from plain
RSS/Atom feeds. Facebook, Instagram, Pinterest, YouTube, LinkedIn and X
are built to the same interface but fail closed
(`UnavailablePlatformAdapter`) behind their platform's own
business-verification, paid-API-access or partner-program gate —
documented per platform, never represented as operational before that
gate is actually met. `bin/console social:account:add|list|verify|disable|resume`
are the only owner-only, credential-bearing entry points; no agent action
ever creates, authenticates or holds a social account credential.

**Continuous social listening and community intelligence.**
`communities` (`CommunityRepository`) records a community's own rules,
audience and commercial-participation restrictions once discovered, so
they are enforced automatically rather than re-read by the model every
time. `discoveries` (`DiscoveryRepository`), unique on
`(platform_key, external_post_id)`, structurally prevent ever recording
or evaluating the same public post twice. `SocialListeningService` runs
each enabled account's adapter `search()` against the same
objective/product/audience data `CommercialResearchService` already
reads, reserving and settling cost through the same
`AgentProposalRepository` budget ledger every other AI call uses. New
agent actions: `run_social_listening`, `evaluate_discovery`,
`record_community_intelligence`.

**Campaigns, content and conversations.** `campaigns`/
`campaign_social_accounts`/`campaign_evaluations`
(`CampaignRepository`) carry a campaign's hypothesis, audience, channels,
schedule and resource allocation through an explicit-verb lifecycle —
`create_campaign`, `update_campaign_strategy`, `activate_campaign`,
`pause_campaign`, `terminate_campaign`, `evaluate_campaign` — matching
the existing product lifecycle's style rather than one generic "update."
`social_publications` (`SocialPublicationRepository`) records every
publish attempt, queued then delivered asynchronously by
`SocialPublishHandler`, never synchronously inside the reasoning cycle;
an adapter call with no definite HTTP outcome leaves the row
`status = 'uncertain'` for the next sweep to resolve rather than
guessing, the same `AiProviderUncertainException` pattern Phase 4 already
established. `publish_social_content`/`respond_to_discovery` let the
model draft grounded content — there is deliberately no testimonial
field, the same structural exclusion `SitePresentationSchema` already
uses — but the executor, not the model, resolves the account and
enforces the target community's own recorded restrictions before ever
queuing a row. `social_conversations`/`social_messages`
(`SocialConversationRepository`) thread replies the same way Phase 3
threads email; a conversation marked `declined` structurally blocks any
further `reply` action into that thread — the social analogue of
`SuppressionRepository` — and `respond_to_discovery` is the only path
that opens one, always in reply to an already-public post, never a cold
message.

**Acquisition attribution.** `referrals`/`referral_conversions`
(`ReferralRepository`) carry a random, opaque `ljref` token embedded
directly in a published URL's query string — no cookie, no
fingerprinting, nothing that identifies a visitor — straight through
whichever business's own checkout flow to Stripe Checkout Session and
PaymentIntent `metadata.ljh_ref`, reconciled at the one point every real
sale already passes through: the ledger entry each business's own
reconciliation records. `create_referral_link` is its own action (no
same-call return value, like every other action here); the resulting URL
becomes visible to the model only on the *next* reasoning cycle, via
`AgentReasoningHandler`'s `acquisition.referral_links` context, the same
way `research_market`'s findings surface through `research_evidence`
rather than as a direct return value. LJHoliday's own checkout
(`CheckoutController`/`CheckoutService`/`FulfillmentService`) and
Shelfpress's (`shelfpress.ljholiday.local`, Phase 5) both thread an
optional, additive `ljref` parameter through to Stripe metadata with zero
behavior change when it is absent. **Provenance Disclosure reconciliation**
(`ProvenanceDisclosureReconciliationService`/`ReconcileProvenanceDisclosureHandler`,
`provenance_disclosure.reconcile`) mirrors Phase 5's Shelfpress
reconciliation field-for-field — its own `metadata.store_product =
'provenance_disclosure_v1'`, its own independently configured
`ProvenanceDisclosureStripeGateway`/`PROVENANCE_DISCLOSURE_STRIPE_SECRET_KEY`
(whether it shares LJHoliday's Stripe account is an open question,
resolved the same way Phase 5 resolves it for Shelfpress: a safe no-op if
not), its own `provenance_disclosure_reconciliation_enabled` activation
control and `bin/console provenance_disclosure:reconcile`. Every
cross-business attribution path verifies the referral's own `business_id`
before recording a conversion, so a token meant for one business is never
attributed to another's sale. `LedgerRepository::totalsExcludingSources(['shelfpress', 'provenance_disclosure'])`
keeps both standalone businesses' reconciled history out of the agent's
own operating-capital ceiling.

**Reasoning, financial control and dispatcher integration.** Every new
action type still runs only through the single existing
`AgentService::act()` path, so the same suspension check and
`ai_daily_budget_cents`/`total_operating_capital_cents` ceilings that
already gate every other action gate these too — there is no second,
uncapped spending path. Two independent `operational_settings` controls,
`social_listening_enabled`/`social_publication_enabled`, are off by
default; `social_accounts.status` is the per-account/per-platform
independent kill switch, so one platform's failure or suspension can
never disable another's. `AgentReasoningHandler`'s existing per-objective
context gained a full `acquisition` block — connected account health,
open discoveries, active campaigns, community intelligence, recent
referral links — so the one existing reasoning loop reasons about
acquisition the same cycle it already reasons about products and
research, not a second, parallel loop. `SocialAccountHealthCheckHandler`
periodically re-verifies every non-suspended account and raises
`ActivityLog::record(requiresOwnerAttention: true)` on failure, which
already auto-triggers an owner notification with no new wiring.
`report_technical_limitation` (Phase 11) is reused as-is for
acquisition-side capability gaps.

**Admin dashboard.** `/admin/acquisition` (`AdminDashboardController::acquisition`)
shows every business's own connected accounts and health, campaigns with
`ReferralRepository::attributionForCampaign()`-derived conversions,
revenue and CAC, open discoveries, open conversations, recent referral
links, and every queued publication across all businesses. A dedicated
`AdminAcquisitionController` (mirroring the separation between page
rendering and `AdminControlsController`'s own actions) gives the owner
the two new activation toggles plus per-account suspend/resume and
per-campaign pause/terminate, each recorded in the same `ActivityLog`
`bin/console suspend`/`resume` already write to. An invalid transition
(pausing an already-paused campaign, resuming an account that was never
disabled) is refused silently and redirects back, the same
plain-HTML-form tolerance `AdminControlsController` already applies to
an invalid objective status.

Tested by `composer test:acquisition` (full lifecycle: discovery,
evaluation, campaign, publication and reply through the real dispatcher,
duplicate-discovery prevention, community-restriction enforcement,
declined-thread suppression, referral-link creation, budget/suspension
enforcement reused from Phase 4), `composer test:shelfpress` and
`composer test:provenance-disclosure` (attribution-specific assertions
added to each), `composer test:admin-dashboard` (the Acquisition page
and every one of its own controls, against the real database through a
real local HTTP server, exactly like every other dashboard page), and
every adapter's own fixture-backed unit coverage.

## Operating authority

`operational_settings.suspended` is the global switch: `bin/console suspend`
stops new discretionary task claims (including `agent.reason`) while
fulfillment tasks — existing obligations, including a reply to someone who
already reached out — keep running; `resume` lifts it. `ai_daily_budget_cents` paces the agent's AI
spend per day; `total_operating_capital_cents` ($100 by default) is the
lifetime ceiling across AI cost and every LJHoliday-originated ledger
expense together (Shelfpress's own reconciled history is excluded — see
Phase 5). Both are enforced atomically, before the agent ever calls a
provider, by `AgentProposalRepository::reserve()`.

Suspension sits above, and independently of, five further activation
controls — `ai_daily_budget_cents` itself, `research_enabled`,
`OUTBOUND_MAIL_ENABLED`, `publication_enabled`, and
`CHECKOUT_ENABLED`/`COMMERCE_LIVE_AUTHORIZED` — each of which must be
separately turned on before its own capability does anything externally
visible, resumed or not. A fresh installation starts suspended with all
five off (migration 010; verified by `bin/console verify:suspended`). Full
table in `docs/deployment.md` Section 7.

## Provisioning checklist — owner-only

The full, step-by-step production provisioning checklist, deployment and
rollback procedure, migration/backup procedure, cron configuration and
activation-control reference live in `docs/deployment.md`. Nothing below
blocks further development; each unblocks exactly the phase named.

- **Phase 2:** a restricted Stripe secret key, webhook signing secret, and one
  or more test-mode Price IDs for LJHoliday's own products (separate from
  Shelfpress's).
- **Phase 3:** a dedicated mailbox (IMAP/SMTP credentials) receiving copies of
  `sales@`, `support@`, `info@` — alongside the existing personal forwarding,
  not replacing it.
- **Phase 4:** a credential for whichever provider the frontier reasoning
  tier is configured to use (Anthropic, OpenAI and Ollama are all
  implemented; `cheap`/`in_house` tiers are optional, independently
  opt-in), a Brave Search API key (`BraveSearchProvider` is implemented
  against it already; confirm if a different search provider is actually
  wanted), and
  the owner setting a non-zero `ai_daily_budget_cents`
  (`bin/console settings:set ai_daily_budget_cents <cents>`) once ready for
  the agent to actually spend on inference.
- **Phase 5:** confirmation of whether LJHoliday's and Shelfpress's Stripe
  accounts are actually the same one — `ReconcileShelfpressHandler`'s
  scheduled sweep only finds anything if they are — and the owner's
  separate decision to turn `shelfpress_reconciliation_enabled` on, which
  the scheduled sweep and a manual `shelfpress:reconcile` both respect
  equally; disabled means disabled for either one.
- **Phase 12:** per-platform social account credentials (an app password for
  Bluesky, an access token for Mastodon, OAuth client credentials for
  Reddit — each named by `social_accounts.credential_env_ref`, added only
  via `bin/console social:account:add`, never stored in the database);
  for Facebook, Instagram, Pinterest, LinkedIn, YouTube and X, that
  platform's own business-verification, paid-API-access or
  partner-program approval, researched and recorded per platform in this
  document's adapter descriptions above — each fails closed until its own
  gate is actually met; a `PROVENANCE_DISCLOSURE_STRIPE_SECRET_KEY`
  (separate from LJHoliday's own `STRIPE_SECRET_KEY`, since whether the
  two accounts are actually the same one is, like Shelfpress, an open
  question); and the owner's separate decision to turn
  `social_listening_enabled`, `social_publication_enabled` and
  `provenance_disclosure_reconciliation_enabled` on, independently of
  each other and of every other activation control.
- **Phase 7 / production, when ready:** GreenGeeks (chi208) deployment
  access, the production `.env` values for the above, explicit
  authorization to push to `origin/main` and pull on production, and —
  separately from provisioning any of the above — the owner's own decision
  to flip each of the six independent activation controls on, one at a
  time (`docs/deployment.md` Sections 6–9). None of this repository's local
  development requires any of it.
