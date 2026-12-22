<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use DomainException;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\ProductRepository;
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
        'create_product',
        'update_product_price',
        'publish_product',
        'retire_product',
    ];

    private const PRODUCT_TYPES = ['page', 'redirect', 'digital'];

    public function __construct(
        private readonly ContactRepository $contacts,
        private readonly ConversationRepository $conversations,
        private readonly OutboundMessageService $outbound,
        private readonly ActivityLog $activity,
        private readonly ObjectiveRepository $objectives,
        private readonly OpportunityRepository $opportunities,
        private readonly ProductRepository $products,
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
     * replying to one. Discretionary, not fulfillment -- suspension actually holds it.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $context
     */
    private function executeOutreach(array $payload, array $context): void
    {
        $identity = (string) ($context['identity'] ?? '');
        $to = (string) ($context['to_email'] ?? '');
        $subject = trim((string) ($payload['subject'] ?? ''));
        $body = trim((string) ($payload['body'] ?? ''));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || $subject === '' || $body === '') {
            throw new DomainException('Outreach needs an authorized identity and to_email, a subject and a non-empty body.');
        }

        $this->outbound->compose($identity, $to, $subject, $body, category: 'discretionary');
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

    /** @param array<string, mixed> $payload */
    private function executeCreateProduct(array $payload): void
    {
        $opportunityId = (int) ($payload['opportunity_id'] ?? 0);
        $slug = (string) ($payload['slug'] ?? '');
        $name = trim((string) ($payload['name'] ?? ''));
        $productType = (string) ($payload['product_type'] ?? '');
        $metadata = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];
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

        $this->assertProductMetadata($productType, $metadata);

        $productId = $this->products->create($slug, $name, $productType, $metadata);
        $this->opportunities->linkProduct($opportunityId, $productId);
    }

    /** @param array<string, mixed> $metadata */
    private function assertProductMetadata(string $productType, array $metadata): void
    {
        $required = match ($productType) {
            'redirect' => ['url'],
            'digital' => ['amount_cents', 'currency', 'download_path', 'stripe_price_id'],
            default => [],
        };
        foreach ($required as $key) {
            if (!isset($metadata[$key]) || $metadata[$key] === '') {
                throw new DomainException("A {$productType} product needs metadata.{$key}.");
            }
        }
    }

    /** @param array<string, mixed> $payload */
    private function executeUpdateProductPrice(array $payload): void
    {
        $slug = (string) ($payload['slug'] ?? '');
        $amountCents = (int) ($payload['amount_cents'] ?? 0);
        $currency = strtolower((string) ($payload['currency'] ?? ''));
        if ($slug === '' || $amountCents <= 0 || !preg_match('/^[a-z]{3}$/D', $currency)) {
            throw new DomainException('A price update needs a slug, a positive amount_cents and a three-letter currency.');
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
