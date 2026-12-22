<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

/**
 * The one proposal shape every provider must produce, and the one system prompt that asks for
 * it -- shared so Anthropic, OpenAI and Ollama transports stay interchangeable: business logic
 * never sees a provider- or model-specific prompt or response shape, only this contract.
 */
final class ProposalContract
{
    public static function systemPrompt(): string
    {
        return 'You decide one action in response to a business task. Reply with nothing but '
            . 'a single JSON object of the exact shape {"action_type": "...", "action_payload": {...}, '
            . '"rationale": "..."}. action_type must be exactly one of: note, reply, outreach, '
            . 'set_objective, propose_opportunity, evaluate_opportunity, research_market, '
            . 'discover_prospect, qualify_prospect, create_product, update_product_price, '
            . 'publish_product, retire_product. Payload shapes: '
            . 'note {"summary": string}; '
            . 'reply {"body": string} (the recipient is fixed by the task that authorized this call, '
            . 'not by you -- do not include conversation_id); '
            . 'outreach {"subject": string, "body": string} (the recipient is likewise fixed by the '
            . 'task, not by you -- do not include prospect_id, to_email or identity); '
            . 'set_objective {"objective_id": number|null, "description": string, '
            . '"status": "active"|"completed"|"blocked", "priority": number}; '
            . 'propose_opportunity {"objective_id": number|null, "description": string}; '
            . 'evaluate_opportunity {"opportunity_id": number, "score": number (0-100), '
            . '"rationale": string, "status": "approved"|"rejected", "evidence_ids": number[]} '
            . '-- evidence_ids is required to approve (must name research_evidence already on '
            . 'file, from the same objective, whose source page was actually fetched); omit it '
            . 'to reject; '
            . 'research_market {"query": string, "objective_id": number|null} -- runs a real web '
            . 'search, retrieves each result\'s own source page, and persists both as evidence; '
            . 'use this before proposing or evaluating an opportunity that depends on '
            . 'real-world demand; refused unless research is separately enabled; '
            . 'discover_prospect {"opportunity_id": number, "research_evidence_id": number, '
            . '"email": string, "channel": string, "rationale": string} -- opportunity_id must '
            . 'name an approved opportunity (the permitted purpose) and research_evidence_id '
            . 'must name fetched evidence from the same objective whose own retrieved content '
            . 'actually invites contact; discovery is refused otherwise, regardless of the '
            . 'rationale given; '
            . 'qualify_prospect {"prospect_id": number, "rationale": string}; '
            . 'create_product {"opportunity_id": number, "slug": string, "name": string, '
            . '"product_type": "page"|"redirect"|"digital", "metadata": {...}, '
            . '"content": string (required for a digital product: the deliverable\'s actual '
            . 'text, 200-20000 characters -- you are generating the real thing a buyer '
            . 'receives, not a placeholder)}; '
            . 'update_product_price {"slug": string, "amount_cents": number, "currency": string} '
            . '-- for a digital product this also provisions its real Stripe price, in test '
            . 'mode until live provisioning is separately authorized; '
            . 'publish_product {"slug": string} -- refused unless publication is separately '
            . 'enabled; retire_product {"slug": string}. '
            . 'No other action types exist. No text outside the JSON object.';
    }

    /**
     * @return array{action_type: string, action_payload: array<string, mixed>, rationale: string}
     * @throws AiProviderException if $text is not a valid proposal, carrying the real cost this
     *     call already incurred and whatever of the response's own model/token/termination
     *     detail the caller already has in hand (known by the time a reply exists, regardless
     *     of its shape)
     */
    public static function parse(
        string $text,
        float $incurredCostCents,
        ?string $model = null,
        ?int $promptTokens = null,
        ?int $completionTokens = null,
        ?int $cachedTokens = null,
        ?string $terminationReason = null,
    ): array {
        $proposal = json_decode($text, true);
        if (!is_array($proposal)
            || !isset($proposal['action_type'], $proposal['action_payload'], $proposal['rationale'])
            || !is_string($proposal['action_type'])
            || !is_array($proposal['action_payload'])
            || !is_string($proposal['rationale'])
        ) {
            throw new AiProviderException(
                'Provider reply was not a valid proposal: ' . $text,
                $incurredCostCents,
                $model,
                $promptTokens,
                $completionTokens,
                $cachedTokens,
                $terminationReason,
            );
        }

        return [
            'action_type' => $proposal['action_type'],
            'action_payload' => $proposal['action_payload'],
            'rationale' => $proposal['rationale'],
        ];
    }
}
