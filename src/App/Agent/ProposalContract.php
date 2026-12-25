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
     * One payload-shape description per action_type, keyed exactly as
     * AgentActionExecutor::ACTION_TYPES spells it -- the single place this prompt's action
     * catalog is defined, so systemPrompt() can enumerate all of it or, for a functional-area
     * handler restricted to a subset, only the allowed ones. Adding an action to
     * AgentActionExecutor::ACTION_TYPES without adding its entry here is caught by
     * tests/agent.php's own completeness assertion, not left to be discovered empirically.
     *
     * @return array<string, string>
     */
    private static function actionDescriptions(): array
    {
        return [
            'note' => 'note {"summary": string}',
            'reply' => 'reply {"body": string} (the recipient is fixed by the task that '
                . 'authorized this call, not by you -- do not include conversation_id)',
            'set_objective' => 'set_objective {"objective_id": number|null, "description": '
                . 'string, "status": "active"|"completed"|"blocked", "priority": number}',
            'propose_opportunity' => 'propose_opportunity {"objective_id": number|null, '
                . '"description": string}',
            'evaluate_opportunity' => 'evaluate_opportunity {"opportunity_id": number, "score": '
                . 'number (0-100), "rationale": string, "status": "approved"|"rejected", '
                . '"evidence_ids": number[]} -- evidence_ids is required to approve (must name '
                . 'research_evidence already on file, from the same objective, whose source page '
                . 'was actually fetched); omit it to reject',
            'research_market' => 'research_market {"query": string, "objective_id": number|null} '
                . '-- runs a real web search, retrieves each result\'s own source page, and '
                . 'persists both as evidence; use this before proposing or evaluating an '
                . 'opportunity that depends on real-world demand; refused unless research is '
                . 'separately enabled',
            'create_product' => 'create_product {"opportunity_id": number, "slug": string, '
                . '"name": string, "product_type": "page"|"redirect"|"digital", "metadata": {...}, '
                . '"format": string (required for a digital product: exactly one of the registered '
                . 'artifact formats listed below), "spec": object (required for a digital product: '
                . 'must match the chosen format\'s own required shape exactly, listed below -- this '
                . 'is the real deliverable a buyer receives, not a placeholder)}',
            'update_product_price' => 'update_product_price {"slug": string, "amount_cents": '
                . 'number, "currency": string} -- for a digital product this also provisions its '
                . 'real Stripe price, in test mode until live provisioning is separately authorized',
            'publish_product' => 'publish_product {"slug": string} -- refused unless publication '
                . 'is separately enabled',
            'retire_product' => 'retire_product {"slug": string}',
            'inspect_website' => 'inspect_website {"url": string, "target": "self"|"competitor", '
                . '"objective_id": number|null} -- runs a real Lighthouse audit of the given URL '
                . '(your own public page or a competitor\'s) and, when available, captures a real '
                . 'rendered screenshot; refused unless research is separately enabled',
            'create_site' => 'create_site {"slug": string, "name": string, "theme_key": string '
                . '(one of the registered theme_keys below), "nav": [{"label": string, "href": '
                . 'string}] (href must start with "/")} -- a new public presence under its own '
                . 'directory /{slug}, never under /website (the permanent storefront, managed '
                . 'through update_site_page with site_slug "website" instead)',
            'update_site_page' => 'update_site_page {"site_slug": string, "page_slug": string, '
                . '"spec": object, "theme_key": string (optional), "nav": [...] (optional, ignored '
                . 'for site_slug "website")} -- for site_slug "website" (pages "index", '
                . '"calculator", "product", "buy", "order"), spec is a presentation skin over an '
                . 'already-working page: {"theme_key": string, "headline": string|null, "subcopy": '
                . 'string|null}; for any other site_slug, spec is the full page: {"theme_key": '
                . 'string, "nav": [...], "sections": [...]} where each section is exactly one of: '
                . '{"type": "hero", "headline": string, "subcopy": string}, {"type": "text_block", '
                . '"heading": string, "body": string}, {"type": "feature_grid", "heading": string, '
                . '"items": [{"title": string, "body": string}]}, {"type": "product_list", '
                . '"heading": string, "note": string} (always renders your real, currently '
                . 'published digital products -- never name a specific product here), {"type": '
                . '"cta", "text": string, "href": string} (href must start with "/"); there is no '
                . 'section type for a testimonial or endorsement of any kind -- never fabricate one',
            'publish_site' => 'publish_site {"slug": string} -- refused unless publication is '
                . 'separately enabled',
            'retire_site' => 'retire_site {"slug": string} -- refuses the permanent "website" site',
            'revert_site_page' => 'revert_site_page {"site_slug": string, "page_slug": string, '
                . '"to_version": number} -- restores an earlier version\'s content as a new '
                . 'version; nothing is ever deleted, so the version being reverted from stays on '
                . 'file too',
            'update_product_presentation' => 'update_product_presentation {"slug": string, '
                . '"spec": {"headline": string, "description": string, "highlights": string[] (at '
                . 'most 6)}} -- writes a new version of that specific product\'s own sales copy: '
                . 'what a real customer reads on its purchase page, distinct from '
                . 'update_product_price, which only sets what they pay; there is no field for a '
                . 'testimonial or customer quote -- never fabricate one',
            'revert_product_presentation' => 'revert_product_presentation {"slug": string, '
                . '"to_version": number} -- restores an earlier presentation version as a new '
                . 'version; nothing is ever deleted',
            'report_technical_limitation' => 'report_technical_limitation {"description": string, '
                . '"evidence": string|null, "objective_id": number|null, "expected_metric": '
                . 'string|null} -- reports a missing capability (not a commercial decision) to '
                . 'engineering; deduplicated against any other still-open report of the same '
                . 'limitation. expected_metric, when this limitation blocks a measurable '
                . 'commercial outcome, must be one of commercial_funnel\'s own keys (e.g. '
                . '"product_visitors_all_time") -- its real current value is captured now as a '
                . 'baseline, and resolve_ticket later re-measures the same key to check whether '
                . 'the fix actually moved it, rather than trusting a resolution summary alone',
            'run_social_listening' => 'run_social_listening {"business_id": number, "query": '
                . 'string, "objective_id": number|null, "platform_key": string|null, "limit": '
                . 'number|null (1-50, default 20)} -- searches every connected, active social '
                . 'account for that business matching the query (or only the given platform_key) '
                . 'and records each new result as a discovery; use this when you have a specific '
                . 'query worth searching right now, distinct from the routine listening sweep that '
                . 'already runs on a schedule',
            'evaluate_discovery' => 'evaluate_discovery {"discovery_id": number, '
                . '"commercial_relevance": "none"|"low"|"medium"|"high", "purchase_intent": '
                . '"none"|"low"|"medium"|"high", "applicable_rules": string|null, '
                . '"potential_response": string|null} -- judges a discovery\'s own captured post '
                . 'content, already on file, never re-fetched here; a discovery can only be '
                . 'evaluated once',
            'record_community_intelligence' => 'record_community_intelligence {"platform_key": '
                . 'string, "community_key": string, "business_id": number|null, "purpose": '
                . 'string|null, "audience": string|null, "rules": string|null, '
                . '"commercial_participation_restrictions": string|null, '
                . '"designated_promotional_opportunities": string|null, "relevant_subjects": '
                . 'string[]|null} -- what you have learned about a community\'s own participation '
                . 'requirements, so a later respond_to_discovery/publish_social_content checks it '
                . 'automatically; recording intelligence about a community already on file merges '
                . 'into it, never duplicates it',
            'create_referral_link' => 'create_referral_link {"business_id": number, '
                . '"target_path": string, "campaign_id": number|null, "discovery_id": number|null} '
                . '-- generates one fresh, opaque attribution token and the exact URL to embed in a '
                . 'future publish_social_content/respond_to_discovery body',
            'create_campaign' => 'create_campaign {"business_id": number, "objective_id": number, '
                . '"name": string, "acquisition_hypothesis": string, "channels": string[] (at '
                . 'least one), "product_id": number|null, "audience": string|null, '
                . '"content_strategy": string|null, "schedule": object|null, '
                . '"resource_allocation_cents": number|null, "success_criteria": string|null, '
                . '"social_account_ids": number[]|null}',
            'update_campaign_strategy' => 'update_campaign_strategy {"campaign_id": number, '
                . '"content_strategy": string|null, "acquisition_hypothesis": string|null, '
                . '"audience": string|null}',
            'activate_campaign' => 'activate_campaign {"campaign_id": number}',
            'pause_campaign' => 'pause_campaign {"campaign_id": number}',
            'terminate_campaign' => 'terminate_campaign {"campaign_id": number}',
            'evaluate_campaign' => 'evaluate_campaign {"campaign_id": number, "decision": '
                . '"continue"|"adjust"|"expand"|"terminate", "narrative": string, '
                . '"primary_metric_value": number, "metrics": object|null} -- '
                . 'primary_metric_value is the one number success_criteria is actually judged '
                . 'against (e.g. conversions this period), compared against the value you '
                . 'reported last time: a fourth consecutive "adjust" with no improvement is '
                . 'refused, so pick expand, terminate, or a materially different change once '
                . 'that happens; a "terminate" decision also terminates the campaign',
            'publish_social_content' => 'publish_social_content {"business_id": number, '
                . '"social_account_id": number, "body": string, "campaign_id": number|null, '
                . '"dedup_key": string|null} -- an original, non-promotional-spam post; drafts '
                . 'grounded content only, every structural check (activation control, account '
                . 'status, platform capability) is enforced on execution, not by you; identical '
                . 'content from the same account can never be queued twice',
            'respond_to_discovery' => 'respond_to_discovery {"business_id": number, '
                . '"discovery_id": number, "social_account_id": number, "body": string, '
                . '"campaign_id": number|null} -- the only path by which this engine may address '
                . 'someone who has not already reached out: a reply to an already-public, '
                . 'already-evaluated discovery; refused if the discovery\'s community is marked '
                . '"avoid" or it already has a response',
            'reallocate_resources' => 'reallocate_resources {"percentages": {"acquisition": '
                . 'number, "market_research": number, "product_development": number, '
                . '"business_strategy": number, "site_maintenance": number, "engineering": '
                . 'number}, "rationale": string} -- changes every functional area\'s own '
                . 'scheduling weight at once (a relative share of the scheduler\'s '
                . 'workload-driven turns, never a dollar budget); the six percentages must sum '
                . 'to exactly 100, and rationale must be grounded in real '
                . 'spend/effort-vs-outcome data, never a guess',
            'triage_discovery' => 'triage_discovery {"discovery_id": number, "verdict": '
                . '"promising"|"discarded"} -- the one action this cheap-tier classification '
                . 'pass may take: judging only whether a single discovery\'s own expressed_problem '
                . 'shows real commercial relevance worth a later, more expensive '
                . 'evaluate_discovery, never the full judgment evaluate_discovery itself makes. '
                . '"discarded" removes it from frontier\'s attention entirely',
            'submit_sandbox_job' => 'submit_sandbox_job {"ticket_id": number, "job_type": '
                . '"read_file"|"apply_patch"|"run_tests", "payload": object} -- queues one job '
                . 'on the engineering registry\'s sandbox queue and returns immediately; '
                . 'payload is {"path": string} for read_file, {"description": string, "files": '
                . '[{"path": string, "content": string}]} for apply_patch (full file contents, '
                . 'never a hand-written diff), or {} for run_tests',
            'submit_deploy_job' => 'submit_deploy_job {"ticket_id": number, "job_type": '
                . '"open_pr"|"check_pr_status"|"merge"|"deploy"|"rollback", "payload": object} '
                . '-- queues one job on the engineering registry\'s deploy queue and returns '
                . 'immediately; payload is {"branch": string, "title": string, "body": string, '
                . '"diff": string} for open_pr (diff must be the exact text a prior run_tests '
                . 'job already validated), {"pr_number": number} for check_pr_status or merge, '
                . '{} for deploy, or {"reason": string} for rollback',
            'resolve_ticket' => 'resolve_ticket {"ticket_id": number, "resolution_summary": '
                . 'string} -- closes an engineering ticket; use only once a fix is actually '
                . 'deployed and verified, never merely merged. If this ticket named an '
                . 'expected_metric when reported, that figure is re-measured automatically at '
                . 'the moment of resolution and compared to its baseline -- recorded as '
                . 'verification_outcome, visible to a later cycle regardless of what '
                . 'resolution_summary claims',
        ];
    }

    /**
     * create_product's digital-product instructions are generated from $registry -- the exact
     * same list AgentActionExecutor consults to accept or refuse a format -- so this contract
     * and what actually executes can never drift apart: a format this prompt describes is
     * always real, and a format create_product actually accepts is always described here.
     *
     * @param array<int, string>|null $allowedActions Restricts the enumerated action catalog to
     *     this subset (e.g. one functional area's own allowed actions). Null enumerates every
     *     action_type in AgentActionExecutor::ACTION_TYPES, the historical, unrestricted default.
     */
    public static function systemPrompt(ArtifactGeneratorRegistry $registry, ?array $allowedActions = null): string
    {
        $descriptions = self::actionDescriptions();
        $actions = $allowedActions === null ? array_keys($descriptions) : $allowedActions;

        $unknown = array_diff($actions, array_keys($descriptions));
        if ($unknown !== []) {
            throw new \DomainException('Unknown action_type(s) in allowedActions: ' . implode(', ', $unknown));
        }

        $prompt = 'You decide one action in response to a business task. Reply with nothing but '
            . 'a single JSON object of the exact shape {"action_type": "...", "action_payload": {...}, '
            . '"rationale": "..."}. action_type must be exactly one of: ' . implode(', ', $actions) . '. '
            . 'There is no agent-initiated action that starts a '
            . 'new conversation of its own; email exists only to reply to one already underway. '
            . 'Payload shapes: '
            . implode('; ', array_map(static fn (string $action): string => $descriptions[$action], $actions))
            . '. ';

        if (in_array('create_site', $actions, true) || in_array('update_site_page', $actions, true)) {
            $prompt .= 'Registered theme_keys: ' . implode(', ', SitePresentationSchema::THEMES) . '. ';
        }

        $prompt .= 'No other action types exist. No text outside the JSON object.';

        if (in_array('create_product', $actions, true)) {
            $prompt .= "\n\nRegistered artifact formats for create_product's digital products -- a "
                . 'format not listed here does not exist; create_product refuses any other value:'
                . "\n" . $registry->promptInstructions();
        }

        return $prompt;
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
