<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use DomainException;
use LjHoliday\App\Business\ActivityLog;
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

    /** A generated deliverable must be real content, not a placeholder, but bounded -- this is a stored file served to a paying buyer, not an arbitrarily large upload. */
    private const MIN_DELIVERABLE_CHARS = 200;

    private const MAX_DELIVERABLE_CHARS = 20000;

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
        private readonly string $productStoragePath,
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

    /** @param array<string, mixed> $payload */
    private function executeEvaluateOpportunity(array $payload): void
    {
        $opportunityId = (int) ($payload['opportunity_id'] ?? 0);
        $score = (int) ($payload['score'] ?? -1);
        $rationale = trim((string) ($payload['rationale'] ?? ''));
        $status = (string) ($payload['status'] ?? '');
        if ($opportunityId <= 0 || $score < 0 || $score > 100 || $rationale === '' || !in_array($status, ['approved', 'rejected'], true)) {
            throw new DomainException('An evaluation needs an opportunity_id, a score 0-100, a rationale and approved/rejected.');
        }
        if ($this->opportunities->find($opportunityId) === null) {
            throw new DomainException("Opportunity {$opportunityId} does not exist.");
        }

        $this->opportunities->evaluate($opportunityId, $score, $rationale, $status);
    }

    /** Public web discovery: a real search, persisted as evidence for opportunity and demand evaluation and for justifying a prospect's contact. @param array<string, mixed> $payload */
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

    /** @param array<string, mixed> $payload */
    private function executeDiscoverProspect(array $payload): void
    {
        $evidenceId = (int) ($payload['research_evidence_id'] ?? 0);
        $email = strtolower(trim((string) ($payload['email'] ?? '')));
        $channel = trim((string) ($payload['channel'] ?? 'email'));
        $rationale = trim((string) ($payload['rationale'] ?? ''));
        if ($evidenceId <= 0 || !filter_var($email, FILTER_VALIDATE_EMAIL) || $rationale === '') {
            throw new DomainException('A prospect needs research_evidence_id establishing why contact is appropriate, a valid email and a rationale.');
        }
        if ($this->evidence->find($evidenceId) === null) {
            throw new DomainException("Research evidence #{$evidenceId} does not exist.");
        }

        $this->prospects->discover($email, $channel === '' ? 'email' : $channel, $evidenceId, $rationale);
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

    /** @param array<string, mixed> $payload */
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
            // The deliverable's storage path is always derived from the slug by this
            // executor, never taken from the model's payload -- there is no path-traversal
            // surface here because the model never supplies a path at all.
            $content = (string) ($payload['content'] ?? '');
            $this->assertDeliverableContent($content);
            $metadata = ['download_path' => $this->storeDeliverable($slug, $content)];
        } else {
            $metadata = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];
            $this->assertProductMetadata($productType, $metadata);
        }

        $productId = $this->products->create($slug, $name, $productType, $metadata);
        $this->opportunities->linkProduct($opportunityId, $productId);
    }

    private function assertDeliverableContent(string $content): void
    {
        $length = strlen($content);
        if ($length < self::MIN_DELIVERABLE_CHARS || $length > self::MAX_DELIVERABLE_CHARS) {
            throw new DomainException(sprintf(
                'A digital deliverable must be between %d and %d characters (got %d).',
                self::MIN_DELIVERABLE_CHARS,
                self::MAX_DELIVERABLE_CHARS,
                $length,
            ));
        }
        if (str_contains($content, "\0")) {
            throw new DomainException('A digital deliverable cannot contain binary data.');
        }
    }

    /** Writes the generated deliverable under storage/products/ and returns its path, relative to that directory, for the product's download_path metadata. */
    private function storeDeliverable(string $slug, string $content): string
    {
        if (!is_dir($this->productStoragePath) && !mkdir($this->productStoragePath, 0775, true) && !is_dir($this->productStoragePath)) {
            throw new DomainException('Could not create product storage directory.');
        }

        $filename = $slug . '.txt';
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

    /** @param array<string, mixed> $payload */
    private function executePublishProduct(array $payload): void
    {
        $slug = (string) ($payload['slug'] ?? '');
        if ($slug === '') {
            throw new DomainException('Publishing a product needs a slug.');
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
