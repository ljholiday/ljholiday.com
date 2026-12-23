<?php

declare(strict_types=1);

/**
 * Exercises the declarative site/presentation architecture: SitePresentationValidator's closed
 * grammar, SiteRepository/SitePageRepository's version history and permanent-site protections,
 * SitePresentationRenderer's escaping, image-cost accounting across every AiProvider, the
 * WebsiteInspector/WebsiteInspectionService pair against a loopback PageSpeed Insights fixture,
 * the full agent-driven action flow for the six new action types, and routing for an
 * agent-created site. No network access, no real AI or Google credential.
 */

$fixtureDir = sys_get_temp_dir() . '/ljholiday-site-ai-' . bin2hex(random_bytes(8));
mkdir($fixtureDir);
$pagespeedFixtureDir = sys_get_temp_dir() . '/ljholiday-site-pagespeed-' . bin2hex(random_bytes(8));
mkdir($pagespeedFixtureDir);

$findPort = static function (): int {
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket !== false) {
            $name = stream_socket_get_name($socket, false);
            fclose($socket);

            return (int) substr($name, strrpos($name, ':') + 1);
        }
    }
    fwrite(STDERR, "Could not find a free loopback port.\n");
    exit(1);
};
$waitForPort = static function (int $port): void {
    $deadline = microtime(true) + 5;
    while (microtime(true) < $deadline && !@fsockopen('127.0.0.1', $port)) {
        usleep(50_000);
    }
};

$port = $findPort();
$fixtureProcess = proc_open(
    ['php', '-S', "127.0.0.1:{$port}", '-t', __DIR__ . '/fixtures', __DIR__ . '/fixtures/anthropic-server.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    null,
    ['LJHOLIDAY_FIXTURE_DIR' => $fixtureDir],
);
if (!is_resource($fixtureProcess)) {
    fwrite(STDERR, "Could not start the Anthropic fixture server.\n");
    exit(1);
}
$waitForPort($port);

$pagespeedPort = $findPort();
$pagespeedFixtureProcess = proc_open(
    ['php', '-S', "127.0.0.1:{$pagespeedPort}", '-t', __DIR__ . '/fixtures', __DIR__ . '/fixtures/pagespeed-server.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pagespeedPipes,
    null,
    ['LJHOLIDAY_FIXTURE_DIR' => $pagespeedFixtureDir],
);
if (!is_resource($pagespeedFixtureProcess)) {
    fwrite(STDERR, "Could not start the PageSpeed fixture server.\n");
    exit(1);
}
$waitForPort($pagespeedPort);

$_ENV['AI_API_KEY'] = 'sk-ant-fixture';
$_ENV['AI_API_BASE'] = "http://127.0.0.1:{$port}";
$_ENV['AI_MODEL'] = 'claude-test-fixture';
$_ENV['AI_INPUT_PRICE_CENTS_PER_1K'] = '1';
$_ENV['AI_OUTPUT_PRICE_CENTS_PER_1K'] = '2';
$_ENV['PAGESPEED_API_KEY'] = '';
$_ENV['PAGESPEED_API_BASE'] = "http://127.0.0.1:{$pagespeedPort}";

use LjHoliday\App\Agent\AgentActionExecutor;
use LjHoliday\App\Agent\AgentProposalRepository;
use LjHoliday\App\Agent\AgentService;
use LjHoliday\App\Agent\AnthropicProvider;
use LjHoliday\App\Agent\Artifacts\ArtifactGeneratorRegistry;
use LjHoliday\App\Agent\ModelPricing;
use LjHoliday\App\Agent\ModelRouter;
use LjHoliday\App\Agent\ModelTier;
use LjHoliday\App\Agent\OllamaProvider;
use LjHoliday\App\Agent\OpenAiProvider;
use LjHoliday\App\Agent\SitePresentationRenderer;
use LjHoliday\App\Agent\SitePresentationSchema;
use LjHoliday\App\Agent\SitePresentationValidator;
use LjHoliday\App\Agent\WebsiteInspectionService;
use LjHoliday\App\Agent\WebsiteInspector;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\App\Business\SitePageRepository;
use LjHoliday\App\Business\SiteRepository;
use LjHoliday\App\Business\WebsiteInspectionRepository;
use LjHoliday\Framework\Http\Request;

$app = require dirname(__DIR__) . '/bootstrap/app.php';
require __DIR__ . '/support.php';
refuseInProduction($app);
$pdo = $app->container()->get(PDO::class);
acquireSharedTestLock($pdo);

$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        $failures[] = $message;
    }
};

$settings = $app->container()->get(OperationalSettings::class);
$originalResearchEnabled = $settings->get('research_enabled', 'false');
$originalPublicationEnabled = $settings->get('publication_enabled', 'false');
$originalDailyBudget = $settings->get('ai_daily_budget_cents', '0');
$originalTotalCapital = $settings->get('total_operating_capital_cents', '0');

$sites = $app->container()->get(SiteRepository::class);
$sitePages = $app->container()->get(SitePageRepository::class);
$validator = $app->container()->get(SitePresentationValidator::class);
$renderer = $app->container()->get(SitePresentationRenderer::class);
$products = $app->container()->get(ProductRepository::class);
$proposals = $app->container()->get(AgentProposalRepository::class);
$inspections = $app->container()->get(WebsiteInspectionRepository::class);

$respond = static function (array $response, int $status = 200) use ($fixtureDir): void {
    file_put_contents($fixtureDir . '/response.json', json_encode($response, JSON_THROW_ON_ERROR));
    file_put_contents($fixtureDir . '/status.txt', (string) $status);
};
$anthropicResponse = static function (array $proposal, int $inputTokens = 100, int $outputTokens = 50): array {
    return [
        'model' => 'claude-test-fixture',
        'content' => [['type' => 'text', 'text' => json_encode($proposal, JSON_THROW_ON_ERROR)]],
        'usage' => ['input_tokens' => $inputTokens, 'output_tokens' => $outputTokens],
        'stop_reason' => 'end_turn',
    ];
};
$respondPagespeed = static function (array $response, int $status = 200) use ($pagespeedFixtureDir): void {
    file_put_contents($pagespeedFixtureDir . '/response.json', json_encode($response, JSON_THROW_ON_ERROR));
    file_put_contents($pagespeedFixtureDir . '/status.txt', (string) $status);
};
$pagespeedFixtureResponse = static function (bool $withScreenshot = true): array {
    $audits = [
        'first-contentful-paint' => ['score' => 0.4, 'title' => 'First Contentful Paint is slow'],
        'color-contrast' => ['score' => 1.0, 'title' => 'Color contrast is fine'],
    ];
    if ($withScreenshot) {
        $audits['final-screenshot'] = ['details' => ['data' => 'data:image/jpeg;base64,' . base64_encode('fixture-image-bytes')]];
    }

    return [
        'lighthouseResult' => [
            'categories' => [
                'performance' => ['score' => 0.55],
                'accessibility' => ['score' => 0.95],
                'seo' => ['score' => 0.88],
                'best-practices' => ['score' => 0.92],
            ],
            'audits' => $audits,
        ],
    ];
};

$siteSlug = 'test-phase10-site';
$productSlug = 'test-phase10-product';

$cleanup = static function () use (
    $pdo, $siteSlug, $productSlug, $fixtureDir, $pagespeedFixtureDir, $fixtureProcess, $pagespeedFixtureProcess,
    $settings, $originalResearchEnabled, $originalPublicationEnabled, $originalDailyBudget, $originalTotalCapital,
): void {
    foreach ([$siteSlug, SiteRepository::PERMANENT_SLUG] as $slug) {
        $siteId = $pdo->prepare('SELECT id FROM sites WHERE slug = ?');
        $siteId->execute([$slug]);
        $id = $siteId->fetchColumn();
        if ($id !== false) {
            $pdo->prepare('DELETE FROM site_page_versions WHERE site_page_id IN (SELECT id FROM site_pages WHERE site_id = ?)')->execute([$id]);
            $pdo->prepare('DELETE FROM site_pages WHERE site_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM sites WHERE id = ?')->execute([$id]);
        }
    }
    $pdo->prepare("DELETE FROM website_inspections WHERE url LIKE 'http://127.0.0.1%'")->execute();
    $pdo->prepare('DELETE FROM agent_proposals WHERE task_type IN (?, ?)')->execute(['test.site.respond', 'inspect_website']);

    $productId = $pdo->prepare('SELECT id FROM products WHERE slug = ?');
    $productId->execute([$productSlug]);
    $id = $productId->fetchColumn();
    if ($id !== false) {
        $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$id]);
    }

    $settings->set('research_enabled', (string) $originalResearchEnabled);
    $settings->set('publication_enabled', (string) $originalPublicationEnabled);
    $settings->set('ai_daily_budget_cents', (string) $originalDailyBudget);
    $settings->set('total_operating_capital_cents', (string) $originalTotalCapital);

    foreach ([$fixtureProcess, $pagespeedFixtureProcess] as $process) {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }
    foreach ([$fixtureDir, $pagespeedFixtureDir] as $dir) {
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
};

try {
    $settings->set('research_enabled', 'true');
    $settings->set('publication_enabled', 'true');
    $settings->set('ai_daily_budget_cents', '100000');
    $settings->set('total_operating_capital_cents', '1000000');

    $productId = $products->create($productSlug, 'Test Phase 10 Product', 'digital', ['amount_cents' => 1900, 'currency' => 'usd']);
    $products->publish($productSlug);

    // --- 1. SitePresentationValidator: closed grammar, never arbitrary structure ---
    $validSpec = $validator->validatePageSpec([
        'theme_key' => 'modern',
        'nav' => [['label' => 'Home', 'href' => '/' . $siteSlug]],
        'sections' => [
            ['type' => 'hero', 'headline' => 'Welcome', 'subcopy' => 'A real headline.'],
            ['type' => 'feature_grid', 'heading' => 'Features', 'items' => [['title' => 'Fast', 'body' => 'Really fast.']]],
            ['type' => 'product_list', 'heading' => 'Shop', 'note' => ''],
            ['type' => 'cta', 'text' => 'Learn more', 'href' => '/' . $siteSlug . '/about'],
        ],
    ]);
    $check($validSpec['theme_key'] === 'modern' && count($validSpec['sections']) === 4, 'a well-formed page spec validates and normalizes cleanly');

    $rejectedUnknownTheme = false;
    try {
        $validator->validatePageSpec(['theme_key' => 'neon', 'nav' => [], 'sections' => [['type' => 'hero', 'headline' => 'x', 'subcopy' => '']]]);
    } catch (DomainException) {
        $rejectedUnknownTheme = true;
    }
    $check($rejectedUnknownTheme, 'an unregistered theme_key is refused');

    $rejectedUnknownSection = false;
    try {
        $validator->validatePageSpec(['theme_key' => 'minimal', 'nav' => [], 'sections' => [['type' => 'testimonial', 'quote' => 'Amazing!', 'author' => 'A Customer']]]);
    } catch (DomainException) {
        $rejectedUnknownSection = true;
    }
    $check($rejectedUnknownSection, 'a testimonial-shaped section is refused: no such section type exists in the closed grammar, so one can never be fabricated');
    $check(!in_array('testimonial', SitePresentationSchema::SECTION_TYPES, true), 'testimonial is not, and never was, a registered section type');

    $rejectedExternalHref = false;
    try {
        $validator->validatePageSpec(['theme_key' => 'minimal', 'nav' => [['label' => 'Elsewhere', 'href' => 'https://evil.example/phish']], 'sections' => [['type' => 'hero', 'headline' => 'x', 'subcopy' => '']]]);
    } catch (DomainException) {
        $rejectedExternalHref = true;
    }
    $check($rejectedExternalHref, 'an external href in nav is refused -- internal paths only');

    $rejectedTooManySections = false;
    try {
        $validator->validatePageSpec([
            'theme_key' => 'minimal',
            'nav' => [],
            'sections' => array_fill(0, SitePresentationSchema::MAX_SECTIONS_PER_PAGE + 1, ['type' => 'text_block', 'body' => 'x']),
        ]);
    } catch (DomainException) {
        $rejectedTooManySections = true;
    }
    $check($rejectedTooManySections, 'a page over the maximum section count is refused');

    $skinSpec = $validator->validateSkinSpec(['theme_key' => 'bold', 'headline' => 'New headline', 'subcopy' => null]);
    $check($skinSpec['kind'] === 'presentation_skin' && $skinSpec['headline'] === 'New headline' && $skinSpec['subcopy'] === null, 'a skin spec validates with an optional field left unset');

    $rejectedOversizedHeadline = false;
    try {
        $validator->validateSkinSpec(['theme_key' => 'minimal', 'headline' => str_repeat('x', SitePresentationSchema::MAX_HEADLINE_CHARS + 1)]);
    } catch (DomainException) {
        $rejectedOversizedHeadline = true;
    }
    $check($rejectedOversizedHeadline, 'an oversized skin headline is refused');

    // --- 2. Reserved slug collision: a product and a site can never share one slug ---
    $rejectedSiteOverProduct = false;
    try {
        $sites->create($productSlug, 'Should not be allowed', 'minimal', []);
    } catch (DomainException) {
        $rejectedSiteOverProduct = true;
    }
    $check($rejectedSiteOverProduct, 'a site cannot be created at a slug a product already holds');

    $rejectedProductOverSite = false;
    $sites->create($siteSlug, 'Test Phase 10 Site', 'minimal', []);
    try {
        $products->create($siteSlug, 'Should not be allowed', 'page', []);
    } catch (DomainException) {
        $rejectedProductOverSite = true;
    }
    $check($rejectedProductOverSite, 'a product cannot be created at a slug a site already holds');
    $pdo->prepare('DELETE FROM sites WHERE slug = ?')->execute([$siteSlug]);

    // --- 3. SiteRepository: lifecycle and the permanent site's protections ---
    $siteId = $sites->create($siteSlug, 'Test Phase 10 Site', 'editorial', [['label' => 'Home', 'href' => '/' . $siteSlug]]);
    $found = $sites->find($siteSlug);
    $check($found !== null && $found['status'] === 'draft' && $found['theme_key'] === 'editorial', 'a new site starts in draft, with its chosen theme');

    $sites->publish($siteSlug);
    $check($sites->find($siteSlug)['status'] === 'published', 'publish moves a draft site to published');

    $permanent = $sites->findOrCreatePermanentWebsiteSite();
    $check($permanent['is_permanent'] === 1 && $permanent['status'] === 'published', 'the permanent website site is always published and flagged as permanent');
    $again = $sites->findOrCreatePermanentWebsiteSite();
    $check($again['id'] === $permanent['id'], 'finding the permanent site a second time is idempotent, not a duplicate row');

    $refusedPermanentRetire = false;
    try {
        $sites->retire(SiteRepository::PERMANENT_SLUG);
    } catch (DomainException) {
        $refusedPermanentRetire = true;
    }
    $check($refusedPermanentRetire, 'the permanent website site can never be retired');

    // --- 4. SitePageRepository: insert-only version history and non-destructive rollback ---
    $pageId = $sitePages->addVersion($siteId, 'index', ['theme_key' => 'editorial', 'nav' => [], 'sections' => [['type' => 'text_block', 'heading' => '', 'body' => 'Version one.']]], SitePresentationSchema::MAX_PAGES_PER_SITE);
    $sitePages->addVersion($siteId, 'index', ['theme_key' => 'editorial', 'nav' => [], 'sections' => [['type' => 'text_block', 'heading' => '', 'body' => 'Version two.']]], SitePresentationSchema::MAX_PAGES_PER_SITE);
    $current = $sitePages->currentVersion($pageId);
    $check($current['version_number'] === 2 && $current['spec']['sections'][0]['body'] === 'Version two.', 'the current version is the highest version_number, with its real content');

    $sitePages->revertToVersion($siteId, 'index', 1);
    $afterRevert = $sitePages->currentVersion($pageId);
    $check($afterRevert['version_number'] === 3 && $afterRevert['spec']['sections'][0]['body'] === 'Version one.', 'reverting appends a new version copying the target version\'s content, never rewriting history');
    $check(count($sitePages->listVersions($pageId)) === 3, 'every version -- including the one reverted from -- stays on file');

    // --- 5. SitePresentationRenderer: real live data, and HTML is actually escaped ---
    $hostileSpec = $validator->validatePageSpec([
        'theme_key' => 'minimal',
        'nav' => [],
        'sections' => [
            ['type' => 'feature_grid', 'heading' => '<script>alert(1)</script>', 'items' => [['title' => 'ok', 'body' => 'fine']]],
            ['type' => 'product_list', 'heading' => 'Shop', 'note' => ''],
        ],
    ]);
    $html = $renderer->renderSections($hostileSpec['sections']);
    $check(!str_contains($html, '<script>alert(1)</script>'), 'agent-supplied text is HTML-escaped, never rendered as raw markup');
    $check(str_contains($html, '&lt;script&gt;'), 'the escaped form is present instead');
    $check(str_contains($html, 'Test Phase 10 Product') && str_contains($html, '/' . $productSlug), 'product_list renders the real, currently published product, queried live');

    // --- 6. Image-cost accounting: every provider reserves more for a call that attaches an image ---
    $pricingConfig = [
        'api_key' => 'fixture', 'base_url' => 'http://127.0.0.1:1', 'model' => 'fixture-model',
        'max_tokens' => 1000, 'timeout_seconds' => 5, 'image_tokens_per_image' => 1500,
        'input_price_per_million' => 5.0, 'cached_input_price_per_million' => null, 'output_price_per_million' => 30.0,
    ];
    $fakeImage = 'data:image/jpeg;base64,' . base64_encode('fixture-image-bytes');
    $openAi = new OpenAiProvider($pricingConfig, $app->container()->get(ArtifactGeneratorRegistry::class));
    $withoutImage = $openAi->estimateMaxCostCents('Take an action.', []);
    $withImage = $openAi->estimateMaxCostCents('Take an action.', [], [$fakeImage]);
    $check($withImage > $withoutImage, 'OpenAiProvider reserves strictly more when an image is attached');

    $anthropicProvider = new AnthropicProvider($pricingConfig, $app->container()->get(ArtifactGeneratorRegistry::class));
    $check($anthropicProvider->estimateMaxCostCents('Take an action.', [], [$fakeImage]) > $anthropicProvider->estimateMaxCostCents('Take an action.', []), 'AnthropicProvider reserves strictly more when an image is attached');

    $ollamaConfig = $pricingConfig;
    unset($ollamaConfig['api_key'], $ollamaConfig['timeout_seconds']);
    $ollamaConfig['base_url'] = 'http://127.0.0.1:1';
    $ollamaConfig['timeout_seconds'] = 5;
    $ollamaProvider = new OllamaProvider($ollamaConfig, $app->container()->get(ArtifactGeneratorRegistry::class));
    $check($ollamaProvider->estimateMaxCostCents('Take an action.', [], [$fakeImage]) > $ollamaProvider->estimateMaxCostCents('Take an action.', []), 'OllamaProvider reserves strictly more when an image is attached');

    // --- 7. The real request Anthropic receives actually carries the image, in its own shape ---
    $realAnthropic = new AnthropicProvider([
        'api_key' => 'sk-ant-fixture', 'base_url' => "http://127.0.0.1:{$port}", 'model' => 'claude-test-fixture',
        'max_tokens' => 1000, 'image_tokens_per_image' => 1500,
        'input_price_per_million' => 10.0, 'cached_input_price_per_million' => null, 'output_price_per_million' => 20.0,
    ], $app->container()->get(ArtifactGeneratorRegistry::class));
    $respond($anthropicResponse(['action_type' => 'note', 'action_payload' => ['summary' => 'Saw the image.'], 'rationale' => 'n/a']));
    $realAnthropic->propose('test.site.respond', 'Look at this.', [], [$fakeImage]);
    $sentRequest = json_decode((string) file_get_contents($fixtureDir . '/request.json'), true);
    $userContent = $sentRequest['messages'][0]['content'];
    $check(is_array($userContent) && count($userContent) === 2 && $userContent[1]['type'] === 'image' && $userContent[1]['source']['data'] === base64_encode('fixture-image-bytes'), 'the actual request sent carries the image as a real base64 content block, correctly decoded from the data: URI');

    // --- 8. WebsiteInspector + WebsiteInspectionService against the PageSpeed fixture ---
    $inspectionService = $app->container()->get(WebsiteInspectionService::class);

    $settings->set('research_enabled', 'false');
    $refusedInspection = false;
    try {
        $inspectionService->inspect('http://127.0.0.1:' . $pagespeedPort . '/some-page', 'self', null);
    } catch (DomainException) {
        $refusedInspection = true;
    }
    $check($refusedInspection, 'inspect_website is refused while research_enabled is false, the same discipline research_market already uses');
    $settings->set('research_enabled', 'true');

    $respondPagespeed($pagespeedFixtureResponse(withScreenshot: true));
    $result = $inspectionService->inspect('http://127.0.0.1:' . $pagespeedPort . '/some-page', 'self', null);
    $check($result['status'] === 'fetched' && $result['scores']['performance'] === 55 && $result['screenshot_data_uri'] !== null, 'a successful inspection captures real scores and a real screenshot');
    $check(in_array('First Contentful Paint is slow', $result['issues'], true) && !in_array('Color contrast is fine', $result['issues'], true), 'issues are only audits Lighthouse actually scored as failing, not a passing one');

    $unreviewed = $inspections->recentUnreviewed(5);
    $check($unreviewed !== [] && $unreviewed[0]['screenshot_data_uri'] !== null, 'the inspection is persisted, unreviewed, with its screenshot intact');
    $inspections->markReviewed((int) $unreviewed[0]['id']);
    $check($inspections->recentUnreviewed(5) === [] || (int) $inspections->recentUnreviewed(5)[0]['id'] !== (int) $unreviewed[0]['id'], 'once marked reviewed, the same inspection is never surfaced again');

    $respondPagespeed(['error' => ['message' => 'quota exceeded']], 500);
    $failedResult = $inspectionService->inspect('http://127.0.0.1:' . $pagespeedPort . '/other-page', 'competitor', null);
    $check($failedResult['status'] === 'failed', 'a non-200 response from PageSpeed settles as a failed inspection, not an exception bubbling up uncaught');

    // --- 9. Full agent-driven action flow for the six new action types ---
    $agentExecutor = $app->container()->get(AgentActionExecutor::class);
    $check(in_array('inspect_website', AgentActionExecutor::ACTION_TYPES, true)
        && in_array('create_site', AgentActionExecutor::ACTION_TYPES, true)
        && in_array('update_site_page', AgentActionExecutor::ACTION_TYPES, true)
        && in_array('publish_site', AgentActionExecutor::ACTION_TYPES, true)
        && in_array('retire_site', AgentActionExecutor::ACTION_TYPES, true)
        && in_array('revert_site_page', AgentActionExecutor::ACTION_TYPES, true), 'all six new action types are registered in the one closed action list');

    $agentExecutor->execute('update_site_page', [
        'site_slug' => SiteRepository::PERMANENT_SLUG,
        'page_slug' => 'buy',
        'spec' => ['theme_key' => 'bold', 'headline' => 'Agent-set headline', 'subcopy' => 'Agent-set subcopy.'],
    ]);
    $permanentSite = $sites->find(SiteRepository::PERMANENT_SLUG);
    $buyPage = $sitePages->findPage((int) $permanentSite['id'], 'buy');
    $buySkin = $sitePages->currentVersion((int) $buyPage['id']);
    $check($buySkin['spec']['kind'] === 'presentation_skin' && $buySkin['spec']['headline'] === 'Agent-set headline', 'update_site_page writes a presentation skin for the permanent storefront\'s own "buy" page');

    $buyResponse = $app->handle(new Request('GET', '/' . $productSlug));
    $check($buyResponse->status() === 200 && str_contains($buyResponse->body(), 'Agent-set headline') && str_contains($buyResponse->body(), 'theme-bold'), 'the real purchase page actually reflects the agent-set skin and theme');

    $rejectedTooManySites = false;
    for ($i = 0; $i < SitePresentationSchema::MAX_SITES; $i++) {
        try {
            $agentExecutor->execute('create_site', ['slug' => "test-phase10-filler-{$i}", 'name' => 'Filler', 'theme_key' => 'minimal', 'nav' => []]);
        } catch (DomainException) {
            $rejectedTooManySites = true;
        }
    }
    $check($rejectedTooManySites, 'creating sites beyond the configured maximum is refused');
    $pdo->exec("DELETE FROM sites WHERE slug LIKE 'test-phase10-filler-%'");

    $settings->set('publication_enabled', 'false');
    $refusedPublish = false;
    try {
        $agentExecutor->execute('publish_site', ['slug' => $siteSlug]);
    } catch (DomainException) {
        $refusedPublish = true;
    }
    $check($refusedPublish, 'publish_site is refused while publication_enabled is false, the same discipline publish_product already uses');
    $settings->set('publication_enabled', 'true');

    $agentExecutor->execute('update_site_page', [
        'site_slug' => $siteSlug,
        'page_slug' => 'about',
        'spec' => ['theme_key' => 'modern', 'nav' => [['label' => 'Home', 'href' => '/' . $siteSlug]], 'sections' => [['type' => 'text_block', 'heading' => 'About', 'body' => 'A real page the agent built.']]],
    ]);
    $aboutResponse = $app->handle(new Request('GET', '/' . $siteSlug . '/about'));
    $check($aboutResponse->status() === 200 && str_contains($aboutResponse->body(), 'A real page the agent built.') && str_contains($aboutResponse->body(), 'theme-modern'), 'the agent-built page actually renders at /{site}/{page}, with its real content and theme');

    $agentExecutor->execute('revert_site_page', ['site_slug' => $siteSlug, 'page_slug' => 'about', 'to_version' => 1]);

    $refusedPermanentRetireViaAction = false;
    try {
        $agentExecutor->execute('retire_site', ['slug' => SiteRepository::PERMANENT_SLUG]);
    } catch (DomainException) {
        $refusedPermanentRetireViaAction = true;
    }
    $check($refusedPermanentRetireViaAction, 'retire_site refuses the permanent website site through the action executor too, not only at the repository layer');

    $agentExecutor->execute('retire_site', ['slug' => $siteSlug]);
    $retiredResponse = $app->handle(new Request('GET', '/' . $siteSlug));
    $check($retiredResponse->status() === 404, 'a retired site\'s page returns 404, not its last published content');

    // --- 10. Catch-all precedence: a product wins over a same-named site, and an unknown slug 404s cleanly ---
    $unknownResponse = $app->handle(new Request('GET', '/test-phase10-unknown-slug-xyz'));
    $check($unknownResponse->status() === 404, 'a slug matching neither a product nor a site 404s');
} finally {
    $cleanup();
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Site presentation tests passed.\n");
