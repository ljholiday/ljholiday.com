<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use DomainException;
use LjHoliday\App\Acquisition\PublicationService;
use LjHoliday\App\Acquisition\SocialListeningService;
use LjHoliday\App\Agent\Artifacts\ArtifactFormatClaimDetector;
use LjHoliday\App\Agent\Artifacts\ArtifactGeneratorRegistry;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\BusinessRepository;
use LjHoliday\App\Business\CampaignRepository;
use LjHoliday\App\Business\CommunityRepository;
use LjHoliday\App\Business\DiscoveryRepository;
use LjHoliday\App\Business\EngineeringTicketRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\ProductPresentationRepository;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\App\Business\ReferralRepository;
use LjHoliday\App\Business\SitePageRepository;
use LjHoliday\App\Business\SiteRepository;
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
        'set_objective',
        'propose_opportunity',
        'evaluate_opportunity',
        'research_market',
        'create_product',
        'update_product_price',
        'publish_product',
        'retire_product',
        'inspect_website',
        'create_site',
        'update_site_page',
        'publish_site',
        'retire_site',
        'revert_site_page',
        'update_product_presentation',
        'revert_product_presentation',
        'report_technical_limitation',
        'run_social_listening',
        'evaluate_discovery',
        'record_community_intelligence',
        'create_referral_link',
        'create_campaign',
        'update_campaign_strategy',
        'activate_campaign',
        'pause_campaign',
        'terminate_campaign',
        'evaluate_campaign',
        'publish_social_content',
        'respond_to_discovery',
        'reallocate_resources',
        'triage_discovery',
        'submit_sandbox_job',
        'submit_deploy_job',
        'resolve_ticket',
    ];

    private const CAMPAIGN_EVALUATION_DECISIONS = ['continue', 'adjust', 'expand', 'terminate'];

    private const PRODUCT_TYPES = ['page', 'redirect', 'digital'];
    private const INSPECTION_TARGETS = ['self', 'competitor'];

    public function __construct(
        private readonly ContactRepository $contacts,
        private readonly ConversationRepository $conversations,
        private readonly OutboundMessageService $outbound,
        private readonly ActivityLog $activity,
        private readonly ObjectiveRepository $objectives,
        private readonly OpportunityRepository $opportunities,
        private readonly ProductRepository $products,
        private readonly ResearchEvidenceRepository $evidence,
        private readonly CommercialResearchService $research,
        private readonly StripeProductService $stripeProducts,
        private readonly OperationalSettings $settings,
        private readonly string $productStoragePath,
        private readonly ArtifactGeneratorRegistry $artifactGenerators,
        private readonly WebsiteInspectionService $websiteInspection,
        private readonly SiteRepository $sites,
        private readonly SitePageRepository $sitePages,
        private readonly SitePresentationValidator $presentationValidator,
        private readonly ProductPresentationRepository $productPresentations,
        private readonly ProductPresentationValidator $productPresentationValidator,
        private readonly EngineeringTicketRepository $engineeringTickets,
        private readonly SocialListeningService $socialListening,
        private readonly DiscoveryRepository $discoveries,
        private readonly CommunityRepository $communities,
        private readonly BusinessRepository $businesses,
        private readonly CampaignRepository $campaigns,
        private readonly PublicationService $publications,
        private readonly ReferralRepository $referrals,
        private readonly FunctionalAreaRepository $functionalAreas,
        private readonly EngineeringRegistryClient $engineeringRegistry,
        private readonly FunctionalAreaMetricsService $metrics,
    ) {
    }

    /**
     * Executes an already-authorized action. Throws DomainException for a payload that fails
     * validation; the caller is responsible for authorization (suspension, budget) upstream.
     *
     * $context is the task's own caller-supplied, trusted context -- not the model's output.
     * For 'reply' it is the sole source of who the message goes to: the model's payload
     * supplies only the drafted content, never the recipient, so a task can never be made to
     * correspond with someone outside what it was actually authorized to contact. There is no
     * agent-initiated action that starts a new conversation of its own: email exists here only
     * to reply to one already underway.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $context
     */
    public function execute(string $actionType, array $payload, array $context = []): void
    {
        match ($actionType) {
            'note' => $this->executeNote($payload),
            'reply' => $this->executeReply($payload, $context),
            'set_objective' => $this->executeSetObjective($payload),
            'propose_opportunity' => $this->executeProposeOpportunity($payload),
            'evaluate_opportunity' => $this->executeEvaluateOpportunity($payload),
            'research_market' => $this->executeResearchMarket($payload),
            'create_product' => $this->executeCreateProduct($payload),
            'update_product_price' => $this->executeUpdateProductPrice($payload),
            'publish_product' => $this->executePublishProduct($payload),
            'retire_product' => $this->executeRetireProduct($payload),
            'inspect_website' => $this->executeInspectWebsite($payload),
            'create_site' => $this->executeCreateSite($payload),
            'update_site_page' => $this->executeUpdateSitePage($payload),
            'publish_site' => $this->executePublishSite($payload),
            'retire_site' => $this->executeRetireSite($payload),
            'revert_site_page' => $this->executeRevertSitePage($payload),
            'update_product_presentation' => $this->executeUpdateProductPresentation($payload),
            'revert_product_presentation' => $this->executeRevertProductPresentation($payload),
            'report_technical_limitation' => $this->executeReportTechnicalLimitation($payload),
            'run_social_listening' => $this->executeRunSocialListening($payload),
            'evaluate_discovery' => $this->executeEvaluateDiscovery($payload),
            'record_community_intelligence' => $this->executeRecordCommunityIntelligence($payload),
            'create_referral_link' => $this->executeCreateReferralLink($payload),
            'create_campaign' => $this->executeCreateCampaign($payload),
            'update_campaign_strategy' => $this->executeUpdateCampaignStrategy($payload),
            'activate_campaign' => $this->executeActivateCampaign($payload),
            'pause_campaign' => $this->executePauseCampaign($payload),
            'terminate_campaign' => $this->executeTerminateCampaign($payload),
            'evaluate_campaign' => $this->executeEvaluateCampaign($payload),
            'publish_social_content' => $this->executePublishSocialContent($payload),
            'respond_to_discovery' => $this->executeRespondToDiscovery($payload),
            'reallocate_resources' => $this->executeReallocateResources($payload),
            'triage_discovery' => $this->executeTriageDiscovery($payload),
            'submit_sandbox_job' => $this->executeSubmitSandboxJob($payload),
            'submit_deploy_job' => $this->executeSubmitDeployJob($payload),
            'resolve_ticket' => $this->executeResolveTicket($payload),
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
     * keyword check, never a judgment call. A claim naming no registered format at all is not a conflict with anything; only a claim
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

    /**
     * Inspecting a URL -- the agent's own public pages or a competitor's -- via PageSpeed
     * Insights. WebsiteInspectionService itself enforces research_enabled and reserves this
     * call's real cost against both budget ceilings, the same discipline research_market
     * already uses, so inspection spending can never bypass the operating budget.
     *
     * @param array<string, mixed> $payload
     */
    private function executeInspectWebsite(array $payload): void
    {
        $url = trim((string) ($payload['url'] ?? ''));
        $target = (string) ($payload['target'] ?? '');
        if ($url === '' || !in_array($target, self::INSPECTION_TARGETS, true)) {
            throw new DomainException('Inspecting a website needs a url and a target of self or competitor.');
        }

        $objectiveId = $payload['objective_id'] ?? null;
        if ($objectiveId !== null) {
            $objectiveId = (int) $objectiveId;
            if ($this->objectives->find($objectiveId) === null) {
                throw new DomainException("Objective {$objectiveId} does not exist.");
            }
        }

        $result = $this->websiteInspection->inspect($url, $target, $objectiveId);
        $this->activity->record(
            category: 'agent',
            summary: "Inspected {$url} ({$target}): " . ($result['status'] === 'fetched' ? 'fetched.' : 'failed.'),
        );
    }

    /**
     * Agent-created public presences live under their own directory (/{slug}), never under
     * /website -- the permanent storefront site -- and never by filename: the slug is a
     * database row, not a path the agent ever writes to disk.
     *
     * @param array<string, mixed> $payload
     */
    private function executeCreateSite(array $payload): void
    {
        $slug = (string) ($payload['slug'] ?? '');
        $name = trim((string) ($payload['name'] ?? ''));
        $themeKey = (string) ($payload['theme_key'] ?? 'minimal');
        $nav = is_array($payload['nav'] ?? null) ? $payload['nav'] : [];
        if ($slug === '' || $name === '') {
            throw new DomainException('A site needs a slug and a name.');
        }

        $validatedTheme = $this->presentationValidator->validateThemeKey($themeKey);
        $validatedNav = $this->presentationValidator->validateNav($nav);

        $this->sites->create($slug, $name, $validatedTheme, $validatedNav);
    }

    /**
     * Writes a new version of one page, either on an agent-created site (full declarative
     * sections, SitePresentationValidator::validatePageSpec) or on the permanent storefront
     * site (a presentation skin over an already-working page,
     * SitePresentationValidator::validateSkinSpec) -- never application code or arbitrary
     * markup either way. A version is never overwritten: this always appends.
     *
     * @param array<string, mixed> $payload
     */
    private function executeUpdateSitePage(array $payload): void
    {
        $siteSlug = (string) ($payload['site_slug'] ?? '');
        $pageSlug = (string) ($payload['page_slug'] ?? '');
        $spec = is_array($payload['spec'] ?? null) ? $payload['spec'] : [];
        if ($siteSlug === '' || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $pageSlug)) {
            throw new DomainException('Updating a page needs a site_slug and a page_slug of lowercase letters, digits and hyphens.');
        }

        $site = $siteSlug === SiteRepository::PERMANENT_SLUG
            ? $this->sites->findOrCreatePermanentWebsiteSite()
            : $this->sites->find($siteSlug);
        if ($site === null) {
            throw new DomainException("No site is registered at slug: {$siteSlug}");
        }

        $isPermanent = (bool) $site['is_permanent'];
        $validatedSpec = $isPermanent
            ? $this->presentationValidator->validateSkinSpec($spec)
            : $this->presentationValidator->validatePageSpec($spec);

        $this->sitePages->addVersion((int) $site['id'], $pageSlug, $validatedSpec, SitePresentationSchema::MAX_PAGES_PER_SITE);

        $themeKey = isset($payload['theme_key']) ? $this->presentationValidator->validateThemeKey((string) $payload['theme_key']) : null;
        $siteNav = !$isPermanent && is_array($payload['nav'] ?? null)
            ? $this->presentationValidator->validateNav($payload['nav'])
            : null;
        if ($themeKey !== null || $siteNav !== null) {
            $this->sites->updatePresentation((int) $site['id'], $themeKey, $siteNav);
        }
    }

    /**
     * Independently activated: refused while publication_enabled is false, the same discipline
     * publish_product already uses -- the permanent storefront site is already always
     * published, so this only ever applies to an agent-created site.
     *
     * @param array<string, mixed> $payload
     */
    private function executePublishSite(array $payload): void
    {
        if (!$this->settings->isPublicationEnabled()) {
            throw new DomainException('Publication is not enabled (publication_enabled is false).');
        }

        $slug = (string) ($payload['slug'] ?? '');
        if ($slug === '') {
            throw new DomainException('Publishing a site needs a slug.');
        }

        $this->sites->publish($slug);
    }

    /** @param array<string, mixed> $payload */
    private function executeRetireSite(array $payload): void
    {
        $slug = (string) ($payload['slug'] ?? '');
        if ($slug === '') {
            throw new DomainException('Retiring a site needs a slug.');
        }

        $this->sites->retire($slug);
    }

    /**
     * Rollback is never a destructive rewrite: this always appends a new version whose spec
     * copies the named earlier version's, so the version being reverted *from* is preserved
     * too -- full history stays on file regardless of how many times a page is reverted.
     *
     * @param array<string, mixed> $payload
     */
    private function executeRevertSitePage(array $payload): void
    {
        $siteSlug = (string) ($payload['site_slug'] ?? '');
        $pageSlug = (string) ($payload['page_slug'] ?? '');
        $toVersion = (int) ($payload['to_version'] ?? 0);
        if ($siteSlug === '' || $pageSlug === '' || $toVersion <= 0) {
            throw new DomainException('Reverting a page needs a site_slug, a page_slug and a positive to_version.');
        }

        $site = $this->sites->find($siteSlug);
        if ($site === null) {
            throw new DomainException("No site is registered at slug: {$siteSlug}");
        }

        $this->sitePages->revertToVersion((int) $site['id'], $pageSlug, $toVersion);
    }

    /**
     * Writes a new version of a product's own commercial presentation -- headline, description,
     * highlights -- the content a prospective customer actually reads before buying, as opposed
     * to update_product_price, which only sets what they pay. Works on a draft or a published
     * product: setting the content never by itself makes it visible to a real customer, since
     * only an already-published product's page renders it at all.
     *
     * @param array<string, mixed> $payload
     */
    private function executeUpdateProductPresentation(array $payload): void
    {
        $slug = (string) ($payload['slug'] ?? '');
        $spec = is_array($payload['spec'] ?? null) ? $payload['spec'] : [];
        if ($slug === '') {
            throw new DomainException('Updating a product presentation needs a slug.');
        }

        $product = $this->products->find($slug);
        if ($product === null) {
            throw new DomainException("No product is registered at slug: {$slug}");
        }

        $validatedSpec = $this->productPresentationValidator->validate($spec);
        $this->productPresentations->addVersion((int) $product['id'], $validatedSpec);
    }

    /**
     * Rollback is never a destructive rewrite: this always appends a new version whose spec
     * copies the named earlier version's.
     *
     * @param array<string, mixed> $payload
     */
    private function executeRevertProductPresentation(array $payload): void
    {
        $slug = (string) ($payload['slug'] ?? '');
        $toVersion = (int) ($payload['to_version'] ?? 0);
        if ($slug === '' || $toVersion <= 0) {
            throw new DomainException('Reverting a product presentation needs a slug and a positive to_version.');
        }

        $product = $this->products->find($slug);
        if ($product === null) {
            throw new DomainException("No product is registered at slug: {$slug}");
        }

        $this->productPresentations->revertToVersion((int) $product['id'], $toVersion);
    }

    /**
     * The business agent's direct channel to report a technical limitation to an engineering
     * process, so the owner is never the one relaying diagnostic text between agents. Always
     * available -- never gated by research_enabled or publication_enabled, since reporting a
     * limitation is neither commercial research nor publication, and gating it would be exactly
     * the kind of silent, unreported capability gap this action exists to surface. Deduplicated
     * against any other still-open ticket describing the same limitation, so a limitation that
     * recurs every cycle produces one ticket to act on, not one per cycle.
     *
     * @param array<string, mixed> $payload
     */
    private function executeReportTechnicalLimitation(array $payload): void
    {
        $description = trim((string) ($payload['description'] ?? ''));
        if ($description === '') {
            throw new DomainException('Reporting a technical limitation needs a non-empty description.');
        }

        $evidence = isset($payload['evidence']) ? trim((string) $payload['evidence']) : null;
        $objectiveId = $payload['objective_id'] ?? null;
        if ($objectiveId !== null) {
            $objectiveId = (int) $objectiveId;
            if ($this->objectives->find($objectiveId) === null) {
                throw new DomainException("Objective {$objectiveId} does not exist.");
            }
        }

        // Issue #85 corrective action (#88): when the model names which commercial_funnel
        // figure this limitation is expected to move, the real value is captured right now,
        // never trusted from the payload -- so resolve_ticket can later check a real
        // before/after pair. metricValue() throws on an unknown name, surfaced as the usual
        // structural rejection rather than silently recording a bogus baseline.
        $expectedMetric = isset($payload['expected_metric']) ? (string) $payload['expected_metric'] : null;
        $baseline = $expectedMetric !== null ? $this->metrics->metricValue($expectedMetric) : null;

        $ticket = $this->engineeringTickets->report(
            $description,
            $evidence !== '' ? $evidence : null,
            $objectiveId,
            $expectedMetric,
            $baseline,
        );
        $this->activity->record(
            category: 'agent',
            summary: $ticket['created']
                ? "Reported a technical limitation (ticket #{$ticket['id']}): {$description}"
                : "Technical limitation already on file as open ticket #{$ticket['id']}: {$description}",
        );
    }

    /**
     * The model refines what to search for and, optionally, which single platform to restrict
     * it to; SocialListeningService itself resolves which accounts are actually active and
     * search-capable, enforces social_listening_enabled, and reserves each call's cost against
     * the operating budget -- none of that is something this payload can override.
     *
     * @param array<string, mixed> $payload
     */
    private function executeRunSocialListening(array $payload): void
    {
        $businessId = (int) ($payload['business_id'] ?? 0);
        $query = trim((string) ($payload['query'] ?? ''));
        if ($businessId <= 0 || $query === '') {
            throw new DomainException('Social listening needs a business_id and a non-empty query.');
        }
        if ($this->businesses->findById($businessId) === null) {
            throw new DomainException("Business {$businessId} does not exist.");
        }

        $objectiveId = $payload['objective_id'] ?? null;
        if ($objectiveId !== null) {
            $objectiveId = (int) $objectiveId;
            $objective = $this->objectives->find($objectiveId);
            if ($objective === null) {
                throw new DomainException("Objective {$objectiveId} does not exist.");
            }
            if ((int) $objective['business_id'] !== $businessId) {
                throw new DomainException("Objective {$objectiveId} belongs to a different business than {$businessId}.");
            }
        }

        $platformKey = isset($payload['platform_key']) ? (string) $payload['platform_key'] : null;
        $limit = isset($payload['limit']) ? max(1, min((int) $payload['limit'], 50)) : 20;

        $newCount = $this->socialListening->listen($businessId, $objectiveId, $query, $platformKey, $limit);
        $this->activity->record(category: 'agent', summary: "Social listening for \"{$query}\" found {$newCount} new discoverie(s).");
    }

    /**
     * Evaluating a discovery mirrors evaluate_opportunity's own evidence-gating in spirit: the
     * discovery's own captured post content (already on file, never re-fetched here) is the
     * evidence, and a discovery can only be evaluated once -- DiscoveryRepository::evaluate()
     * enforces status='new' at the database level, not as a judgment call made here.
     *
     * @param array<string, mixed> $payload
     */
    private function executeEvaluateDiscovery(array $payload): void
    {
        $discoveryId = (int) ($payload['discovery_id'] ?? 0);
        $commercialRelevance = (string) ($payload['commercial_relevance'] ?? '');
        $purchaseIntent = (string) ($payload['purchase_intent'] ?? '');
        $applicableRules = trim((string) ($payload['applicable_rules'] ?? ''));
        $potentialResponse = trim((string) ($payload['potential_response'] ?? ''));
        if ($discoveryId <= 0) {
            throw new DomainException('Evaluating a discovery needs a discovery_id.');
        }
        if ($this->discoveries->find($discoveryId) === null) {
            throw new DomainException("Discovery {$discoveryId} does not exist.");
        }

        $this->discoveries->evaluate($discoveryId, $commercialRelevance, $purchaseIntent, $applicableRules, $potentialResponse);
        $this->activity->record(category: 'agent', summary: "Evaluated discovery #{$discoveryId}: relevance={$commercialRelevance}, intent={$purchaseIntent}.");
    }

    /**
     * What the agent has learned about a community's own participation requirements, so a
     * later respond_to_discovery/publish_social_content action can check it automatically
     * rather than trusting the model's momentary judgment every time. Upsert: recording
     * intelligence about a community already on file merges into it, never duplicates it.
     *
     * @param array<string, mixed> $payload
     */
    private function executeRecordCommunityIntelligence(array $payload): void
    {
        $platformKey = trim((string) ($payload['platform_key'] ?? ''));
        $communityKey = trim((string) ($payload['community_key'] ?? ''));
        if ($platformKey === '' || $communityKey === '') {
            throw new DomainException('Community intelligence needs a platform_key and a community_key.');
        }

        $businessId = isset($payload['business_id']) ? (int) $payload['business_id'] : null;
        if ($businessId !== null && $this->businesses->findById($businessId) === null) {
            throw new DomainException("Business {$businessId} does not exist.");
        }

        $relevantSubjects = is_array($payload['relevant_subjects'] ?? null) ? array_map('strval', $payload['relevant_subjects']) : [];

        $communityId = $this->communities->upsert(
            $platformKey,
            $communityKey,
            $businessId,
            isset($payload['purpose']) ? (string) $payload['purpose'] : null,
            isset($payload['audience']) ? (string) $payload['audience'] : null,
            isset($payload['rules']) ? (string) $payload['rules'] : null,
            isset($payload['commercial_participation_restrictions']) ? (string) $payload['commercial_participation_restrictions'] : null,
            isset($payload['designated_promotional_opportunities']) ? (string) $payload['designated_promotional_opportunities'] : null,
            $relevantSubjects,
        );
        $this->activity->record(category: 'agent', summary: "Recorded community intelligence for {$platformKey}:{$communityKey} (community #{$communityId}).");
    }

    /**
     * Generates one fresh, opaque attribution token and the exact URL to embed in a future
     * publish_social_content/respond_to_discovery body -- never a return value within this
     * same call (no action here has one), but visible in the next reasoning cycle's
     * 'acquisition.referral_links' context, exactly like research_market's findings surface
     * through research_evidence rather than directly back to the call that found them.
     *
     * @param array<string, mixed> $payload
     */
    private function executeCreateReferralLink(array $payload): void
    {
        $businessId = (int) ($payload['business_id'] ?? 0);
        $targetPath = trim((string) ($payload['target_path'] ?? ''));
        if ($businessId <= 0 || $targetPath === '') {
            throw new DomainException('create_referral_link needs a business_id and a non-empty target_path.');
        }
        if ($this->businesses->findById($businessId) === null) {
            throw new DomainException("Business {$businessId} does not exist.");
        }

        $campaignId = isset($payload['campaign_id']) ? (int) $payload['campaign_id'] : null;
        $discoveryId = isset($payload['discovery_id']) ? (int) $payload['discovery_id'] : null;

        $referral = $this->referrals->create($businessId, $campaignId, $discoveryId, null, $targetPath);
        $this->activity->record(category: 'agent', summary: "Created referral link #{$referral['id']}: {$referral['url']}");
    }

    /** @param array<string, mixed> $payload */
    private function executeCreateCampaign(array $payload): void
    {
        $businessId = (int) ($payload['business_id'] ?? 0);
        $objectiveId = (int) ($payload['objective_id'] ?? 0);
        $name = trim((string) ($payload['name'] ?? ''));
        $acquisitionHypothesis = trim((string) ($payload['acquisition_hypothesis'] ?? ''));
        $channels = is_array($payload['channels'] ?? null) ? array_map('strval', $payload['channels']) : [];
        if ($businessId <= 0 || $objectiveId <= 0 || $name === '' || $acquisitionHypothesis === '' || $channels === []) {
            throw new DomainException('A campaign needs a business_id, an objective_id, a name, an acquisition_hypothesis and at least one channel.');
        }
        if ($this->businesses->findById($businessId) === null) {
            throw new DomainException("Business {$businessId} does not exist.");
        }
        $objective = $this->objectives->find($objectiveId);
        if ($objective === null) {
            throw new DomainException("Objective {$objectiveId} does not exist.");
        }
        if ((int) $objective['business_id'] !== $businessId) {
            throw new DomainException("Objective {$objectiveId} belongs to a different business than {$businessId}.");
        }

        $productId = isset($payload['product_id']) ? (int) $payload['product_id'] : null;
        $resourceAllocationCents = max(0, (int) ($payload['resource_allocation_cents'] ?? 0));

        $campaignId = $this->campaigns->create(
            $businessId,
            $objectiveId,
            $productId,
            $name,
            $acquisitionHypothesis,
            isset($payload['audience']) ? (string) $payload['audience'] : null,
            $channels,
            isset($payload['content_strategy']) ? (string) $payload['content_strategy'] : null,
            is_array($payload['schedule'] ?? null) ? $payload['schedule'] : [],
            $resourceAllocationCents,
            isset($payload['success_criteria']) ? (string) $payload['success_criteria'] : null,
        );

        $accountIds = is_array($payload['social_account_ids'] ?? null) ? array_map('intval', $payload['social_account_ids']) : [];
        foreach ($accountIds as $accountId) {
            $this->campaigns->linkAccount($campaignId, $accountId);
        }

        $this->activity->record(category: 'agent', summary: "Created campaign #{$campaignId}: {$name}.");
    }

    /** @param array<string, mixed> $payload */
    private function executeUpdateCampaignStrategy(array $payload): void
    {
        $campaignId = (int) ($payload['campaign_id'] ?? 0);
        if ($campaignId <= 0 || $this->campaigns->find($campaignId) === null) {
            throw new DomainException('update_campaign_strategy needs an existing campaign_id.');
        }

        $this->campaigns->updateStrategy(
            $campaignId,
            isset($payload['content_strategy']) ? (string) $payload['content_strategy'] : null,
            isset($payload['acquisition_hypothesis']) ? (string) $payload['acquisition_hypothesis'] : null,
            isset($payload['audience']) ? (string) $payload['audience'] : null,
        );
        $this->activity->record(category: 'agent', summary: "Updated strategy for campaign #{$campaignId}.");
    }

    /** @param array<string, mixed> $payload */
    private function executeActivateCampaign(array $payload): void
    {
        $campaignId = $this->requireCampaignId($payload);
        $this->campaigns->activate($campaignId);
        $this->activity->record(category: 'agent', summary: "Activated campaign #{$campaignId}.");
    }

    /** @param array<string, mixed> $payload */
    private function executePauseCampaign(array $payload): void
    {
        $campaignId = $this->requireCampaignId($payload);
        $this->campaigns->pause($campaignId);
        $this->activity->record(category: 'agent', summary: "Paused campaign #{$campaignId}.");
    }

    /** @param array<string, mixed> $payload */
    private function executeTerminateCampaign(array $payload): void
    {
        $campaignId = $this->requireCampaignId($payload);
        $this->campaigns->terminate($campaignId);
        $this->activity->record(category: 'agent', summary: "Terminated campaign #{$campaignId}.");
    }

    /** @param array<string, mixed> $payload */
    private function executeEvaluateCampaign(array $payload): void
    {
        $campaignId = $this->requireCampaignId($payload);
        $decision = (string) ($payload['decision'] ?? '');
        $narrative = trim((string) ($payload['narrative'] ?? ''));
        $metrics = is_array($payload['metrics'] ?? null) ? $payload['metrics'] : [];
        if (!in_array($decision, self::CAMPAIGN_EVALUATION_DECISIONS, true) || $narrative === '' || !is_numeric($payload['primary_metric_value'] ?? null)) {
            throw new DomainException('evaluate_campaign needs a campaign_id, a non-empty narrative, a continue/adjust/expand/terminate decision and a numeric primary_metric_value.');
        }
        $primaryMetricValue = (float) $payload['primary_metric_value'];

        $this->campaigns->recordEvaluation($campaignId, $metrics, $narrative, $decision, $primaryMetricValue);
        if ($decision === 'terminate') {
            $this->campaigns->terminate($campaignId);
        }
        $this->activity->record(category: 'agent', summary: "Evaluated campaign #{$campaignId}: {$decision}. {$narrative}");
    }

    /**
     * An original, non-promotional-spam post -- the model drafts grounded content; this
     * executor resolves which authorized account actually sends it and PublicationService
     * enforces every structural check (activation control, account status, platform
     * capability) before anything is queued. dedup_key defaults to a hash of the body itself,
     * so identical content can never be queued twice from the same account.
     *
     * @param array<string, mixed> $payload
     */
    private function executePublishSocialContent(array $payload): void
    {
        $businessId = (int) ($payload['business_id'] ?? 0);
        $socialAccountId = (int) ($payload['social_account_id'] ?? 0);
        $body = trim((string) ($payload['body'] ?? ''));
        if ($businessId <= 0 || $socialAccountId <= 0 || $body === '') {
            throw new DomainException('publish_social_content needs a business_id, a social_account_id and a non-empty body.');
        }
        $campaignId = isset($payload['campaign_id']) ? (int) $payload['campaign_id'] : null;
        $dedupKey = isset($payload['dedup_key']) ? trim((string) $payload['dedup_key']) : hash('sha256', $body);

        $publicationId = $this->publications->queueOriginalPost($businessId, $campaignId, $socialAccountId, $body, $dedupKey);
        $this->activity->record(category: 'agent', summary: "Queued social post #{$publicationId} for account #{$socialAccountId}.");
    }

    /**
     * The only path by which this engine may ever address someone who has not already reached
     * out: a reply to an already-public, already-evaluated discovery. PublicationService
     * enforces that the discovery was actually evaluated, is not already responded to, and its
     * community (if known) is not marked 'avoid' -- none of that depends on the model's own
     * rationale.
     *
     * @param array<string, mixed> $payload
     */
    private function executeRespondToDiscovery(array $payload): void
    {
        $businessId = (int) ($payload['business_id'] ?? 0);
        $discoveryId = (int) ($payload['discovery_id'] ?? 0);
        $socialAccountId = (int) ($payload['social_account_id'] ?? 0);
        $body = trim((string) ($payload['body'] ?? ''));
        if ($businessId <= 0 || $discoveryId <= 0 || $socialAccountId <= 0 || $body === '') {
            throw new DomainException('respond_to_discovery needs a business_id, a discovery_id, a social_account_id and a non-empty body.');
        }
        $campaignId = isset($payload['campaign_id']) ? (int) $payload['campaign_id'] : null;

        $publicationId = $this->publications->queueReply($businessId, $campaignId, $discoveryId, $socialAccountId, $body);
        $this->activity->record(category: 'agent', summary: "Queued a reply (publication #{$publicationId}) to discovery #{$discoveryId}.");
    }

    /**
     * The only action that moves money between every other functional area at once, exercised
     * solely by BusinessStrategyReasoningHandler. FunctionalAreaRepository::reallocate() itself
     * enforces that all six known keys are present and sum to exactly 100.
     *
     * @param array<string, mixed> $payload
     */
    private function executeReallocateResources(array $payload): void
    {
        $percentages = is_array($payload['percentages'] ?? null) ? $payload['percentages'] : [];
        $rationale = trim((string) ($payload['rationale'] ?? ''));

        $this->functionalAreas->reallocate(array_map('floatval', $percentages), $rationale);
        $this->activity->record(
            category: 'agent',
            summary: 'Reallocated functional area resources: ' . $rationale,
            level: 'info',
            requiresOwnerAttention: true,
        );
    }

    private function executeTriageDiscovery(array $payload): void
    {
        $discoveryId = (int) ($payload['discovery_id'] ?? 0);
        $verdict = (string) ($payload['verdict'] ?? '');
        if ($discoveryId <= 0) {
            throw new DomainException('triage_discovery needs a discovery_id.');
        }

        $this->discoveries->triage($discoveryId, $verdict);
    }

    private const SANDBOX_JOB_TYPES = ['read_file', 'apply_patch', 'run_tests'];
    private const DEPLOY_JOB_TYPES = ['open_pr', 'check_pr_status', 'merge', 'deploy', 'rollback'];

    /**
     * Queues one job on the engineering registry's sandbox queue and records which one is now
     * outstanding for this ticket -- this method never waits for it, and never executes
     * anything itself; the sandbox worker, on a different machine, is the only thing that
     * does.
     *
     * @param array<string, mixed> $payload
     */
    private function executeSubmitSandboxJob(array $payload): void
    {
        $ticketId = (int) ($payload['ticket_id'] ?? 0);
        $jobType = (string) ($payload['job_type'] ?? '');
        $jobPayload = is_array($payload['payload'] ?? null) ? $payload['payload'] : [];

        if ($ticketId <= 0 || $this->engineeringTickets->find($ticketId) === null) {
            throw new DomainException('submit_sandbox_job needs an existing ticket_id.');
        }
        if (!in_array($jobType, self::SANDBOX_JOB_TYPES, true)) {
            throw new DomainException('submit_sandbox_job needs job_type to be one of: ' . implode(', ', self::SANDBOX_JOB_TYPES));
        }

        $jobId = $this->engineeringRegistry->submitSandboxJob($jobType, $jobPayload);
        $this->engineeringTickets->recordSandboxJob($ticketId, $jobId, "sandbox:{$jobType}");
        $this->activity->record(
            category: 'agent',
            summary: "Submitted a {$jobType} job (#{$jobId}) to the engineering sandbox for ticket #{$ticketId}.",
        );
    }

    /** @param array<string, mixed> $payload */
    private function executeSubmitDeployJob(array $payload): void
    {
        $ticketId = (int) ($payload['ticket_id'] ?? 0);
        $jobType = (string) ($payload['job_type'] ?? '');
        $jobPayload = is_array($payload['payload'] ?? null) ? $payload['payload'] : [];

        if ($ticketId <= 0 || $this->engineeringTickets->find($ticketId) === null) {
            throw new DomainException('submit_deploy_job needs an existing ticket_id.');
        }
        if (!in_array($jobType, self::DEPLOY_JOB_TYPES, true)) {
            throw new DomainException('submit_deploy_job needs job_type to be one of: ' . implode(', ', self::DEPLOY_JOB_TYPES));
        }

        $jobId = $this->engineeringRegistry->submitDeployJob($jobType, $jobPayload);
        $prNumber = $jobType === 'open_pr' ? null : $this->engineeringTickets->find($ticketId)['pr_number'] ?? null;
        $this->engineeringTickets->recordDeployJob($ticketId, $jobId, "deploy:{$jobType}", $prNumber !== null ? (int) $prNumber : null);
        $this->activity->record(
            category: 'agent',
            summary: "Submitted a {$jobType} job (#{$jobId}) to the engineering deployer for ticket #{$ticketId}.",
        );
    }

    /** @param array<string, mixed> $payload */
    private function executeResolveTicket(array $payload): void
    {
        $ticketId = (int) ($payload['ticket_id'] ?? 0);
        $resolutionSummary = trim((string) ($payload['resolution_summary'] ?? ''));

        if ($ticketId <= 0 || $this->engineeringTickets->find($ticketId) === null) {
            throw new DomainException('resolve_ticket needs an existing ticket_id.');
        }
        if ($resolutionSummary === '') {
            throw new DomainException('resolve_ticket needs a non-empty resolution_summary.');
        }

        // Issue #85 corrective action (#88): re-measured right now, the same way the baseline
        // was captured at report time -- never trusted from $resolutionSummary's free text.
        $ticket = $this->engineeringTickets->find($ticketId);
        $verifiedValue = $ticket['expected_metric_name'] !== null
            ? $this->metrics->metricValue($ticket['expected_metric_name'])
            : null;

        $this->engineeringTickets->resolve($ticketId, $resolutionSummary, $verifiedValue);

        $outcomeNote = $verifiedValue === null
            ? ''
            : ($verifiedValue > (float) $ticket['baseline_metric_value']
                ? " Verified effective: {$ticket['expected_metric_name']} moved from {$ticket['baseline_metric_value']} to {$verifiedValue}."
                : " Not yet verified effective: {$ticket['expected_metric_name']} is still {$verifiedValue}, no better than the {$ticket['baseline_metric_value']} recorded when reported.");
        $this->activity->record(
            category: 'agent',
            summary: "Resolved engineering ticket #{$ticketId}: {$resolutionSummary}{$outcomeNote}",
            requiresOwnerAttention: true,
        );
    }

    private function requireCampaignId(array $payload): int
    {
        $campaignId = (int) ($payload['campaign_id'] ?? 0);
        if ($campaignId <= 0 || $this->campaigns->find($campaignId) === null) {
            throw new DomainException('This action needs an existing campaign_id.');
        }

        return $campaignId;
    }
}
