<?php
/**
 * A loopback fixture standing in for the Anthropic Messages API, for the end-to-end acceptance
 * test (tests/e2e.php) only -- never used by tests/agent.php, which scripts each individual
 * response itself. This one computes its decision from the real request content: the same
 * context a functional-area reasoning handler actually builds (existing products, research
 * evidence, financial performance), applying one fixed, deterministic policy per area. It
 * simulates a provider's responses, the same way the Stripe and search fixtures simulate
 * payment events and market conditions -- the business logic that connects one decision to the
 * next is the real handler/AgentService/AgentActionExecutor code, not this file; this file
 * only stands in for what a real model would reply given the same facts.
 *
 * Which functional area is asking is never told to this fixture directly (task_type is not
 * part of the real HTTP request a provider receives) -- it is inferred from which area-specific
 * keys this cycle's own context actually carries, the same way a real model would recognize its
 * own area from the context shape it was given.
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

$slugFor = static fn (int $objectiveId): string => 'fixture-ebook-' . $objectiveId;

// This run's own objective, picked out of active_objectives (which also carries any other real
// objective the shared dev database happens to have) by the one marker only this test's own
// objective's description contains.
$findOwnObjective = static function (array $context): ?array {
    foreach ($context['active_objectives'] ?? [] as $objective) {
        if (str_contains((string) $objective['description'], 'test-phase7')) {
            return $objective;
        }
    }

    return null;
};

$note = static fn (string $summary): array => [
    'action_type' => 'note',
    'action_payload' => ['summary' => $summary],
    'rationale' => 'n/a',
];

/** market_research: research_market, propose_opportunity, evaluate_opportunity */
$decideMarketResearch = static function (array $context) use ($findOwnObjective, $note): array {
    $objective = $findOwnObjective($context);
    if ($objective === null) {
        return $note('Waiting on a test-phase7 objective to reason about.');
    }
    $objectiveId = (int) $objective['id'];

    $myProposed = array_values(array_filter(
        $context['proposed_opportunities'] ?? [],
        static fn (array $o): bool => $o['objective_id'] === $objectiveId,
    ));
    $myApproved = array_values(array_filter(
        $context['approved_opportunities'] ?? [],
        static fn (array $o): bool => $o['objective_id'] === $objectiveId,
    ));

    if ($myProposed === [] && $myApproved === []) {
        return [
            'action_type' => 'propose_opportunity',
            'action_payload' => ['objective_id' => $objectiveId, 'description' => 'A short digital ebook addressing: ' . $objective['description']],
            'rationale' => 'No opportunity exists yet for this objective (a prior one, if any, was rejected).',
        ];
    }

    if ($myProposed === []) {
        // Already approved -- whether still product-less or already has a product, there is
        // nothing left here either way: product_development's or business_strategy's turn.
        return $note('An opportunity for this objective is already approved; waiting on product development.');
    }

    $myEvidence = array_values(array_filter(
        $context['recent_research_evidence'] ?? [],
        static fn (array $e): bool => $e['objective_id'] === $objectiveId,
    ));
    $fetchedEvidenceIds = array_values(array_map(
        static fn (array $e): int => (int) $e['id'],
        array_filter($myEvidence, static fn (array $e): bool => $e['retrieval_status'] === 'fetched'),
    ));

    if ($fetchedEvidenceIds === []) {
        return [
            'action_type' => 'research_market',
            'action_payload' => ['query' => $objective['description'], 'objective_id' => $objectiveId],
            'rationale' => 'An opportunity should be grounded in real demand before it is evaluated.',
        ];
    }

    return [
        'action_type' => 'evaluate_opportunity',
        'action_payload' => ['opportunity_id' => $myProposed[0]['id'], 'score' => 80, 'rationale' => 'Real demand signals are on file.', 'status' => 'approved', 'evidence_ids' => $fetchedEvidenceIds],
        'rationale' => 'Evidence supports this opportunity.',
    ];
};

/** product_development: create_product, update_product_price, publish_product, retire_product */
$decideProductDevelopment = static function (array $context) use ($findOwnObjective, $slugFor, $note): array {
    $objective = $findOwnObjective($context);
    if ($objective === null) {
        return $note('Waiting on a test-phase7 objective to reason about.');
    }
    $objectiveId = (int) $objective['id'];
    $ownSlug = $slugFor($objectiveId);

    $myApprovedWithoutProduct = array_values(array_filter(
        $context['approved_opportunities_without_a_product'] ?? [],
        static fn (array $o): bool => $o['objective_id'] === $objectiveId,
    ));
    if ($myApprovedWithoutProduct !== []) {
        $content = str_repeat('A short, focused guide written to address exactly this opportunity. ', 10);

        return [
            'action_type' => 'create_product',
            'action_payload' => [
                'opportunity_id' => $myApprovedWithoutProduct[0]['id'],
                'slug' => $ownSlug,
                'name' => 'Fixture Ebook',
                'product_type' => 'digital',
                'content' => $content,
            ],
            'rationale' => 'The opportunity is approved; the deliverable can now be produced.',
        ];
    }

    $ownProduct = null;
    foreach ($context['products'] ?? [] as $product) {
        if ($product['slug'] === $ownSlug) {
            $ownProduct = $product;
            break;
        }
    }

    if ($ownProduct === null) {
        return $note('Waiting on an approved opportunity for this objective.');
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
        foreach ($context['financial_performance']['by_product'] ?? [] as $row) {
            if ($row['slug'] === $ownProduct['slug'] && (int) $row['revenue_cents'] > 0) {
                return [
                    'action_type' => 'retire_product',
                    'action_payload' => ['slug' => $ownProduct['slug']],
                    'rationale' => 'This product has sold; its run under this objective is complete.',
                ];
            }
        }

        // Published and not yet sold: nothing left for the agent itself to do but wait --
        // customer acquisition in the new model is a (simulated, here) customer discovering
        // and buying the product through the public site, never an agent-initiated contact.
    }

    return $note('Waiting for the next external event.');
};

/** business_strategy: set_objective */
$decideBusinessStrategy = static function (array $context) use ($findOwnObjective, $note): array {
    $objective = $findOwnObjective($context);
    if ($objective === null) {
        return $note('No test-phase7 objective currently needs strategic attention.');
    }
    $objectiveId = (int) $objective['id'];

    $myProgress = null;
    foreach ($context['objective_progress'] ?? [] as $progress) {
        if ($progress['objective_id'] === $objectiveId) {
            $myProgress = $progress;
            break;
        }
    }

    foreach ($myProgress['opportunities'] ?? [] as $opportunity) {
        if ($opportunity['product_status'] === 'retired' && (int) ($opportunity['product_revenue_cents'] ?? 0) > 0) {
            return [
                'action_type' => 'set_objective',
                'action_payload' => ['objective_id' => $objectiveId, 'description' => $objective['description'], 'status' => 'completed', 'priority' => (int) $objective['priority']],
                'rationale' => 'The product sold and has been retired; this objective is done.',
            ];
        }
    }

    return $note('This objective\'s own product has not yet sold and retired.');
};

if (isset($context['objective_progress'])) {
    $proposal = $decideBusinessStrategy($context);
} elseif (isset($context['financial_performance'])) {
    $proposal = $decideProductDevelopment($context);
} elseif (isset($context['proposed_opportunities'])) {
    $proposal = $decideMarketResearch($context);
} else {
    $proposal = $note('Unrecognized functional area context shape.');
}

$response = [
    'model' => (string) ($request['model'] ?? 'claude-test-fixture'),
    'content' => [['type' => 'text', 'text' => json_encode($proposal, JSON_THROW_ON_ERROR)]],
    'usage' => ['input_tokens' => 200, 'output_tokens' => 80],
    'stop_reason' => 'end_turn',
];

header('Content-Type: application/json');
echo json_encode($response, JSON_THROW_ON_ERROR);
