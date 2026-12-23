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
composer test:model-router
composer test:administrative-expenses
composer test:admin-auth
composer test:admin-dashboard
composer test:owner-notifications
composer test:shelfpress
composer test:provenance-disclosure
composer test:acquisition
composer test:e2e
```

Every `composer test:*` suite, including `test:e2e`, runs against the real
`ljholiday` database — the single local development/testing database — and
refuses to run at all if `APP_ENV=production` (`tests/support.php`). Each
suite isolates its own test-tagged records, preserves everything else, and
restores any `operational_settings` value it changed.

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
  - `src/App/Agent/` — the AI provider interface, commercial research, proposal cost/usage ledger, and the closed set of actions a proposal may actually execute.
- `config/config.php` is the only code that reads deployment environment values.
- `templates/` contains server-rendered views.
- `migrations/` holds numbered, checksummed SQL files applied by `bin/console migrate:up`.
- `docs/architecture.md` is the phased LJHoliday business architecture and provisioning checklist.
- `docs/deployment.md` is the production deployment procedure: configuration template, preflight, migration/backup, deploy/rollback, cron, suspended-state verification, the independent activation controls, the consolidated owner provisioning checklist, and the Stripe restricted key's minimum permissions.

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
- `bin/console verify:suspended` — confirms every discretionary and
  external-activity control (suspension, AI budget, research, publication,
  correspondence, checkout, live-commerce authorization) is actually off;
  fails if even one is left on. See `docs/deployment.md`.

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
runs, and binds a reply's target from the caller's own `$context` — the
model drafts content, never picks who it goes to. There is no
agent-initiated action that starts a new conversation of its own: email
exists only to reply to one already underway (see "No unsolicited
commercial contact" below).

- `AgentService::act(taskType, prompt, context)` refuses to call the
  provider at all if the owner has suspended discretionary activity, if
  today's AI spending would exceed `ai_daily_budget_cents`, or if
  `total_operating_capital_cents` (a $100 lifetime ceiling by default) would
  be exceeded. Both ceilings are enforced atomically — a named-lock
  reservation taken before the provider is ever called — so concurrent
  requests can never together overspend either one.
  `AiProvider::estimateMaxCostCents($prompt, $context)` is what that
  reservation is sized from, so it must account for the provider's own
  system prompt and request-envelope overhead, not just the caller's text —
  a fixed chars-per-token ratio is not by itself a safe upper bound. When a
  call's outcome is genuinely unknown (no HTTP response reached us at all,
  as opposed to a definite non-200 or a malformed 200), the reservation is
  preserved rather than settled: the proposal is left `status='uncertain'`
  with its worst-case cost intact until the owner reconciles it against the
  provider's real billing record (`agent:uncertain`, `agent:reconcile`).
- The closed action set: `note`, `reply` (fulfillment correspondence
  through Phase 3's `OutboundMessageService`, bound to an authorized,
  already-existing conversation only), `set_objective`,
  `propose_opportunity`, `evaluate_opportunity`, `research_market`,
  `create_product` (only from an approved opportunity; a `digital`
  product's `content` is the real deliverable text the model generates,
  written to `storage/products/{slug}.txt`, not a path it supplies),
  `update_product_price`, `publish_product`, `retire_product`,
  `inspect_website`, `create_site`, `update_site_page`, `publish_site`,
  `retire_site`, `revert_site_page` (Phase 10, below),
  `update_product_presentation`, `revert_product_presentation`,
  `report_technical_limitation` (Phase 11, below). Anything else, or a
  payload that fails validation, is recorded `rejected`, never run.
- Reasoning runs on one of three independently configurable tiers —
  `frontier`, `cheap`, `in_house` (`ModelTier`/`ModelRouter`, architectural
  reference: mind.elonn.com's own tier design, no runtime dependency on
  it). Each tier picks its own provider (`AnthropicProvider`,
  `OpenAiProvider` or `OllamaProvider` — interchangeable implementations of
  one `AiProvider` contract), model and per-million-token pricing; provider
  credentials are shared across tiers. Only `frontier` is enabled by
  default; a disabled or unconfigured tier falls back to `frontier`, and an
  unconfigured `frontier` fails closed (`UnavailableAiProvider`) rather
  than ever proceeding unpriced. Every provider requires its reply be
  exactly the shared proposal contract as JSON (`ProposalContract`); a
  malformed or non-JSON reply is recorded `failed`, never trusted. Pricing
  fails closed (`ModelPricing`) on an unset or non-positive rate rather
  than ever treating inference as free.
- `AgentReasoningHandler` (`agent.reason`) is a self-perpetuating task, the
  same pattern as `orders.reconcile`, that takes one bounded step on every
  active objective due — this, not manual CLI use, is what makes the agent
  actually run unattended. Its context carries every existing product,
  recent research evidence, and financial performance overall and by
  product, so the model can determine its own next action rather than
  being told one.
- `bin/console agent:act TASK_TYPE PROMPT ['{"json":"context"}']`,
  `agent:proposals`, `agent:uncertain`, `agent:reconcile ID COST_CENTS`,
  `agent:objective:set|list`, `agent:report`.
- `composer test:agent` runs the full authorization and action pipeline,
  including real concurrent requests against a shared budget, against
  loopback fixtures standing in for the Anthropic, Brave Search and Stripe
  APIs (`tests/fixtures/anthropic-server.php`,
  `tests/fixtures/search-server.php`, `tests/fixtures/stripe-server.php`);
  no network access or real credential is used.
- `composer test:model-router` covers the tier architecture itself:
  legacy-to-per-million pricing conversion, tier enable/fallback resolution
  (including a missing shared credential and both the requested tier and
  frontier failing to resolve), the OpenAI and Ollama providers' own
  transport (`tests/fixtures/openai-server.php`,
  `tests/fixtures/ollama-server.php`), and — the property this feature
  must never weaken — that a fallback call is reserved and settled against
  the real operating budget exactly like a direct one, and that an
  unresolvable tier never reserves anything at all.
- A billable provider call made outside any `agent_proposals` task — a
  manual or diagnostic verification against a real AI or search provider —
  is recorded in `administrative_expenses`
  (`AdministrativeExpenseRepository`), never as a fabricated
  `agent_proposals` row and never as a `ledger_entries` row (whose
  `amount_cents` is whole cents only; provider usage is billed in
  fractional cents). Each row is `estimated` (a worst-case figure reserved
  before the real outcome is known) until `confirm()` settles it to the
  provider's real, sub-cent-precise charge — both states count toward
  `total_operating_capital_cents`, the same ceiling `AgentService` and
  `CommercialResearchService` already enforce, so a diagnostic call can
  never silently sit outside the operating budget. `bin/console
  model:diagnostic TIER MAX_COST_CENTS PROMPT` runs one real, minimal,
  owner-initiated call against a resolved tier's provider — refusing
  before the call if its worst-case estimate exceeds the given cap,
  recording it as estimated beforehand and confirmed afterward, and never
  executing whatever action the model proposes. `bin/console
  administrative:record PROVIDER MODEL_OR_- COST_CENTS DESCRIPTION
  [PROMPT_TOKENS] [COMPLETION_TOKENS]` reconciles a call that already
  happened, at its real, already-known cost. `agent:report` shows the
  running administrative total alongside the AI and ledger totals it
  already reported.
- `composer test:administrative-expenses` covers the estimate/confirm
  lifecycle and its sub-cent precision, the ceiling-check integration in
  `AgentService`, and both CLI commands end to end against a real loopback
  fixture.

## Admin dashboard

- A single-owner password login at `/admin/login`, gating every `/admin*`
  route (`AdminAuthMiddleware`, global middleware, acts only on that path
  prefix). The password is never stored: only its `password_hash()` output,
  in `ADMIN_PASSWORD_HASH`. No accounts system, no roles, no additional
  authentication factor and no external dependency — just this one password.
- `AdminSession` wraps native PHP sessions in a dashboard-only cookie
  (`ljholiday_admin_session`, path `/admin`, `HttpOnly`, `SameSite=Strict`,
  `Secure` in production), mints and verifies a session-bound CSRF token on
  every state-changing request, regenerates the session id and token on
  login, and expires a session that has been idle past
  `ADMIN_SESSION_IDLE_MINUTES` or alive past `ADMIN_SESSION_ABSOLUTE_HOURS`
  (both configurable, default 30 minutes / 12 hours) exactly as if it had
  been explicitly logged out.
- `LoginAttemptRepository` records every login attempt (success and
  failure) against the real client address in `admin_login_attempts`, and
  rate-limits further attempts once `ADMIN_LOGIN_MAX_ATTEMPTS` failures
  (default 5) land within the trailing `ADMIN_LOGIN_LOCKOUT_MINUTES`
  (default 15) — a lockout that blocks the *correct* password too, not just
  wrong guesses. The table prunes its own rows older than 24 hours on every
  write; no separate scheduled task is needed for it.
- The dashboard itself (`AdminDashboardController`) is six pages sharing one
  header (`templates/admin/_header.php`: operating-status badge, last/next
  reasoning cycle, suspend/resume), not one scrolling page: **Financials**
  (`/admin`, `/admin/financials` — revenue, expenses, net profit, remaining
  operating capital, administrative expense totals, per-product totals,
  recent ledger entries, Stripe's own balance where checkout is enabled),
  **Activity** (`/admin/activity` — objectives, opportunities, recent
  decisions/actions, recent research evidence, the general activity log),
  **Commerce** (`/admin/commerce` — products, prospects, paid orders,
  refunds, recent correspondence), **Acquisition** (`/admin/acquisition` —
  Phase 12: every business's connected social accounts and health,
  campaigns with their own CAC/revenue attribution, open discoveries, open
  conversations, recent referral links, and every queued publication —
  `AdminAcquisitionController` gives the owner the two acquisition
  activation toggles plus per-account suspend/resume and per-campaign
  pause/terminate), **Infrastructure**
  (`/admin/infrastructure` — system load, memory, disk, queue health,
  provider configuration/reachability), and **Controls**
  (`/admin/controls` — suspend/resume, AI daily budget, total operating
  capital, objective create/update — `AdminControlsController`, the one
  place the dashboard changes anything rather than only showing it, with
  every action recorded in the same `ActivityLog` `bin/console
  suspend`/`resume` already write to, and redirecting back to whichever
  page the request came from via a server-whitelisted `redirect_to` field).
- `composer test:admin-auth` and `composer test:admin-dashboard` drive a
  real local HTTP server running the actual application (the only suites
  that do, since PHP's native session and cookie handling only behaves
  faithfully across genuine HTTP requests, unlike every other suite's
  in-process `$app->handle()` calls), sharing `startAdminTestServer()` /
  `adminTestRequest()` / `adminTestExtractCsrf()` in `tests/support.php`.
  The first covers login, CSRF rejection, rate-limit lockout, successful
  login, CSRF-token rotation, logout, and idle-session expiration; the
  second covers every section rendering real data and every control
  action actually changing the real database.

## Owner reporting

- `OwnerNotificationService` emails `OWNER_NOTIFICATION_EMAIL` through the
  same `Mailer` the business's own correspondence uses, bypassing
  `OutboundMessageService` entirely: this is operational visibility, not
  autonomous business activity, so it works regardless of suspension or
  `OUTBOUND_MAIL_ENABLED`. A blank or invalid owner address makes `send()`
  return `false` silently — not an error — so every call site stays safe
  before the address is ever provisioned.
- `ActivityLog::record()` enqueues an `owner_notification.immediate` task
  (category `fulfillment`, so it is not blocked by suspension) whenever
  `requiresOwnerAttention` is true, with no change needed at any of its
  existing call sites: a provider call with no response, a task's final
  failure after exhausting retries, an inbound-mail processing problem, a
  Stripe webhook failure, a first paying customer
  (`FulfillmentService::fulfillFromSession()`, via
  `LedgerRepository::isFirstEverRevenue()`), and the total operating-capital
  ceiling being found exhausted during scheduled reasoning
  (`AgentReasoningHandler`) all now notify the owner immediately, through
  one centralized hook.
- The capital-depletion notification fires once per distinct ceiling value,
  not once per reasoning cycle that finds it still exhausted: it records
  the ceiling value it last notified about (`capital_depleted_notified_for`)
  and only notifies again once the owner changes
  `total_operating_capital_cents` to anything else — raising it to let the
  agent keep working requires no separate acknowledgment step.
- `owner_notification.six_hourly` ("commercial progress and expenditure")
  and `owner_notification.daily` ("financial and operational summary") are
  self-perpetuating recurring tasks, seeded once by migration, same pattern
  as `agent.reason` and `orders.reconcile` — both category `fulfillment`, so
  the owner keeps getting visibility into the business's state even while
  it is suspended, which is exactly when that visibility matters most for
  deciding whether to resume.
- `bin/console owner_notification:test` sends one real test email through
  the same path, so the owner can confirm `OWNER_NOTIFICATION_EMAIL` is
  reachable without waiting for a scheduled report or a real event.
- `composer test:owner-notifications` covers the `ActivityLog` auto-enqueue
  (and that a routine entry enqueues nothing), the capital-depletion
  notification and its dedup (via a real `AgentReasoningHandler` run, with
  the reasoning-provider client configured against an unreachable address
  since `reserve()`'s budget check is refused before any provider is ever
  contacted), all three handlers actually composing and sending mail to a
  local spool file, and that a blank owner address sends nothing. The
  "first sale" trigger is not exercised there, since this shared
  development database already has real revenue history and
  `isFirstEverRevenue()` cannot be honestly forced true without destroying
  it — only checked for consistency with the real count.

## Commercial research and customer acquisition

No unsolicited commercial contact, regardless of channel: the agent has no
action that starts a conversation of its own. A customer finds a published
product through the public site; email exists only to reply to a
conversation already underway (customer service, requested proposals,
transactional correspondence), never to open one. Historical records from
a retired cold-contact pipeline remain on file (`ProspectRepository`,
`prospects:list [STATUS]`) but the agent can no longer create new ones.

- `SearchProvider` is a provider-independent interface; `BraveSearchProvider`
  is the one concrete implementation (configurable `SEARCH_API_KEY` /
  `SEARCH_API_BASE`), mirroring the `AiProvider`/`AnthropicProvider` pattern
  so no business logic names a specific provider. `CommercialResearchService`
  runs a real search, then actually retrieves each result's own source page
  (`PageContentFetcher`) and persists both as `research_evidence` (query,
  provider, source URL, title, snippet, `retrieval_status`,
  `retrieved_excerpt`) — evidence only, never a manufactured demand score,
  and never a source of contacts. It refuses to run at all unless
  `research_enabled` is true, and reserves `SEARCH_COST_CENTS_PER_QUERY`
  against the same operating budget AI inference draws from, before the
  search provider is ever called — for both the agent's own
  `research_market` action and the owner's manual `research:run`.
- `evaluate_opportunity`'s approval path requires a non-empty `evidence_ids`
  payload naming evidence that actually exists, was actually retrieved, and
  belongs to the same objective — `opportunities.evidence_ids` records
  exactly which evidence backed the decision.
- `bin/console research:run QUERY [OBJECTIVE_ID]`, `prospects:list [STATUS]`.

## Real product generation and Stripe provisioning

- `create_product` for a `digital` product requires the model to supply the
  deliverable's actual content (200–20,000 characters); `AgentActionExecutor`
  writes it to `storage/products/{slug}.txt` itself — the path is always
  derived from the slug server-side, never taken from the model's payload. A
  newly created product has no price yet; pricing is a separate, later
  decision.
- `StripeProductService::ensureProductAndPrice()` provisions a real Stripe
  Product and Price in test mode. Duplicate prevention uses the Price's own
  `lookup_key` (unique only among active prices): re-pricing at an unchanged
  amount/currency reuses the existing price; a changed amount deactivates
  the old price and provisions a new one under the same key, so a product
  never ends up priced by two simultaneously active prices.
- `StripeGateway::client()` — the single construction point every Stripe
  call goes through — refuses any non-test-mode `STRIPE_SECRET_KEY` unless
  `COMMERCE_LIVE_AUTHORIZED=true` is explicitly set, independent of
  `APP_ENV`. Live provisioning and live charges require that separate,
  explicit authorization.

## Public website and free resources (Phase 10, in progress)

LJHoliday's customer-acquisition architecture is a public presence people
discover, follow and trust — not outbound contact (see "No unsolicited
commercial contact" above). Permanent operating principles: no
unsolicited sales email, no automated DM campaigns, no purchased contact
lists, no fake identities or fabricated testimonials, no repetitive
promotional posting, no manufactured engagement, no disguising commercial
interests, no publication quotas that reward noise.

- `WebsiteController` serves `/website` (lists actually-published `digital`
  products, live from `ProductRepository`, with an honest empty state) and
  `/website/calculator`, registered ahead of the `/{slug}` catch-all;
  `website` is reserved in `ProductRepository::RESERVED_SLUGS`.
- `/website/calculator` is a free cash-flow forecasting calculator — no
  email address or registration — that projects a month-by-month cash
  balance from starting cash, monthly revenue/expenses and customers'
  average payment delay, demonstrating that a profitable business can
  still go cash-negative purely from that delay.
- The application's first JavaScript (`public/assets/calculator.js`), by
  explicit owner authorization: no framework, no build step, no
  third-party script — a plain SVG chart drawn with
  `document.createElementNS`. `public/assets/website.css` is a separate,
  light, public-facing stylesheet from the admin console's dark theme.
- Not yet built: an autonomous Bluesky presence and continuous social
  listening/commercial research (the next two recommended phases), and
  any persistent record of communities, people, or which public
  contributions actually attracted a visitor or a customer.
- `inspect_website` calls Google's free PageSpeed Insights (Lighthouse)
  API for structured scores/issues and a real rendered screenshot (its
  own `final-screenshot` audit — no separate screenshot provider was
  needed), reserved/settled on the same proposal ledger and gated by
  `research_enabled`. `AgentReasoningHandler` attaches a pending
  inspection's screenshot as an image to the next reasoning call.
- `AiProvider::propose()`/`estimateMaxCostCents()` take an `$images`
  parameter, implemented for OpenAI, Anthropic and Ollama in each
  provider's own shape, sharing the exact same budget reservation as text
  — no separate pool for visual reasoning.
- `create_site`, `update_site_page`, `publish_site`, `retire_site` and
  `revert_site_page` let the agent build independent sites under their
  own directory from a closed, validated section grammar
  (`SitePresentationSchema`/`SitePresentationValidator`), rendered to
  escaped HTML by `SitePresentationRenderer` — the agent never writes
  raw HTML/CSS/JS, and there is no testimonial section type at all. Five
  closed theme presets (`public/assets/themes.css`); every page write is
  a new, insert-only version, so rollback is just another version, never
  a deletion. The permanent storefront site's pages (`index`,
  `calculator`, `product`, `buy`, `order`) take a narrower theme +
  optional headline/subcopy "skin" the same way, bringing the actual
  purchase pages inside the agent's presentation authority. Slugs are
  checked for collision across products and sites in both directions.

## Per-product presentation, engineering escalation and acquisition (Phase 11)

- `update_product_presentation`/`revert_product_presentation` give each
  real product its own headline, description and up to six highlights
  (`ProductPresentationValidator`/`ProductPresentationRepository`,
  insert-only versioned), distinct from `update_product_price` and from
  the Phase 10 page skin (one visual setting shared across every
  product's purchase page, never product-specific content). No
  testimonial field exists. `ProductController` renders it on the real
  purchase page; `AgentReasoningHandler` includes each product's own name
  and current presentation in context.
- `report_technical_limitation` writes to a deduplicated
  `engineering_tickets` queue (`EngineeringTicketRepository`), separate
  from `note`. `bin/console engineering:tickets`/`engineering:resolve`
  are the intake/resolution interface; open and resolved tickets also
  appear on the admin dashboard and back in the agent's own reasoning
  context — no owner relay required to report or to learn a capability
  now exists. Resolving a ticket still requires an actual engineering
  session to read the queue and act; this closes the reporting loop, not
  unattended resolution.
- `page_views` (`PageViewRepository`) counts real page views per product
  or site per day, with no visitor-identifying data at all.
  `OrderRepository::paidCountsByProduct()` gives the matching conversion
  numerator. Each product's `views_last_7_days`, `views_all_time`,
  `paid_orders_all_time` and `conversion_rate` (`null`, not `0`, when
  there have been no views) are in the agent's own reasoning context and
  on the admin dashboard, so "no visitors" and "visitors, no sales" are
  distinguishable conditions, not the same unexplained zero.

## Shelfpress reconciliation (Phase 5)

LJHoliday reconciles Shelfpress's Stripe transactions independently, with no
Shelfpress code change: Shelfpress already tags every Checkout Session and
PaymentIntent with `metadata.store_product = 'shelfpress_offline_v1'`, which
is enough on its own to identify and record its revenue, fees and refunds as
ledger entries attributed to no LJHoliday product.

- `ShelfpressReconciliationService::reconcileOne|reconcileRecent`,
  `ReconcileShelfpressHandler` (`shelfpress.reconcile`) sweeping Stripe on a
  schedule past a stored watermark. `recheckRefunds()` runs on every
  scheduled sweep too, re-examining each already-discovered transaction
  within a lookback window — a refund or dispute issued long after the
  original creation-time watermark passed it by is still caught, and only
  the delta since the last recorded refund amount is ever added, so a
  partial-then-full refund is never double-counted.
- `LedgerRepository::totalsExcludingSources(['shelfpress', 'provenance_disclosure'])`
  keeps every standalone business's reconciled history out of the figure
  Phase 4's $100 operating-capital ceiling checks against.
- `bin/console shelfpress:reconcile PAYMENT_INTENT_ID` — refuses the same
  way the scheduled sweep does while `shelfpress_reconciliation_enabled`
  is false.
- `composer test:shelfpress` runs it against the loopback Stripe fixture;
  no connection to Shelfpress's own application or database is made.

## Provenance Disclosure reconciliation (Phase 12f)

The same pattern, extended to a second, fully independent business:
Provenance Disclosure's own Checkout Session creation (in
`provenancedisclosure.local`, a separate application with no database of
its own) now tags every transaction with
`metadata.store_product = 'provenance_disclosure_v1'`, plus an optional
`metadata.ljh_ref` carrying an acquisition attribution token when the
visitor arrived via a link LJHoliday published.

- `ProvenanceDisclosureReconciliationService::reconcileOne|reconcileRecent|recheckRefunds`,
  `ReconcileProvenanceDisclosureHandler` (`provenance_disclosure.reconcile`)
  — identical structure to Shelfpress's, against its own, separately
  configured `ProvenanceDisclosureStripeGateway`
  (`PROVENANCE_DISCLOSURE_STRIPE_SECRET_KEY`), since whether the two
  businesses actually share one Stripe account is an open question,
  resolved the same way: every search is a safe no-op if they do not.
- `bin/console provenance_disclosure:reconcile PAYMENT_INTENT_ID` and
  `bin/console stripe:verify` (which also checks this second gateway, when
  a key is configured) follow the same refuse-while-disabled pattern.
- `composer test:provenance-disclosure` runs it against the loopback
  Stripe fixture; no connection to Provenance Disclosure's own application
  is made.

## End-to-end acceptance (Phase 6)

`composer test:e2e` supplies nothing but a business objective and
authorized operating limits, then drives the entire commercial cycle
through the real scheduled dispatcher — the same `AgentReasoningHandler`
and `SendOutboundMailHandler` a production cron would run — never by
calling individual agent actions with hand-picked payloads. No product,
customer or Stripe Price ID is supplied by the test; the AI side is a
fixture (`tests/fixtures/anthropic-brain-server.php`) that computes its
decision from the same context `AgentReasoningHandler` really builds,
standing in for a real model's response, while loopback search and Stripe
fixtures simulate market conditions and payment events.

Within one run, the application connects: opportunity proposal and
evaluation grounded in persisted research evidence, product creation,
Stripe pricing, publication, a simulated customer finding the published
product through the public site and purchasing it with no agent-initiated
contact, fulfillment, financial results, and retiring the product once
sold — while suspension
and the daily AI budget ceiling are shown to actually halt progress
mid-cycle (not only in isolation), and a replayed fulfillment never
double-records revenue.

## Production hardening (Phase 7)

Addresses an independent review ahead of a suspended production
installation. Full procedure in `docs/deployment.md`.

- A fresh installation defaults to **suspended**, with
  `ai_daily_budget_cents`, `research_enabled`, `publication_enabled` all
  seeded off (migration 010) — correcting a prior default that left a new
  install active. `bin/console verify:suspended` confirms all eight
  discretionary/external-activity conditions are actually off.
- Six activation controls are independent of each other and of
  `suspend`/`resume`: AI inference (`ai_daily_budget_cents`), research
  (`research_enabled`), correspondence (`OUTBOUND_MAIL_ENABLED`),
  publication (`publication_enabled`), commerce
  (`CHECKOUT_ENABLED`/`COMMERCE_LIVE_AUTHORIZED`), and Shelfpress
  reconciliation (`shelfpress_reconciliation_enabled`). See
  `docs/deployment.md` Section 7 for the full table.
- Every test, `test:e2e` included, runs against the real `ljholiday`
  database (the single local development/testing database) and refuses to
  run at all if `APP_ENV=production` (`tests/support.php`'s
  `refuseInProduction()`), isolating its own test-tagged records,
  preserving everything else, and restoring any `operational_settings`
  value it changed — the same discipline every other test in this project
  already uses. The suites that temporarily flip a global setting or run
  the task queue (`business`, `agent`, `communications`, `e2e`,
  `shelfpress`) also serialize against each other via a shared
  `GET_LOCK` (`acquireSharedTestLock()`), so a second test process started
  while one is already running can never see its temporarily-enabled
  settings or have its own pending tasks claimed alongside them.
- `PageContentFetcher` (research page retrieval) rejects any address that
  resolves to a loopback, private, link-local or otherwise reserved range
  (SSRF protection: a search result's url is attacker-influenceable, never
  trusted) and pins the connection to the exact address it checked, so a
  later DNS change cannot redirect the request. `preflight` fails outright
  if `PAGE_FETCHER_ALLOW_PRIVATE_HOSTS` is ever set outside a test process.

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
