<?php
/**
 * A loopback fixture standing in for the Anthropic Messages API, for the end-to-end acceptance
 * test (tests/e2e.php) only -- never used by tests/agent.php, which scripts each individual
 * response itself. This one computes its decision from the real request content: the same
 * context AgentReasoningHandler actually builds (existing products, research evidence, the
 * prospect pipeline, financial performance), applying one fixed, deterministic policy. It
 * simulates a provider's responses, the same way the Stripe and search fixtures simulate
 * payment events and market conditions -- the business logic that connects one decision to the
 * next is the real AgentReasoningHandler/AgentService/AgentActionExecutor code, not this file;
 * this file only stands in for what a real model would reply given the same facts.
 */
declare(strict_types=1);

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $_SERVER['REQUEST_URI'] !== '/v1/messages') {
    http_response_code(404);
    exit;
}

$request = json_decode((string) file_get_contents('php://input'), true, flags: JSON_THROW_ON_ERROR);
$userContent = (string) ($request['messages'][0]['content'] ?? '');
$contextJson = substr($userContent, (int) strpos($userContent, "Context:\n") + strlen("Context:\n"));
$context = json_decode($contextJson, true, flags: JSON_THROW_ON_ERROR) ?? [];

$objective = $context['objective'] ?? ['id' => null, 'description' => 'the objective'];
$opportunities = $context['open_opportunities'] ?? [];
$products = $context['products'] ?? [];
$evidence = $context['research_evidence'] ?? [];
$pendingQualification = $context['pending_qualification'] ?? [];
$financial = $context['financial_performance']['by_product'] ?? [];

$slugFor = static fn (int $objectiveId): string => 'fixture-ebook-' . $objectiveId;

$decide = static function () use ($objective, $opportunities, $products, $evidence, $pendingQualification, $financial, $context, $slugFor): array {
    $objectiveId = $objective['id'];

    if ($opportunities === []) {
        return [
            'action_type' => 'propose_opportunity',
            'action_payload' => ['objective_id' => $objectiveId, 'description' => 'A short digital ebook addressing: ' . $objective['description']],
            'rationale' => 'No opportunity exists yet for this objective.',
        ];
    }

    if ($evidence === []) {
        return [
            'action_type' => 'research_market',
            'action_payload' => ['query' => $objective['description'], 'objective_id' => $objectiveId],
            'rationale' => 'An opportunity should be grounded in real demand before it is evaluated.',
        ];
    }

    $fetchedEvidenceIds = array_values(array_map(
        static fn (array $e): int => (int) $e['id'],
        array_filter($evidence, static fn (array $e): bool => $e['retrieval_status'] === 'fetched'),
    ));

    foreach ($opportunities as $opportunity) {
        if ($opportunity['status'] === 'proposed') {
            if ($fetchedEvidenceIds === []) {
                // Evidence exists but none of it was actually retrieved yet (a transient
                // fetch failure) -- research again rather than approving on unverified listings.
                return [
                    'action_type' => 'research_market',
                    'action_payload' => ['query' => $objective['description'], 'objective_id' => $objectiveId],
                    'rationale' => 'The evidence on file was never actually retrieved; try again.',
                ];
            }

            return [
                'action_type' => 'evaluate_opportunity',
                'action_payload' => ['opportunity_id' => $opportunity['id'], 'score' => 80, 'rationale' => 'Real demand signals are on file.', 'status' => 'approved', 'evidence_ids' => $fetchedEvidenceIds],
                'rationale' => 'Evidence supports this opportunity.',
            ];
        }
    }

    $approvedWithoutProduct = null;
    foreach ($opportunities as $opportunity) {
        if ($opportunity['status'] === 'approved' && $opportunity['product_id'] === null) {
            $approvedWithoutProduct = $opportunity;
            break;
        }
    }
    if ($approvedWithoutProduct !== null) {
        $content = str_repeat('A short, focused guide written to address exactly this opportunity. ', 10);

        return [
            'action_type' => 'create_product',
            'action_payload' => [
                'opportunity_id' => $approvedWithoutProduct['id'],
                'slug' => $slugFor((int) $objectiveId),
                'name' => 'Fixture Ebook',
                'product_type' => 'digital',
                'content' => $content,
            ],
            'rationale' => 'The opportunity is approved; the deliverable can now be produced.',
        ];
    }

    // Every decision from here reasons about this objective's own product specifically --
    // never about any other product that happens to exist elsewhere in the business
    // (products lists every product system-wide, deliberately, so a real model has the whole
    // business's context; a product of someone else's is not evidence about this one).
    $ownSlug = $slugFor((int) $objectiveId);
    $ownProduct = null;
    foreach ($products as $product) {
        if ($product['slug'] === $ownSlug) {
            $ownProduct = $product;
            break;
        }
    }

    if ($ownProduct === null) {
        return [
            'action_type' => 'note',
            'action_payload' => ['summary' => 'Waiting on the product this objective is creating.'],
            'rationale' => 'n/a',
        ];
    }

    if ($ownProduct['product_type'] === 'digital' && $ownProduct['has_deliverable'] && !$ownProduct['has_price']) {
        return [
            'action_type' => 'update_product_price',
            'action_payload' => ['slug' => $ownProduct['slug'], 'amount_cents' => 1900, 'currency' => 'usd'],
            'rationale' => 'The deliverable exists; it can now be priced.',
        ];
    }

    if ($ownProduct['status'] === 'draft' && $ownProduct['has_price']) {
        return [
            'action_type' => 'publish_product',
            'action_payload' => ['slug' => $ownProduct['slug']],
            'rationale' => 'The product is priced and ready to sell.',
        ];
    }

    if ($ownProduct['status'] === 'published') {
        foreach ($financial as $row) {
            if ($row['slug'] === $ownProduct['slug'] && (int) $row['revenue_cents'] > 0) {
                return [
                    'action_type' => 'retire_product',
                    'action_payload' => ['slug' => $ownProduct['slug']],
                    'rationale' => 'This product has sold; its run under this objective is complete.',
                ];
            }
        }

        if ($pendingQualification !== []) {
            $toQualify = $pendingQualification[0];

            return [
                'action_type' => 'qualify_prospect',
                'action_payload' => ['prospect_id' => $toQualify['id'], 'rationale' => 'Clear buying signal in the evidence already on file.'],
                'rationale' => 'A discovered prospect is ready to be qualified.',
            ];
        }

        if (($context['prospect_id'] ?? null) !== null) {
            return [
                'action_type' => 'outreach',
                'action_payload' => ['subject' => 'A short guide you might like', 'body' => 'We just published something you might find useful.'],
                'rationale' => 'A qualified prospect is ready to be contacted.',
            ];
        }

        $approvedOpportunity = null;
        foreach ($opportunities as $opportunity) {
            if ($opportunity['status'] === 'approved') {
                $approvedOpportunity = $opportunity;
                break;
            }
        }

        if ($fetchedEvidenceIds !== [] && $approvedOpportunity !== null) {
            return [
                'action_type' => 'discover_prospect',
                'action_payload' => [
                    'opportunity_id' => $approvedOpportunity['id'],
                    'research_evidence_id' => $fetchedEvidenceIds[0],
                    'email' => 'buyer-test-phase7@example.test',
                    'channel' => 'email',
                    'rationale' => 'This address matches the demand signal already on file.',
                ],
                'rationale' => 'The product is published; it is time to acquire a customer.',
            ];
        }
    }

    if ($ownProduct['status'] === 'retired') {
        return [
            'action_type' => 'set_objective',
            'action_payload' => ['objective_id' => $objectiveId, 'description' => $objective['description'], 'status' => 'completed', 'priority' => (int) $objective['priority']],
            'rationale' => 'The product sold and has been retired; this objective is done.',
        ];
    }

    return [
        'action_type' => 'note',
        'action_payload' => ['summary' => 'Waiting for the next external event.'],
        'rationale' => 'Nothing new to act on yet.',
    ];
};

$proposal = $decide();
$response = [
    'model' => (string) ($request['model'] ?? 'claude-test-fixture'),
    'content' => [['type' => 'text', 'text' => json_encode($proposal, JSON_THROW_ON_ERROR)]],
    'usage' => ['input_tokens' => 200, 'output_tokens' => 80],
    'stop_reason' => 'end_turn',
];

header('Content-Type: application/json');
echo json_encode($response, JSON_THROW_ON_ERROR);
