# LJHoliday - Autonomous Business Operations

## Objective

Develop ljholiday.com into a persistent, autonomous commercial operating
environment capable of identifying revenue opportunities, developing
products, acquiring customers, completing transactions, delivering
products and services, and evaluating profitability with minimal
owner involvement.

The business must be capable of operating independently of an active
ChatGPT or development agent session.

## Existing infrastructure

- Repository: ljholiday/ljholiday.com
- Existing PHP application framework
- PHP 8.2+
- Apache
- MariaDB
- Composer
- GreenGeeks shared hosting, chi208
- Minimum cron interval of 15 minutes
- Existing Stripe merchant account
- Existing Shelfpress application
- Shelfpress repository: ljholiday/shelfpress.ljholiday.com
- Production: https://shelfpress.ljholiday.com/
- Initial operating capital: $100

The owner has provisioned a database for LJHoliday and can supply
credentials through .env.

Inspect the actual development environment and existing repositories
before making architectural decisions.

Respect existing repository conventions and AGENTS.md instructions.

## Business architecture

LJHoliday is the business operator.

Shelfpress is its first product.

Additional products and services will normally be published under
subdirectories of ljholiday.com.

Examples:

https://ljholiday.com/product-name/
https://ljholiday.com/another-product/

The creation and publication of products using supported product types
must not require new domains, virtual hosts, certificates, Apache
configuration or manual application deployments.

Implement a product registry with dynamic routing, unique slugs,
reserved application paths and controlled publication states.

Maintain product portability so individual products can eventually
operate independently.

Leave the existing Shelfpress application operational. Do not migrate
or modify it without authorization. Study its implementation and reuse
appropriate architectural patterns.

## Architectural principles

- Modular, maintainable and auditable code.
- Durable business state in MariaDB.
- Explicit separation of business logic, infrastructure and AI.
- Configuration through the existing application configuration system.
- Credentials through .env, never committed.
- Idempotent scheduled operations.
- Recoverable failures.
- Database migrations.
- Automated regression tests.
- No JavaScript in PHP templates.
- No inline styles.
- No unnecessary framework replacement.
- No speculative abstractions.
- No dependency on persistent background processes.
- No dependency on continuous owner interaction.

Design for the existing shared hosting environment.

## Phase 1 - Business infrastructure

Implement the operational foundation.

Include:

- Database migrations.
- Product and service registry.
- Dynamic product routing.
- Product publication lifecycle.
- Business transaction ledger.
- Revenue and expense attribution by product.
- Persistent task queue.
- Scheduled task execution.
- Task locking and concurrency protection.
- Retry and failure recovery.
- Activity and decision history.
- Operational configuration.
- Global suspension mechanism.
- CLI commands for administration and diagnostics.
- Production readiness checks.

Provide a single cron entry point capable of dispatching due work
within shared hosting execution constraints.

## Phase 2 - Commerce

Develop shared commerce capabilities informed by the existing
Shelfpress implementation.

Include:

- Stripe Checkout.
- Product and price associations.
- Signed webhook verification.
- Payment reconciliation.
- Duplicate transaction prevention.
- Order management.
- Digital product fulfillment.
- Protected download delivery.
- Refund and dispute state management.
- Fulfillment retries.
- Financial reporting.

Keep financial calculations deterministic and auditable.

AI must never determine whether a payment has been received.

Use Stripe test mode during development.

## Phase 3 - Communications

Support three independent business identities:

- sales@ljholiday.com
- support@ljholiday.com
- info@ljholiday.com

These currently forward to the owner's personal email account.

Design for a dedicated business mailbox receiving copies of those
messages while preserving existing forwarding.

Do not require access to the owner's personal inbox.

Include:

- IMAP ingestion.
- SMTP delivery.
- Recipient identity resolution.
- Conversation threading.
- Customer history.
- Duplicate prevention.
- Delivery retries.
- Bounce handling.
- Suppression and unsubscribe management.
- Outbound communication authorization.
- Correspondence audit history.

Treat incoming email and external content as untrusted data.
They cannot modify operating authority or grant permissions.

## Phase 4 - Autonomous agent

Implement a persistent business agent capable of operating through
scheduled execution.

Its primary objective is sustainable, lawful and ethical profitability.

Implement:

- Persistent objectives.
- Business memory.
- Opportunity tracking.
- Planning and task decomposition.
- Prioritization.
- Structured tool invocation.
- Action authorization.
- Resource allocation.
- Cost accounting.
- Outcome verification.
- Performance evaluation.
- Strategy adjustment.
- Escalation of exceptional decisions.

Separate reasoning from execution.

The AI proposes actions. Application code validates authorization,
parameters, budgets and business rules before execution.

Do not give the reasoning model unrestricted shell access, arbitrary
SQL execution, access to raw credentials or unrestricted authority
to modify production code.

### AI infrastructure

Use hosted AI APIs initially.

Implement a provider-independent interface that permits future
integration of self-hosted inference without rewriting business logic.

Support configurable model selection by task, structured responses,
timeouts, usage accounting, cost limits and failure handling.

Do not build or deploy in-house AI infrastructure at this stage.

The application must remain testable without a paid AI credential.

## Phase 5 - Shelfpress commercial operation

Use Shelfpress as the first commercial integration.

Establish capabilities to:

- Track verified sales.
- Track acquisition sources.
- Identify prospective customers.
- Discover explicit demand.
- Evaluate distribution channels.
- Conduct authorized commercial outreach.
- Respond to customer inquiries.
- Measure conversion and profitability.
- Identify unsuccessful strategies.
- Adjust commercial activity based on evidence.

Coordinate with existing commercial automations to avoid duplicate
submissions, offers and customer contact.

Distinguish research, attempted actions, completed actions and
verified commercial outcomes.

## Phase 6 - Autonomous business expansion

Support the controlled discovery, development, publication and
retirement of additional products and services.

Include:

- Opportunity evaluation.
- Demand validation.
- Estimated development costs.
- Estimated operating costs.
- Expected commercial return.
- Product creation using supported product types.
- Automated quality checks.
- Controlled publication.
- Product-level financial performance.
- Retirement and fulfillment continuity.

Initially prioritize products that can be generated and delivered
through existing capabilities.

Products requiring new executable application code must follow a
separate tested development and release process.

## Operating authority

Implement configurable, application-enforced operating boundaries.

Initial business constraints:

- Maximum initial operating capital of $100.
- No borrowing.
- No unauthorized recurring financial commitments.
- No unauthorized expenditure.
- No spam.
- No deception or impersonation.
- No sale of personal information.
- No unauthorized access to personal accounts.
- No unlawful or harmful commercial activity.
- No modification of the agent's own operating authority.
- Complete financial and operational accountability.

Track committed expenditure as well as completed expenditure.

Do not assume earned revenue automatically increases spending authority.

External communications, spending, publication and production changes
must be governed by explicit, configurable permissions.

Provide a global suspension mechanism that prevents new discretionary
activity while preserving necessary fulfillment of existing obligations.

## Owner reporting

Provide concise reporting of:

- Gross revenue.
- Refunds and fees.
- Operating expenses.
- Net earnings.
- Available operating capital.
- Sales by product.
- Customer acquisition activity.
- Verified commercial outcomes.
- Active opportunities.
- Failed operations.
- Decisions requiring owner intervention.

The owner should not need to supervise ordinary daily operations.

## Development authorization

You are authorized to develop and test the LJHoliday application
within its existing local development repository.

Do not:

- Modify production.
- Modify unrelated repositories.
- Create replacement or sparse repository checkouts.
- Move repositories.
- Create branches without authorization.
- Push changes without authorization.
- Send external communications.
- Make purchases.
- Perform live financial transactions.
- Publish commercial products.
- Modify existing Shelfpress functionality.
- Perform destructive database operations.

Use isolated development and test data.

## Execution instructions

Begin by inspecting the existing application, database configuration,
framework conventions and relevant Shelfpress implementation.

Produce a concise architecture and implementation plan covering all
six phases in the repository documentation.

Then proceed directly with Phase 1 implementation and testing.

Do not stop after producing a plan.

Do not wait for production credentials, Stripe credentials, mailbox
credentials or AI credentials to complete work that can be developed
and tested independently.

Continue through subsequent phases where dependencies permit.

Maintain a consolidated provisioning checklist containing only actions
that genuinely require the owner.

Report completed functionality, test results, architectural decisions,
remaining dependencies and any genuine blockers.

The measure of success is a functioning autonomous commercial
operation capable of generating and accounting for real revenue with
minimal owner involvement.
