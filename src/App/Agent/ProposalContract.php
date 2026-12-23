<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use LjHoliday\App\Agent\Artifacts\ArtifactGeneratorRegistry;

/**
 * The one proposal shape every provider must produce, and the one system prompt that asks for
 * it -- shared so Anthropic, OpenAI and Ollama transports stay interchangeable: business logic
 * never sees a provider- or model-specific prompt or response shape, only this contract.
 */
final class ProposalContract
{
    /**
     * create_product's digital-product instructions are generated from $registry -- the exact
     * same list AgentActionExecutor consults to accept or refuse a format -- so this contract
     * and what actually executes can never drift apart: a format this prompt describes is
     * always real, and a format create_product actually accepts is always described here.
     */
    public static function systemPrompt(ArtifactGeneratorRegistry $registry): string
    {
        return 'You decide one action in response to a business task. Reply with nothing but '
            . 'a single JSON object of the exact shape {"action_type": "...", "action_payload": {...}, '
            . '"rationale": "..."}. action_type must be exactly one of: note, reply, '
            . 'set_objective, propose_opportunity, evaluate_opportunity, research_market, '
            . 'create_product, update_product_price, '
            . 'publish_product, retire_product, inspect_website, create_site, '
            . 'update_site_page, publish_site, retire_site, revert_site_page, '
            . 'update_product_presentation, revert_product_presentation, '
            . 'report_technical_limitation. '
            . 'There is no agent-initiated action that starts a '
            . 'new conversation of its own; email exists only to reply to one already underway. '
            . 'Payload shapes: '
            . 'note {"summary": string}; '
            . 'reply {"body": string} (the recipient is fixed by the task that authorized this call, '
            . 'not by you -- do not include conversation_id); '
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
            . 'create_product {"opportunity_id": number, "slug": string, "name": string, '
            . '"product_type": "page"|"redirect"|"digital", "metadata": {...}, '
            . '"format": string (required for a digital product: exactly one of the registered '
            . 'artifact formats listed below), "spec": object (required for a digital product: '
            . 'must match the chosen format\'s own required shape exactly, listed below -- this '
            . 'is the real deliverable a buyer receives, not a placeholder)}; '
            . 'update_product_price {"slug": string, "amount_cents": number, "currency": string} '
            . '-- for a digital product this also provisions its real Stripe price, in test '
            . 'mode until live provisioning is separately authorized; '
            . 'publish_product {"slug": string} -- refused unless publication is separately '
            . 'enabled; retire_product {"slug": string}; '
            . 'inspect_website {"url": string, "target": "self"|"competitor", "objective_id": '
            . 'number|null} -- runs a real Lighthouse audit of the given URL (your own public '
            . 'page or a competitor\'s) and, when available, captures a real rendered '
            . 'screenshot; refused unless research is separately enabled; '
            . 'create_site {"slug": string, "name": string, "theme_key": string (one of the '
            . 'registered theme_keys below), "nav": [{"label": string, "href": string}] '
            . '(href must start with "/")} -- a new public presence under its own directory '
            . '/{slug}, never under /website (the permanent storefront, managed through '
            . 'update_site_page with site_slug "website" instead); '
            . 'update_site_page {"site_slug": string, "page_slug": string, "spec": object, '
            . '"theme_key": string (optional), "nav": [...] (optional, ignored for site_slug '
            . '"website")} -- for site_slug "website" (pages "index", "calculator", "product", '
            . '"buy", "order"), spec is a presentation skin over an already-working page: '
            . '{"theme_key": string, "headline": string|null, "subcopy": string|null}; for any '
            . 'other site_slug, spec is the full page: {"theme_key": string, "nav": [...], '
            . '"sections": [...]} where each section is exactly one of: '
            . '{"type": "hero", "headline": string, "subcopy": string}, '
            . '{"type": "text_block", "heading": string, "body": string}, '
            . '{"type": "feature_grid", "heading": string, "items": [{"title": string, "body": '
            . 'string}]}, {"type": "product_list", "heading": string, "note": string} (always '
            . 'renders your real, currently published digital products -- never name a specific '
            . 'product here), {"type": "cta", "text": string, "href": string} (href must start '
            . 'with "/"); there is no section type for a testimonial or endorsement of any kind '
            . '-- never fabricate one; '
            . 'publish_site {"slug": string} -- refused unless publication is separately '
            . 'enabled; retire_site {"slug": string} -- refuses the permanent "website" site; '
            . 'revert_site_page {"site_slug": string, "page_slug": string, "to_version": '
            . 'number} -- restores an earlier version\'s content as a new version; nothing is '
            . 'ever deleted, so the version being reverted from stays on file too. '
            . 'update_product_presentation {"slug": string, "spec": {"headline": string, '
            . '"description": string, "highlights": string[] (at most 6)}} -- writes a new '
            . 'version of that specific product\'s own sales copy: what a real customer reads '
            . 'on its purchase page, distinct from update_product_price, which only sets what '
            . 'they pay; there is no field for a testimonial or customer quote -- never '
            . 'fabricate one; '
            . 'revert_product_presentation {"slug": string, "to_version": number} -- restores an '
            . 'earlier presentation version as a new version; nothing is ever deleted; '
            . 'report_technical_limitation {"description": string, "evidence": string|null, '
            . '"objective_id": number|null} -- reports a missing capability (not a commercial '
            . 'decision) to engineering; deduplicated against any other still-open report of the '
            . 'same limitation. '
            . 'Registered theme_keys: ' . implode(', ', SitePresentationSchema::THEMES) . '. '
            . 'No other action types exist. No text outside the JSON object.'
            . "\n\nRegistered artifact formats for create_product's digital products -- a "
            . 'format not listed here does not exist; create_product refuses any other value:'
            . "\n" . $registry->promptInstructions();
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
