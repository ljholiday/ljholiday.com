# Product artifact generation — architecture proposal

Status: **implemented** (phases 1-3 of section 11 below). The registry, the
`markdown.text` and `spreadsheet.xlsx` generators, the `manufacturing_capabilities`
context exposed to the reasoning agent, and the claims-matching/validation
gates on `create_product` and `publish_product` all exist in this repository
as described. Phase 4 (a third format) is deliberately not pursued without
an actual commercial opportunity that needs it.

## 1. The problem

Today, a digital product's entire deliverable is one model-written string,
stored verbatim as a `.txt` file and streamed back to the buyer unmodified
(`AgentActionExecutor::executeCreateProduct()` / `storeDeliverable()`,
`OrderController::download()`). There is no spreadsheet, PDF, or any other
file-format generation anywhere in the codebase, and nothing checks that a
product's marketed description (what the opportunity or product name claims
it is) matches what `create_product` actually produced. A product sold as "a
functioning cash-flow spreadsheet" today can only ever deliver a markdown
file containing instructions and formulas as text — a different, lesser
deliverable than what was sold.

This is a capability gap, not a bug: the system was never asked to produce
anything but text, and it only ever produces text. The business, as it
reasons about commercial opportunities, needs to know what it can actually
manufacture, and the platform needs to refuse to publish a claim it cannot
back.

## 2. Design principles (continuing patterns already in this codebase)

These aren't new ideas — they're the same separations of concern this
codebase already uses elsewhere, applied to artifact generation:

- **The model proposes; deterministic code produces.** The model never writes
  a file format directly (the same way it never writes a Stripe Price or a
  file path — `StripeProductService` provisions the real Price,
  `storeDeliverable()` derives the real path). It supplies a *structured
  specification*; a fixed, reviewed PHP generator turns that specification
  into real bytes.
- **A fixed, enumerable set, not an open one.** `AgentActionExecutor::ACTION_TYPES`
  is a closed list the model can act within but never extend. Artifact
  generators are the same: a closed registry of implemented
  `(format, generator)` pairs. The model cannot ask for a format that isn't
  registered; there is no "generic renderer" that interprets arbitrary
  model-authored templates or code.
- **Claims are checked, never trusted.** `executeDiscoverProspect()` doesn't
  trust the model's rationale that a source "invites contact" — it greps the
  evidence's own retrieved text for a fixed phrase. `executeEvaluateOpportunity()`
  doesn't trust that evidence supports an approval — it checks
  `retrieval_status === 'fetched'` in code. A product's format claim gets the
  same treatment: checked against what was actually generated, not inferred
  from a free-text description.
- **Extend the existing storage shape, don't invent a parallel one.**
  `products.metadata` is already a JSON bag holding `download_path`,
  `amount_cents`, `stripe_price_id`, etc. A generated artifact's format and
  provenance are more metadata, not a new table or a new product type.
- **One format at a time, each fully real.** Per the standing "no speculative
  compatibility" rule: this proposal recommends building and proving exactly
  one new generator end-to-end (spreadsheet, as the business's own stated
  need) before considering a second, rather than a framework for formats
  nobody has asked for yet.

## 3. The capability registry

A new, small, explicit class — `ArtifactGeneratorRegistry` — holding one
entry per implemented generator:

```php
final class ArtifactGeneratorSpec
{
    public function __construct(
        public readonly string $key,            // e.g. 'spreadsheet.xlsx'
        public readonly string $format,          // e.g. 'xlsx'
        public readonly string $description,     // shown to the reasoning model, plain language
        public readonly int $maxCells,           // or whatever bound actually matters for this generator
        public readonly array $requiredSpecKeys, // what create_product's payload must supply
    ) {}
}
```

Phase 1 ships exactly two entries: `markdown.text` (today's existing
behavior, now named and declared rather than implicit) and
`spreadsheet.xlsx` (new). Nothing else is registered until it is actually
built.

This registry is the single source of truth for three things that must never
drift apart: what the reasoning prompt tells the model is available, what
`create_product` will accept, and what actually exists in code. A format
appears in the prompt if and only if it is in this registry; it is accepted
by `create_product` if and only if it is in this registry; there is no fourth
place that could silently disagree (mirrors why `ACTION_TYPES` is declared
once and `match()`-ed exhaustively against, never duplicated).

## 4. Surfacing capabilities to the reasoning agent

`AgentReasoningHandler::reasonAbout()` already assembles a `$context` array
(products, opportunities, research evidence, financial performance) fed to
the model before it decides what to do next. Add one more key, built
directly from the registry:

```php
'manufacturing_capabilities' => array_map(
    static fn (ArtifactGeneratorSpec $g): array => [
        'format' => $g->format,
        'description' => $g->description,
    ],
    $this->artifactGenerators->all(),
),
```

And extend the existing prompt text (it already walks the model through the
opportunity → product → price → publish lifecycle) with one more sentence,
placed *before* the opportunity guidance, not after:

> "Before proposing or approving an opportunity whose value depends on a
> specific deliverable format, confirm that format is listed in
> manufacturing_capabilities — do not propose or approve selling something
> this business cannot actually produce."

This is the concrete answer to "the reasoning agent should understand its
available manufacturing capabilities before evaluating commercial
opportunities": capability data arrives in the same context object the model
already reads every cycle, before the part of the prompt that governs
opportunity evaluation, not bolted on afterward as a post-hoc check.

The post-hoc check still exists too (next section) — the prompt change
makes good decisions more likely; the code check is what actually prevents a
bad one.

## 5. `create_product`'s payload, restructured

Today, a digital product's payload is `{content: string}`. Proposed shape:

```
{
  "opportunity_id": 42,
  "slug": "cash-flow-tracker",
  "name": "Cash Flow Tracker",
  "product_type": "digital",
  "format": "spreadsheet.xlsx",        // must be a registered generator key
  "spec": {
    "sheets": [
      {
        "name": "Monthly",
        "columns": ["Month", "Revenue", "Expenses", "Net"],
        "rows": [["Jan", 5000, 3200, "=B2-C2"], ...]
      }
    ]
  }
}
```

`spec`'s shape is generator-specific and owned by that generator, the same
way `assertProductMetadata()` already branches required keys by
`product_type`. `executeCreateProduct()` resolves `format` against the
registry (unregistered format → `DomainException`, refused before any
generation is attempted, just like an unapproved opportunity is refused
before a product is created at all), then hands `spec` to that generator.

`markdown.text`'s generator is the existing behavior, renamed and formalized:
`spec = {content: string}`, same length bounds as today
(`MIN_DELIVERABLE_CHARS`/`MAX_DELIVERABLE_CHARS`), stored as `.txt`.

## 6. The spreadsheet generator itself

Needs a real XLSX-writing library (e.g. `phpoffice/phpspreadsheet`, added
deliberately and reviewed like any new dependency — this codebase currently
has none, by design, since nothing has generated a file before). The
generator:

1. Validates `spec` structurally: every sheet has a name and at least one
   column; every row's cell count matches its header's; a bound on total
   cells (sheets × rows × columns), the same role `MAX_DELIVERABLE_CHARS`
   plays today — this is a stored file served to a paying buyer, not an
   unbounded generation.
2. **Neutralizes formula-injection risk in untrusted cell content.** A
   generated spreadsheet that opens in Excel/LibreOffice/Sheets treats any
   cell beginning with `=`, `+`, `-` or `@` as a formula — this is a
   well-known attack (CSV/XLSX "formula injection" / DDE injection) that lets
   a string smuggle an external command through a spreadsheet a victim
   merely opens. Every cell value this generator writes — whether it
   originated from the model's own `spec` or, later, from any other input —
   must be classified before being written:
   - A **literal value** (a number, a date, or a plain string) is written
     as-is, after prefixing a leading `=`/`+`/`-`/`@` with a `'` (the
     standard neutralization), so it can never be interpreted as a formula
     even if it looks like one.
   - A **formula** (the `"=B2-C2"` cell above) is only ever accepted if it
     matches a fixed, narrow grammar this generator defines and validates —
     a cell reference, an arithmetic operator, and a short allow-list of
     pure spreadsheet functions actually needed for a cash-flow tracker
     (`SUM`, `AVERAGE`, basic arithmetic). No formula that can reference
     anything outside the workbook (external links, `WEBSERVICE`, macros)
     is ever accepted, and the generator never evaluates a formula itself —
     it only writes a validated formula *string* for the spreadsheet
     application to evaluate when the buyer opens it.
   - Anything that does not cleanly classify as one or the other is
     refused — `DomainException`, the same "fail rather than guess" posture
     `assertDeliverableContent()` already takes on binary content.
3. Writes the real workbook to a temp path, then **reads it back with the
   same library** and confirms the sheet names, column headers and row count
   match the validated spec exactly, before it is ever stored or served —
   proving the artifact is real and matches its own spec, the same
   "prove it actually happened" discipline `tests/e2e.php` already holds the
   rest of the business to (it doesn't assert a mock returned success; it
   asserts the real row exists). A mismatch here is a generator bug, not a
   buyer-facing failure — it must be caught before storage, never after.
4. Only then does `storeDeliverable()` write the real file, with the format's
   real extension (`<slug>.xlsx`, not `.txt` for every format regardless of
   content).

## 7. Storage and delivery

- `storeDeliverable()` gains a `string $extension` parameter, supplied by the
  generator (never by the model), so the stored filename's extension always
  matches what was actually written.
- `products.metadata['artifact_format']` records which registered generator
  key actually produced the file — the durable record of what this product
  really is, independent of what its name or description claims.
- `OrderController::download()` maps `artifact_format` to a real
  `Content-Type` (`text/plain` for markdown, the correct OOXML MIME type for
  `.xlsx`) instead of always sending `application/octet-stream` — a small,
  directly-related fix bundled with this work, not a separate project: a
  spreadsheet delivered with the wrong content type is itself a form of
  "doesn't match what was sold."

## 8. Enforcing that the claim matches the deliverable

Two points, both in code, neither trusting the model's own text:

- **At `create_product` time:** if `product_type === 'digital'`, `format`
  must be a registered key, and `spec` must validate against that
  generator's own rules (section 6, step 1) — refused before generation is
  attempted, exactly like an unapproved opportunity is refused before a
  product row is even created.
- **At `publish_product` time:** a new, narrow, literal check — the kind
  `detectContactInvitationSignal()` already uses for contact invitations,
  not a judgment call — on the opportunity's `description` and the product's
  `name`: if either contains one of a fixed set of format-naming words
  (`spreadsheet`, `workbook`, `excel`, `.xlsx`, `pdf`, …) that names a
  *different* registered format than `metadata['artifact_format']` actually
  records, publication is refused with a specific error naming the mismatch.
  This cannot catch every possible phrasing — it isn't meant to; it is the
  same bounded, literal, no-judgment-call safety net
  `CONTACT_INVITATION_PHRASES` already is, catching the exact failure mode
  that prompted this proposal (sell "spreadsheet", deliver text) without
  pretending to be a general claims-verification system.

## 9. Security summary

- No path traversal: the stored filename is still always derived from the
  slug plus the generator's own fixed extension — the model supplies neither
  a path nor an extension.
- No formula/code injection: section 6, step 2 — a fixed grammar for
  anything that can be interpreted as executable by the consuming
  application, literal-value neutralization for everything else, and the
  application itself never evaluates a formula server-side.
- No arbitrary code execution to "generate" a file: generation is always a
  call into a specific, reviewed PHP library function driven by validated,
  structured input — never a template language, `eval`, or shelling out.
- Bounded output: a cell/row/sheet ceiling analogous to
  `MAX_DELIVERABLE_CHARS`, so a generated file is still a bounded object
  served to a paying buyer, not an unbounded resource.
- Dependency hygiene: a new XLSX library is a new supply-chain dependency —
  pin it via Composer like every other dependency in this codebase and check
  it into `composer.lock`, reviewed once, not pulled in implicitly by a
  generator added later without the same scrutiny.

## 10. Testing

Mirrors the existing style exactly — real generation, real read-back, never
a mocked library call:

- A spec that violates structural bounds (mismatched row/column counts, over
  the cell ceiling) is refused before any file is written.
- A spec containing an attempted formula outside the allow-list, or a
  literal value that looks like a formula, is either refused or correctly
  neutralized (round-trip: write, then read the raw cell string back with
  the same library and assert it is not interpretable as a formula).
- A valid spec produces a real `.xlsx` file; reading it back with the same
  library confirms the sheets, headers and row values match the spec exactly
  — the same "the product the application itself created" assertion style
  `tests/e2e.php` already uses for Stripe pricing and real financial
  results, applied to the artifact itself.
- `publish_product` is refused when the opportunity/product text names a
  format other than what was actually generated, and succeeds when they
  agree — both directions tested, the same as every other authorization
  check in `AgentActionExecutor`.
- `OrderController::download()` serves the correct `Content-Type` per
  registered format.

## 11. Phasing

1. `ArtifactGeneratorRegistry` with `markdown.text` only — a pure refactor
   naming and formalizing what `create_product` already does today, zero
   behavior change, so the registry/context/prompt plumbing is proven before
   any new format exists.
2. Add `spreadsheet.xlsx` — the real, requested capability — behind the same
   registry, with its own full validation/round-trip test suite.
3. Add the `publish_product` claims-matching check, covering both registered
   formats (it must also correctly *pass* a true markdown product, not only
   catch a mismatched spreadsheet claim).
4. Only after all of the above is real and tested: consider whether a third
   format is actually needed, driven by an actual commercial opportunity
   that needs it, not in anticipation of one.

Phases 1-3 are implemented. Phase 4 is not pursued without an actual
commercial opportunity that needs a third format.
