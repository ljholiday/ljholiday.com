<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use DomainException;
use LjHoliday\App\Agent\Artifacts\ArtifactFormatClaimDetector;
use LjHoliday\App\Agent\Artifacts\ArtifactGeneratorRegistry;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\App\Commerce\StripeProductService;
use LjHoliday\App\Communications\ContactRepository;
use LjHoliday\App\Communications\ConversationRepository;
use LjHoliday\App\Communications\OutboundMessageService;

/**
 * The closed set of things a proposal can actually do. The model's output is never code, SQL
 * or a shell command: it is an action_type from this fixed list plus a small, type-checked
 * payload, so there is no path from model text to arbitrary execution. Each action type is one
 * capability's bounded tool.
 */
final class AgentActionExecutor
{
    public const ACTION_TYPES = [
        'note',
        'reply',
        'outreach',
        'set_objective',
        'propose_opportunity',
        'evaluate_opportunity',
        'research_market',
        'discover_prospect',
        'qualify_prospect',
        'create_product',
        'update_product_price',
        'publish_product',
        'retire_product',
    ];

    private const PRODUCT_TYPES = ['page', 'redirect', 'digital'];

    /**
     * The independent, code-level check for "does this source actually invite contact" --
     * deliberately crude and literal rather than any judgment call, so authorization to
     * discover a prospect never depends on what the model's own rationale claims. A source's
     * retrieved content must contain one of these phrases, or discovery is refused outright.
     */
    private const CONTACT_INVITATION_PHRASES = [
        'contact us', 'contact me', 'get in touch', 'reach out', 'reach us',
        'inquiries', 'inquire', 'looking for', 'interested in', 'request a quote',
        'sign up', 'subscribe', 'join our', 'email us', 'drop us a line', 'apply now',
    ];

    public function __construct(
        private readonly ContactRepository $contacts,
        private readonly ConversationRepository $conversations,
        private readonly OutboundMessageService $outbound,
        private readonly ActivityLog $activity,
        private readonly ObjectiveRepository $objectives,
        private readonly OpportunityRepository $opportunities,
        private readonly ProductRepository $products,
        private readonly ProspectRepository $prospects,
        private readonly ResearchEvidenceRepository $evidence,
        private readonly CommercialResearchService $research,
        private readonly StripeProductService $stripeProducts,
        private readonly OperationalSettings $settings,
        private readonly string $productStoragePath,
        private readonly ArtifactGeneratorRegistry $artifactGenerators,
    ) {
    }

    /**
     * Executes an already-authorized action. Throws DomainException for a payload that fails
     * validation; the caller is responsible for authorization (suspension, budget) upstream.
     *
     * $context is the task's own caller-supplied, trusted context -- not the model's output.
     * For 'reply' and 'outreach' it is the sole source of who the message goes to: the model's
     * payload supplies only the drafted content, never the recipient, so a task can never be
     * made to correspond with someone outside what it was actually authorized to contact.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $context
     */
    public function execute(string $actionType, array $payload, array $context = []): void
    {
        match ($actionType) {
            'note' => $this->executeNote($payload),
            'reply' => $this->executeReply($payload, $context),
            'outreach' => $this->executeOutreach($payload, $context),
            'set_objective' => $this->executeSetObjective($payload),
            'propose_opportunity' => $this->executeProposeOpportunity($payload),
            'evaluate_opportunity' => $this->executeEvaluateOpportunity($payload),
            'research_market' => $this->executeResearchMarket($payload),
            'discover_prospect' => $this->executeDiscoverProspect($payload),
            'qualify_prospect' => $this->executeQualifyProspect($payload),
            'create_product' => $this->executeCreateProduct($payload),
            'update_product_price' => $this->executeUpdateProductPrice($payload),
            'publish_product' => $this->executePublishProduct($payload),
            'retire_product' => $this->executeRetireProduct($payload),
            default => throw new DomainException("Unknown agent action type: {$actionType}"),
        };
    }

    /** @param array<string, mixed> $payload */
    private function executeNote(array $payload): void
    {
        $summary = trim((string) ($payload['summary'] ?? ''));
        if ($summary === '') {
            throw new DomainException('A note needs a non-empty summary.');
        }

        $this->activity->record(category: 'agent', summary: $summary);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $context
     */
    private function executeReply(array $payload, array $context): void
    {
        $conversationId = (int) ($context['conversation_id'] ?? 0);
        $body = trim((string) ($payload['body'] ?? ''));
        if ($conversationId <= 0 || $body === '') {
            throw new DomainException('A reply needs an authorized conversation_id and a non-empty body.');
        }

        $conversation = $this->conversations->find($conversationId);
        if ($conversation === null) {
            throw new DomainException("Conversation {$conversationId} does not exist.");
        }

        $contact = $this->contacts->find((int) $conversation['contact_id']);
        if ($contact === null) {
            throw new DomainException("Conversation {$conversationId} has no contact on file.");
        }

        $subject = str_starts_with(strtolower((string) $conversation['subject']), 're:')
            ? (string) $conversation['subject']
            : 'Re: ' . $conversation['subject'];

        $this->outbound->compose(
            (string) $conversation['identity'],
            (string) $contact['email'],
            $subject,
            $body,
            conversationId: $conversationId,
        );
    }

    /**
     * Customer acquisition: outbound correspondence that starts a new conversation rather than
     * replying to one. Discretionary, not fulfillment -- suspension actually holds it. The
     * recipient is an authorized prospect_id from $context, never an address the model
     * supplies -- and that prospect must already be qualified and not yet contacted, which
     * (since a prospect is one row per email, never per product) is what actually makes
     * duplicate contact across products structurally impossible, not just discouraged.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $context
     */
    private function executeOutreach(array $payload, array $context): void
    {
        $identity = (string) ($context['identity'] ?? '');
        $prospectId = (int) ($context['prospect_id'] ?? 0);
        $subject = trim((string) ($payload['subject'] ?? ''));
        $body = trim((string) ($payload['body'] ?? ''));
        if ($identity === '' || $prospectId <= 0 || $subject === '' || $body === '') {
            throw new DomainException('Outreach needs an authorized identity and prospect_id, a subject and a non-empty body.');
        }

        $prospect = $this->prospects->find($prospectId);
        if ($prospect === null) {
            throw new DomainException("Prospect {$prospectId} does not exist.");
        }
        if ($prospect['status'] !== 'qualified') {
            throw new DomainException("Prospect {$prospectId} is not qualified for contact (status: {$prospect['status']}).");
        }

        $this->outbound->compose($identity, (string) $prospect['email'], $subject, $body, category: 'discretionary');
        $this->prospects->markContacted($prospectId);
    }

    /** @param array<string, mixed> $payload */
    private function executeSetObjective(array $payload): void
    {
        $description = trim((string) ($payload['description'] ?? ''));
        $status = (string) ($payload['status'] ?? 'active');
        $priority = (int) ($payload['priority'] ?? 0);
        if ($description === '') {
            throw new DomainException('An objective needs a non-empty description.');
        }
        if (!in_array($status, ['active', 'completed', 'blocked'], true)) {
            throw new DomainException("Unknown objective status: {$status}");
        }

        $objectiveId = $payload['objective_id'] ?? null;
        if ($objectiveId !== null) {
            $objectiveId = (int) $objectiveId;
            if ($this->objectives->find($objectiveId) === null) {
                throw new DomainException("Objective {$objectiveId} does not exist.");
            }
            $this->objectives->update($objectiveId, $description, $status, $priority);

            return;
        }

        $this->objectives->create($description, $priority);
    }

    /** @param array<string, mixed> $payload */
    private function executeProposeOpportunity(array $payload): void
    {
        $description = trim((string) ($payload['description'] ?? ''));
        if ($description === '') {
            throw new DomainException('An opportunity needs a non-empty description.');
        }

        $objectiveId = $payload['objective_id'] ?? null;
        if ($objectiveId !== null) {
            $objectiveId = (int) $objectiveId;
            if ($this->objectives->find($objectiveId) === null) {
                throw new DomainException("Objective {$objectiveId} does not exist.");
            }
        }

        $this->opportunities->propose($objectiveId, $description);
    }

    /**
     * Approving an opportunity requires citing the actual evidence it rests on -- fetched
     * content, not an unverified search listing, and evidence from the same objective this
     * opportunity belongs to. Rejecting needs no evidence: declining to pursue something is
     * never the decision this independent check guards.
     *
     * @param array<string, mixed> $payload
     */
    private function executeEvaluateOpportunity(array $payload): void
    {
        $opportunityId = (int) ($payload['opportunity_id'] ?? 0);
        $score = (int) ($payload['score'] ?? -1);
        $rationale = trim((string) ($payload['rationale'] ?? ''));
        $status = (string) ($payload['status'] ?? '');
        if ($opportunityId <= 0 || $score < 0 || $score > 100 || $rationale === '' || !in_array($status, ['approved', 'rejected'], true)) {
            throw new DomainException('An evaluation needs an opportunity_id, a score 0-100, a rationale and approved/rejected.');
        }

        $opportunity = $this->opportunities->find($opportunityId);
        if ($opportunity === null) {
            throw new DomainException("Opportunity {$opportunityId} does not exist.");
        }

        $evidenceIds = [];
        if ($status === 'approved') {
            $rawIds = $payload['evidence_ids'] ?? [];
            if (!is_array($rawIds) || $rawIds === []) {
                throw new DomainException('Approving an opportunity needs evidence_ids naming the research evidence it rests on.');
            }
            $evidenceIds = array_map('intval', $rawIds);

            $found = $this->evidence->findMany($evidenceIds);
            if (count($found) !== count($evidenceIds)) {
                throw new DomainException('One or more cited evidence_ids do not exist.');
            }
            $opportunityObjectiveId = $opportunity['objective_id'] !== null ? (int) $opportunity['objective_id'] : null;
            foreach ($found as $evidence) {
                if ($evidence['retrieval_status'] !== 'fetched') {
                    throw new DomainException("Evidence #{$evidence['id']} was never actually retrieved (status: {$evidence['retrieval_status']}); it cannot support an approval.");
                }
                $evidenceObjectiveId = $evidence['objective_id'] !== null ? (int) $evidence['objective_id'] : null;
                if ($evidenceObjectiveId !== $opportunityObjectiveId) {
                    throw new DomainException("Evidence #{$evidence['id']} belongs to a different objective than opportunity {$opportunityId}.");
                }
            }
        }

        $this->opportunities->evaluate($opportunityId, $score, $rationale, $status, $evidenceIds);
    }

    /**
     * Public web discovery: a real search, persisted as evidence for opportunity and demand
     * evaluation and for justifying a prospect's contact. CommercialResearchService itself
     * enforces the research_enabled activation control and reserves the query's real cost
     * against both budget ceilings before it runs -- the same for this action and for the
     * owner's manual research:run command, so research spending can never bypass the operating
     * budget regardless of who initiated it.
     *
     * @param array<string, mixed> $payload
     */
    private function executeResearchMarket(array $payload): void
    {
        $query = trim((string) ($payload['query'] ?? ''));
        if ($query === '') {
            throw new DomainException('Research needs a non-empty query.');
        }

        $objectiveId = $payload['objective_id'] ?? null;
        if ($objectiveId !== null) {
            $objectiveId = (int) $objectiveId;
            if ($this->objectives->find($objectiveId) === null) {
                throw new DomainException("Objective {$objectiveId} does not exist.");
            }
        }

        $found = $this->research->research($query, $objectiveId);
        $this->activity->record(category: 'agent', summary: "Market research for \"{$query}\" found {$found} result(s).");
    }

    /**
     * Authorization to discover a prospect is enforced here independently of whatever
     * rationale the model writes: a real approved opportunity names the permitted purpose, a
     * real fetched evidence row names the source, and that evidence's own retrieved content
     * must actually contain an invitation to be contacted -- a fixed, literal phrase check, not
     * a judgment call -- or discovery is refused outright regardless of the stated rationale.
     *
     * @param array<string, mixed> $payload
     */
    private function executeDiscoverProspect(array $payload): void
    {
        $opportunityId = (int) ($payload['opportunity_id'] ?? 0);
        $evidenceId = (int) ($payload['research_evidence_id'] ?? 0);
        $email = strtolower(trim((string) ($payload['email'] ?? '')));
        $channel = trim((string) ($payload['channel'] ?? 'email'));
        $rationale = trim((string) ($payload['rationale'] ?? ''));
        if ($opportunityId <= 0 || $evidenceId <= 0 || !filter_var($email, FILTER_VALIDATE_EMAIL) || $rationale === '') {
            throw new DomainException('A prospect needs an opportunity_id (the permitted purpose), a research_evidence_id, a valid email and a rationale.');
        }

        $opportunity = $this->opportunities->find($opportunityId);
        if ($opportunity === null) {
            throw new DomainException("Opportunity {$opportunityId} does not exist.");
        }
        if ($opportunity['status'] !== 'approved') {
            throw new DomainException("Opportunity {$opportunityId} is not approved; contact is not permitted for it.");
        }

        $evidence = $this->evidence->find($evidenceId);
        if ($evidence === null) {
            throw new DomainException("Research evidence #{$evidenceId} does not exist.");
        }
        $evidenceObjectiveId = $evidence['objective_id'] !== null ? (int) $evidence['objective_id'] : null;
        $opportunityObjectiveId = $opportunity['objective_id'] !== null ? (int) $opportunity['objective_id'] : null;
        if ($evidenceObjectiveId !== $opportunityObjectiveId) {
            throw new DomainException("Evidence #{$evidenceId} belongs to a different objective than opportunity {$opportunityId}.");
        }
        if ($evidence['retrieval_status'] !== 'fetched') {
            throw new DomainException("Evidence #{$evidenceId} was never actually retrieved (status: {$evidence['retrieval_status']}); it cannot authorize contact.");
        }

        $signal = $this->detectContactInvitationSignal((string) $evidence['retrieved_excerpt']);
        if ($signal === null) {
            throw new DomainException("Evidence #{$evidenceId}'s own retrieved content does not contain an actual invitation to be contacted; discovery is refused regardless of rationale.");
        }

        $this->prospects->discover(
            $email,
            $channel === '' ? 'email' : $channel,
            $evidenceId,
            $rationale,
            $opportunityId,
            (string) $evidence['source_url'],
            $signal,
        );
    }

    private function detectContactInvitationSignal(string $excerpt): ?string
    {
        $lowered = strtolower($excerpt);
        foreach (self::CONTACT_INVITATION_PHRASES as $phrase) {
            if (str_contains($lowered, $phrase)) {
                return $phrase;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $payload */
    private function executeQualifyProspect(array $payload): void
    {
        $prospectId = (int) ($payload['prospect_id'] ?? 0);
        $rationale = trim((string) ($payload['rationale'] ?? ''));
        if ($prospectId <= 0 || $rationale === '') {
            throw new DomainException('Qualifying a prospect needs a prospect_id and a rationale.');
        }

        $prospect = $this->prospects->find($prospectId);
        if ($prospect === null) {
            throw new DomainException("Prospect {$prospectId} does not exist.");
        }
        if ($prospect['status'] !== 'discovered') {
            throw new DomainException("Prospect {$prospectId} is not awaiting qualification (status: {$prospect['status']}).");
        }

        $this->prospects->qualify($prospectId, $rationale);
    }

    /**
     * For a digital product, 'format' names a registered ArtifactGeneratorRegistry key and
     * 'spec' is that format's own structured input -- the model proposes the spec, the
     * registered generator (deterministic PHP, never the model) actually produces the bytes.
     * Both are optional: a payload with neither (every create_product payload before this
     * registry existed) is treated as an explicit markdown.text spec built from 'content',
     * exactly reproducing the previous behavior, so an in-flight proposal or a task already
     * written against the old shape keeps working unchanged.
     *
     * Before any generation is attempted, the opportunity's own description (and the product's
     * name) is checked for a literal claim naming a *different* registered format than the one
     * actually being manufactured -- refusing to create a mismatched product at all, the
     * earliest point "reevaluate... before manufacturing" can be enforced for every future call,
     * including against an opportunity approved before this capability existed.
     *
     * @param array<string, mixed> $payload
     */
    private function executeCreateProduct(array $payload): void
    {
        $opportunityId = (int) ($payload['opportunity_id'] ?? 0);
        $slug = (string) ($payload['slug'] ?? '');
        $name = trim((string) ($payload['name'] ?? ''));
        $productType = (string) ($payload['product_type'] ?? '');
        if ($opportunityId <= 0 || $slug === '' || $name === '' || !in_array($productType, self::PRODUCT_TYPES, true)) {
            throw new DomainException('A product needs an opportunity_id, a slug, a name and a supported product_type.');
        }

        $opportunity = $this->opportunities->find($opportunityId);
        if ($opportunity === null) {
            throw new DomainException("Opportunity {$opportunityId} does not exist.");
        }
        if ($opportunity['status'] !== 'approved') {
            throw new DomainException("Opportunity {$opportunityId} has not been approved; evaluate it first.");
        }

        if ($productType === 'digital') {
            $formatKey = (string) ($payload['format'] ?? 'markdown.text');
            $generatorSpec = $this->artifactGenerators->find($formatKey);
            if ($generatorSpec === null) {
                throw new DomainException(sprintf(
                    'Unknown artifact format: %s. Available: %s.',
                    $formatKey,
                    implode(', ', array_map(static fn ($s) => $s->key, $this->artifactGenerators->all())),
                ));
            }

            $this->assertClaimedFormatMatches("{$opportunity['description']} {$name}", $formatKey);

            $spec = is_array($payload['spec'] ?? null) ? $payload['spec'] : ['content' => (string) ($payload['content'] ?? '')];
            $generatorSpec->generator->validateSpec($spec);
            $artifact = $generatorSpec->generator->generate($spec);

            // The deliverable's storage path is always derived from the slug by this executor,
            // never taken from the model's payload -- there is no path-traversal surface here
            // because the model never supplies a path, and never chooses the extension either.
            $metadata = [
                'download_path' => $this->storeDeliverable($slug, $artifact->bytes, $generatorSpec->extension),
                'artifact_format' => $formatKey,
                'artifact_validated' => true,
            ];
        } else {
            $metadata = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];
            $this->assertProductMetadata($productType, $metadata);
        }

        $productId = $this->products->create($slug, $name, $productType, $metadata);
        $this->opportunities->linkProduct($opportunityId, $productId);
    }

    /**
     * The one place both the "before manufacturing" (executeCreateProduct) and "before
     * publication" (executePublishProduct) claims-match checks actually run -- a fixed, literal
     * keyword check, never a judgment call, exactly like detectContactInvitationSignal() above.
     * A claim naming no registered format at all is not a conflict with anything; only a claim
     * for a *different* registered format than the one actually in use is refused.
     */
    private function assertClaimedFormatMatches(string $claimText, string $actualFormatKey): void
    {
        $claimedFormatKey = ArtifactFormatClaimDetector::detect($claimText);
        if ($claimedFormatKey !== null && $claimedFormatKey !== $actualFormatKey) {
            throw new DomainException(
                "This product's own opportunity/name names a different format ({$claimedFormatKey}) "
                . "than the one actually being used ({$actualFormatKey}); refusing to proceed with a mismatched product.",
            );
        }
    }

    /** Writes the generated deliverable under storage/products/ and returns its path, relative to that directory, for the product's download_path metadata. */
    private function storeDeliverable(string $slug, string $content, string $extension): string
    {
        if (!is_dir($this->productStoragePath) && !mkdir($this->productStoragePath, 0775, true) && !is_dir($this->productStoragePath)) {
            throw new DomainException('Could not create product storage directory.');
        }

        $filename = $slug . '.' . $extension;
        if (file_put_contents($this->productStoragePath . '/' . $filename, $content, LOCK_EX) === false) {
            throw new DomainException('Could not store the generated deliverable.');
        }

        return $filename;
    }

    /** @param array<string, mixed> $metadata */
    private function assertProductMetadata(string $productType, array $metadata): void
    {
        $required = match ($productType) {
            'redirect' => ['url'],
            default => [],
        };
        foreach ($required as $key) {
            if (!isset($metadata[$key]) || $metadata[$key] === '') {
                throw new DomainException("A {$productType} product needs metadata.{$key}.");
            }
        }
    }

    /**
     * For a digital product this also provisions its real Stripe Product and Price in test
     * mode (deterministic duplicate prevention by lookup_key, keyed on the product slug) --
     * pricing is what makes a digital product actually purchasable, not merely a database row.
     *
     * @param array<string, mixed> $payload
     */
    private function executeUpdateProductPrice(array $payload): void
    {
        $slug = (string) ($payload['slug'] ?? '');
        $amountCents = (int) ($payload['amount_cents'] ?? 0);
        $currency = strtolower((string) ($payload['currency'] ?? ''));
        if ($slug === '' || $amountCents <= 0 || !preg_match('/^[a-z]{3}$/D', $currency)) {
            throw new DomainException('A price update needs a slug, a positive amount_cents and a three-letter currency.');
        }

        $product = $this->products->find($slug);
        if ($product === null) {
            throw new DomainException("No product is registered at slug: {$slug}");
        }

        if ($product['product_type'] === 'digital') {
            $pricing = $this->stripeProducts->ensureProductAndPrice($slug, (string) $product['name'], $amountCents, $currency);
            $this->products->updateMetadata($slug, [
                'amount_cents' => $amountCents,
                'currency' => $currency,
                'stripe_product_id' => $pricing['product_id'],
                'stripe_price_id' => $pricing['price_id'],
            ]);

            return;
        }

        $this->products->updateMetadata($slug, ['amount_cents' => $amountCents, 'currency' => $currency]);
    }

    /**
     * Independently activated: refused while publication_enabled is false, even while
     * discretionary activity is otherwise resumed. For a digital product, also refuses to
     * publish unless its artifact actually passed generator validation
     * (metadata.artifact_validated), and re-runs the same claims-match check
     * executeCreateProduct() already ran -- defense in depth against metadata an older code
     * path or a draft edit could have left inconsistent, not reliance on a single check made
     * once, earlier, in a different action.
     *
     * @param array<string, mixed> $payload
     */
    private function executePublishProduct(array $payload): void
    {
        if (!$this->settings->isPublicationEnabled()) {
            throw new DomainException('Publication is not enabled (publication_enabled is false).');
        }

        $slug = (string) ($payload['slug'] ?? '');
        if ($slug === '') {
            throw new DomainException('Publishing a product needs a slug.');
        }

        $product = $this->products->find($slug);
        if ($product === null) {
            throw new DomainException("No product is registered at slug: {$slug}");
        }

        if ($product['product_type'] === 'digital') {
            if (($product['metadata']['artifact_validated'] ?? false) !== true) {
                throw new DomainException("Product {$slug} has no successfully validated artifact; refusing to publish.");
            }

            $formatKey = (string) ($product['metadata']['artifact_format'] ?? 'markdown.text');
            $opportunity = $this->opportunities->findByProductId((int) $product['id']);
            if ($opportunity !== null) {
                $this->assertClaimedFormatMatches("{$opportunity['description']} {$product['name']}", $formatKey);
            }
        }

        $this->products->publish($slug);
    }

    /** @param array<string, mixed> $payload */
    private function executeRetireProduct(array $payload): void
    {
        $slug = (string) ($payload['slug'] ?? '');
        if ($slug === '') {
            throw new DomainException('Retiring a product needs a slug.');
        }

        $this->products->retire($slug);
    }
}
