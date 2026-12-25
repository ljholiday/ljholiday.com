<?php

declare(strict_types=1);

/**
 * Phase 12: the organic customer-acquisition engine. Exercises the business/identity/social-
 * account registries against the real ljholiday database, and the complete platform adapters
 * (Bluesky, Mastodon, Reddit) against a single loopback fixture standing in for all three real
 * services at once -- no network access, no real credential, no connection to any real
 * platform. The credential/approval-gated adapters (Facebook, Instagram, Pinterest, YouTube,
 * LinkedIn, X) are covered for their fail-closed behavior without a configured credential, the
 * one thing that is actually testable about them in this environment. Grows with every later
 * Phase 12 sub-phase rather than being split into a separate suite per sub-phase, per
 * docs/architecture.md's own stated plan.
 */

$fixtureDir = sys_get_temp_dir() . '/ljholiday-acquisition-test-' . bin2hex(random_bytes(8));
mkdir($fixtureDir);

$port = null;
for ($attempt = 0; $attempt < 20 && $port === null; $attempt++) {
    $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($socket !== false) {
        $name = stream_socket_get_name($socket, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($socket);
    }
}
if ($port === null) {
    fwrite(STDERR, "Could not find a free loopback port for the social fixture.\n");
    exit(1);
}

$fixtureProcess = proc_open(
    ['php', '-S', "127.0.0.1:{$port}", '-t', __DIR__ . '/fixtures', __DIR__ . '/fixtures/social-server.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    null,
    ['LJHOLIDAY_FIXTURE_DIR' => $fixtureDir],
);
if (!is_resource($fixtureProcess)) {
    fwrite(STDERR, "Could not start the social fixture server.\n");
    exit(1);
}

$deadline = microtime(true) + 5;
while (microtime(true) < $deadline && !@fsockopen('127.0.0.1', $port)) {
    usleep(50_000);
}

$fixtureBase = "http://127.0.0.1:{$port}";
$_ENV['BLUESKY_API_BASE'] = $fixtureBase;
$_ENV['REDDIT_API_BASE'] = $fixtureBase;
$_ENV['REDDIT_AUTH_BASE'] = $fixtureBase;
$_ENV['TEST_BLUESKY_APP_PASSWORD'] = 'test-app-password';
$_ENV['TEST_MASTODON_TOKEN'] = 'test-mastodon-token';
$_ENV['TEST_REDDIT_CLIENT_ID'] = 'fixture-client-id';
$_ENV['TEST_REDDIT_CLIENT_SECRET'] = 'fixture-client-secret';
$_ENV['TEST_REDDIT_USERNAME'] = 'jj-test';
$_ENV['TEST_REDDIT_PASSWORD'] = 'fixture-password';

use LjHoliday\App\Acquisition\PlatformAdapterRegistry;
use LjHoliday\App\Acquisition\SocialListeningService;
use LjHoliday\App\Acquisition\UnavailablePlatformAdapter;
use LjHoliday\App\Agent\AgentActionExecutor;
use LjHoliday\App\Agent\ObjectiveRepository;
use LjHoliday\App\Business\BusinessRepository;
use LjHoliday\App\Business\CampaignRepository;
use LjHoliday\App\Business\CommunityRepository;
use LjHoliday\App\Business\DiscoveryRepository;
use LjHoliday\App\Business\IdentityRepository;
use LjHoliday\App\Business\ReferralRepository;
use LjHoliday\App\Business\SocialAccountRepository;
use LjHoliday\App\Business\SocialConversationRepository;
use LjHoliday\App\Business\SocialPublicationRepository;
use LjHoliday\App\Tasks\Dispatcher;
use LjHoliday\App\Tasks\Handlers\SocialAccountHealthCheckHandler;
use LjHoliday\App\Tasks\Handlers\SocialPublishHandler;
use LjHoliday\App\Tasks\TaskQueue;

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

$marker = 'test-phase12: ' . bin2hex(random_bytes(6));
$createdBusinessIds = [];
$createdIdentityIds = [];
$createdAccountIds = [];
$createdObjectiveIds = [];
$createdCommunityIds = [];

$originalListeningEnabled = null;
$originalPublicationEnabled = null;
$settings = $app->container()->get(\LjHoliday\App\Business\OperationalSettings::class);
$originalSuspended = $settings->isSuspended();

$cleanup = static function () use (
    &$createdBusinessIds, &$createdIdentityIds, &$createdAccountIds, &$createdObjectiveIds, &$createdCommunityIds,
    &$originalListeningEnabled, &$originalPublicationEnabled, $pdo, $fixtureDir, $fixtureProcess,
    $settings, $originalSuspended,
): void {
    if ($originalSuspended) {
        $settings->suspend();
    } else {
        $settings->resume();
    }
    $pdo->prepare('DELETE FROM referral_conversions WHERE referral_id IN (SELECT id FROM referrals WHERE business_id IN (SELECT id FROM businesses WHERE slug LIKE "test_acq_%"))')->execute();
    $pdo->prepare('DELETE FROM referrals WHERE business_id IN (SELECT id FROM businesses WHERE slug LIKE "test_acq_%")')->execute();
    $pdo->prepare('DELETE FROM social_conversations WHERE business_id IN (SELECT id FROM businesses WHERE slug LIKE "test_acq_%")')->execute();
    $pdo->prepare('DELETE FROM social_publications WHERE social_account_id IN (SELECT id FROM social_accounts WHERE business_id IN (SELECT id FROM businesses WHERE slug LIKE "test_acq_%"))')->execute();
    $pdo->prepare('DELETE FROM campaigns WHERE business_id IN (SELECT id FROM businesses WHERE slug LIKE "test_acq_%")')->execute();
    $pdo->prepare('DELETE FROM discoveries WHERE business_id IN (SELECT id FROM businesses WHERE slug LIKE "test_acq_%")')->execute();
    foreach ($createdCommunityIds as $id) {
        $pdo->prepare('DELETE FROM communities WHERE id = ?')->execute([$id]);
    }
    foreach ($createdObjectiveIds as $id) {
        $pdo->prepare('DELETE FROM objectives WHERE id = ?')->execute([$id]);
    }
    foreach ($createdAccountIds as $id) {
        $pdo->prepare('DELETE FROM social_accounts WHERE id = ?')->execute([$id]);
    }
    foreach ($createdIdentityIds as $id) {
        $pdo->prepare('DELETE FROM identity_business_affiliations WHERE identity_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM identities WHERE id = ?')->execute([$id]);
    }
    foreach ($createdBusinessIds as $id) {
        $pdo->prepare('DELETE FROM businesses WHERE id = ?')->execute([$id]);
    }
    if ($originalListeningEnabled !== null) {
        $pdo->prepare("UPDATE operational_settings SET setting_value = ? WHERE setting_key = 'social_listening_enabled'")
            ->execute([$originalListeningEnabled]);
    }
    if ($originalPublicationEnabled !== null) {
        $pdo->prepare("UPDATE operational_settings SET setting_value = ? WHERE setting_key = 'social_publication_enabled'")
            ->execute([$originalPublicationEnabled]);
    }
    if (is_resource($fixtureProcess)) {
        proc_terminate($fixtureProcess);
        proc_close($fixtureProcess);
    }
    array_map('unlink', glob($fixtureDir . '/*') ?: []);
    @rmdir($fixtureDir);
};

try {
    $settings->resume();
    $businesses = $app->container()->get(BusinessRepository::class);
    $identities = $app->container()->get(IdentityRepository::class);
    $accounts = $app->container()->get(SocialAccountRepository::class);
    $registry = $app->container()->get(PlatformAdapterRegistry::class);

    // --- 12a: business and identity registry ---
    $ljholiday = $businesses->findBySlug('ljholiday');
    $check($ljholiday !== null && (bool) $ljholiday['has_local_integration'] === true, 'the ljholiday business row exists with local integration');
    $check($businesses->findBySlug('shelfpress') !== null, 'the shelfpress business row exists');
    $check($businesses->findBySlug('provenance_disclosure') !== null, 'the provenance_disclosure business row exists');

    $businessSlug = 'test_acq_' . bin2hex(random_bytes(4));
    $createdBusinessIds[] = $businessId = $businesses->create($businessSlug, 'Test Acquisition Business', 'https://example.test');
    $check($businesses->findBySlug($businessSlug)['name'] === 'Test Acquisition Business', 'a new business is created and readable');
    $threw = false;
    try {
        $businesses->create($businessSlug, 'Duplicate', 'https://example.test');
    } catch (DomainException $e) {
        $threw = true;
    }
    $check($threw, 'a duplicate business slug is refused');

    $jj = $identities->findByEmail('jj@elonara.com');
    $check($jj !== null && $jj['classification'] === 'test', 'the seeded John James test identity exists and is classified test');
    $check(count($identities->forBusiness($ljholiday['id'])) >= 1, 'the test identity is affiliated with the ljholiday business');

    $createdIdentityIds[] = $identityId = $identities->create('Marker', 'Identity', "marker-{$marker}@example.test", 'test');
    $identities->affiliate($identityId, $businessId, 'test');
    $check(count($identities->forBusiness($businessId)) === 1, 'affiliating an identity to a business makes it findable there');
    $duplicateEmailThrew = false;
    try {
        $identities->create('Another', 'Person', 'jj@elonara.com', 'test');
    } catch (DomainException $e) {
        $duplicateEmailThrew = true;
    }
    $check($duplicateEmailThrew, 'a duplicate identity email is refused');

    $promoteEmptyBioThrew = false;
    try {
        $identities->promote($identityId, '   ');
    } catch (DomainException $e) {
        $promoteEmptyBioThrew = true;
    }
    $check($promoteEmptyBioThrew, 'promote() refuses an empty bio');
    $check($identities->findById($identityId)['classification'] === 'test', 'a refused promotion leaves classification unchanged');
    $identities->promote($identityId, 'A real person standing behind this account.');
    $promoted = $identities->findById($identityId);
    $check($promoted['classification'] === 'business_representative', 'promote() changes classification to business_representative');
    $check($promoted['bio'] === 'A real person standing behind this account.', 'promote() records the real bio supplied');

    // --- the social:account:add CLI command refuses to register a real account for an
    // identity that is still classification=test, since only promote() may change that ---
    $runSocialAccountAddCommand = static function (array $args): array {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/console', 'social:account:add', ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__),
        );
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        return [$exit, $stdout, $stderr];
    };
    $createdIdentityIds[] = $stillTestIdentityId = $identities->create('Still', 'Test', "still-test-{$marker}@example.test", 'test');
    [$refusedExit, , $refusedStderr] = $runSocialAccountAddCommand([(string) $stillTestIdentityId, $businessSlug, 'bluesky', 'still-test.bsky.social']);
    $check($refusedExit !== 0, 'social:account:add refuses a classification=test identity, exiting non-zero');
    $check(str_contains($refusedStderr, 'business_representative'), 'social:account:add explains why it refused');
    $accountsForStillTestIdentity = array_filter($accounts->all(), static fn (array $a): bool => (int) $a['identity_id'] === $stillTestIdentityId);
    $check($accountsForStillTestIdentity === [], 'the refused command created no social account row');

    $identities->promote($stillTestIdentityId, 'A real person standing behind this account too.');
    [$acceptedExit, $acceptedStdout] = $runSocialAccountAddCommand([(string) $stillTestIdentityId, $businessSlug, 'bluesky', 'promoted-test.bsky.social']);
    $check($acceptedExit === 0, 'social:account:add succeeds once the identity is promoted');
    if (preg_match('/Created social account #(\d+)/', $acceptedStdout, $cliMatch) === 1) {
        $createdAccountIds[] = (int) $cliMatch[1];
    }

    // --- 12b: social account registry ---
    $createdAccountIds[] = $blueskyAccountId = $accounts->create($identityId, $businessId, 'bluesky', 'jj.bsky.social', null, 'TEST_BLUESKY_APP_PASSWORD');
    $createdAccountIds[] = $mastodonAccountId = $accounts->create($identityId, $businessId, 'mastodon', 'jj@fixture.example', $fixtureBase, 'TEST_MASTODON_TOKEN');
    $createdAccountIds[] = $redditAccountId = $accounts->create($identityId, $businessId, 'reddit', 'jj-test', null, 'TEST_REDDIT');
    $check($accounts->find($blueskyAccountId)['status'] === 'disabled', 'a newly registered social account starts disabled, not active');

    $unknownAdapter = $registry->resolve('does-not-exist');
    $check($unknownAdapter instanceof UnavailablePlatformAdapter, 'an unknown platform_key resolves to the fail-closed adapter');
    $check($unknownAdapter->verifyAccount(['credential_env_ref' => null, 'display_handle' => 'x'])['verified'] === false, 'the fail-closed adapter never reports verified');

    // --- Bluesky, against the fixture ---
    $blueskyAdapter = $registry->resolve('bluesky');
    $blueskyAccount = $accounts->find($blueskyAccountId);
    $verify = $blueskyAdapter->verifyAccount($blueskyAccount);
    $check($verify['verified'] === true, 'Bluesky verifyAccount succeeds against the fixture with the right app password');
    if ($verify['verified']) {
        $accounts->markVerified($blueskyAccountId);
    }
    $check($accounts->find($blueskyAccountId)['status'] === 'active', 'markVerified activates the account');
    $results = $blueskyAdapter->search($blueskyAccount, 'provenance disclosure');
    $check(count($results) === 1 && str_contains($results[0]['body'], 'provenance disclosure'), 'Bluesky search returns the fixture\'s canned post');
    $published = $blueskyAdapter->publish($blueskyAccount, 'A real, grounded post.');
    $check(str_contains($published['external_post_id'], '::'), 'Bluesky publish returns a uri::cid compound id');
    $replied = $blueskyAdapter->reply($blueskyAccount, $results[0]['external_post_id'], 'A grounded reply.');
    $check($replied['external_url'] !== '', 'Bluesky reply returns a web URL');
    $wrongPasswordAccount = $blueskyAccount;
    $wrongPasswordAccount['credential_env_ref'] = 'TEST_REDDIT_PASSWORD';
    $check($blueskyAdapter->verifyAccount($wrongPasswordAccount)['verified'] === false, 'Bluesky verifyAccount fails closed with the wrong credential');

    // --- Mastodon, against the fixture ---
    $mastodonAdapter = $registry->resolve('mastodon');
    $mastodonAccount = $accounts->find($mastodonAccountId);
    $check($mastodonAdapter->verifyAccount($mastodonAccount)['verified'] === true, 'Mastodon verifyAccount succeeds against the fixture with the right token');
    $mastodonResults = $mastodonAdapter->search($mastodonAccount, 'provenance disclosure');
    $check(count($mastodonResults) === 1 && $mastodonResults[0]['body'] !== '', 'Mastodon search returns the fixture\'s canned status with HTML stripped');
    $mastodonPublished = $mastodonAdapter->publish($mastodonAccount, 'A real, grounded toot.');
    $check($mastodonPublished['external_post_id'] === '2002', 'Mastodon publish returns the fixture\'s created status id');
    $accountWithNoBaseUrl = $mastodonAccount;
    $accountWithNoBaseUrl['platform_base_url'] = null;
    $noBaseUrlThrew = false;
    try {
        $mastodonAdapter->search($accountWithNoBaseUrl, 'x');
    } catch (RuntimeException $e) {
        $noBaseUrlThrew = true;
    }
    $check($noBaseUrlThrew, 'Mastodon refuses to call without a platform_base_url (federated instance origin)');

    // --- Reddit, against the fixture ---
    $redditAdapter = $registry->resolve('reddit');
    $redditAccount = $accounts->find($redditAccountId);
    $check($redditAdapter->verifyAccount($redditAccount)['verified'] === true, 'Reddit verifyAccount succeeds against the fixture with the right password-grant credentials');
    $redditResults = $redditAdapter->search($redditAccount, 'provenance disclosure');
    $check(count($redditResults) === 1 && $redditResults[0]['external_post_id'] === 't3_abc123', 'Reddit search returns the fixture\'s canned post');
    $redditReply = $redditAdapter->reply($redditAccount, $redditResults[0]['external_post_id'], 'A grounded comment.');
    $check($redditReply['external_post_id'] === 't1_created1', 'Reddit reply returns the fixture\'s created comment id');
    $publishThrew = false;
    try {
        $redditAdapter->publish($redditAccount, 'x');
    } catch (RuntimeException $e) {
        $publishThrew = true;
    }
    $check($publishThrew, 'Reddit has no undifferentiated publish() -- it always refuses, by design');
    $check(!in_array(\LjHoliday\App\Acquisition\PlatformCapability::PUBLISH, $redditAdapter->capabilities(), true), 'Reddit never declares PUBLISH as a capability, since publish() always refuses');

    // --- Credential/approval-gated adapters: fail closed with no credential configured ---
    foreach (['facebook', 'instagram', 'pinterest', 'linkedin', 'x'] as $gatedKey) {
        $adapter = $registry->resolve($gatedKey);
        $account = ['credential_env_ref' => 'TEST_UNSET_' . strtoupper($gatedKey), 'display_handle' => 'unset', 'platform_base_url' => null];
        $result = $adapter->verifyAccount($account);
        $check($result['verified'] === false && $result['error'] !== null, "{$gatedKey} verifyAccount fails closed with no credential configured");
    }
    $youtubeAdapter = $registry->resolve('youtube');
    $youtubeSearchThrew = false;
    try {
        $youtubeAdapter->search(['credential_env_ref' => 'TEST_UNSET_YOUTUBE', 'display_handle' => 'unset'], 'anything');
    } catch (RuntimeException $e) {
        $youtubeSearchThrew = true;
    }
    $check($youtubeSearchThrew, 'youtube search fails closed with no API key configured');

    // --- Account health lifecycle ---
    $accounts->markFailed($blueskyAccountId, 'needs_reauth', 'fixture-induced failure');
    $check($accounts->find($blueskyAccountId)['status'] === 'needs_reauth', 'markFailed records the failure status and reason');
    $accounts->disable($blueskyAccountId);
    $check($accounts->find($blueskyAccountId)['status'] === 'disabled', 'disable() always succeeds regardless of prior status');
    $accounts->resume($blueskyAccountId);
    $check($accounts->find($blueskyAccountId)['status'] === 'needs_reauth', 'resume() moves a disabled account to needs_reauth, never straight back to active');
    $accounts->markVerified($blueskyAccountId); // restore to active for the listening checks below

    // --- 12c: community intelligence ---
    $communities = $app->container()->get(CommunityRepository::class);
    $createdCommunityIds[] = $communityId = $communities->upsert('bluesky', 'test-fixture-community', $businessId, purpose: 'A test community.', rules: 'No promotional posts.');
    $check($communities->find($communityId)['purpose'] === 'A test community.', 'upsert creates a new community with the given fields');
    $communities->upsert('bluesky', 'test-fixture-community', $businessId, rules: 'Updated rules: ask first.');
    $check($communities->find($communityId)['rules'] === 'Updated rules: ask first.' && $communities->find($communityId)['purpose'] === 'A test community.', 'upsert on an existing (platform_key, community_key) merges fields rather than duplicating the row');
    $communities->recordModeratorFeedback($communityId, 'A moderator asked us to slow down.');
    $check($communities->find($communityId)['last_moderator_feedback'] !== null, 'moderator feedback is recorded');

    // --- 12c: discovery deduplication ---
    $discoveries = $app->container()->get(DiscoveryRepository::class);
    $onePost = [[
        'external_post_id' => 'dedup-test-' . $marker,
        'external_url' => 'https://fixture.example/dedup',
        'author_handle' => 'prospect',
        'body' => 'duplicate-prevention check',
        'published_at' => '2026-12-01T00:00:00.000Z',
    ]];
    $firstRun = $discoveries->recordMany($businessId, null, 'bluesky', null, $onePost);
    $secondRun = $discoveries->recordMany($businessId, null, 'bluesky', null, $onePost);
    $check($firstRun === 1 && $secondRun === 0, 'recording the same (platform_key, external_post_id) twice only ever counts as new once');
    $discoveryRow = $discoveries->forBusiness($businessId, 'new')[0] ?? null;
    $check($discoveryRow !== null, 'the deduplicated discovery is findable as a new discovery for its business');
    if ($discoveryRow !== null) {
        $discoveries->evaluate((int) $discoveryRow['id'], 'high', 'medium', 'Replies are welcome here.', 'Offer a free resource.');
        $check($discoveries->find((int) $discoveryRow['id'])['status'] === 'evaluated', 'evaluate() moves a new discovery to evaluated');
        $reEvaluateThrew = false;
        try {
            $discoveries->evaluate((int) $discoveryRow['id'], 'low', 'low', 'x', 'y');
        } catch (DomainException $e) {
            $reEvaluateThrew = true;
        }
        $check($reEvaluateThrew, 'a discovery already evaluated cannot be evaluated a second time');
    }

    // --- 12c: SocialListeningService, gating and real discovery via the Bluesky fixture ---
    $objectives = $app->container()->get(ObjectiveRepository::class);
    $createdObjectiveIds[] = $listeningObjectiveId = $objectives->create("{$marker}: listening objective", 1, $businessId);
    $settingsRow = $pdo->query("SELECT setting_value FROM operational_settings WHERE setting_key = 'social_listening_enabled'")->fetch();
    $originalListeningEnabled = $settingsRow !== false ? $settingsRow['setting_value'] : 'false';
    $pdo->prepare("UPDATE operational_settings SET setting_value = 'false' WHERE setting_key = 'social_listening_enabled'")->execute();

    $listening = $app->container()->get(SocialListeningService::class);
    $disabledThrew = false;
    try {
        $listening->listen($businessId, $listeningObjectiveId, 'provenance disclosure', 'bluesky');
    } catch (DomainException $e) {
        $disabledThrew = true;
    }
    $check($disabledThrew, 'SocialListeningService refuses to run while social_listening_enabled is false');

    $pdo->prepare("UPDATE operational_settings SET setting_value = 'true' WHERE setting_key = 'social_listening_enabled'")->execute();
    $newFromListening = $listening->listen($businessId, $listeningObjectiveId, 'provenance disclosure', 'bluesky');
    $check($newFromListening === 1, 'listening against the Bluesky fixture records exactly the one canned post as a new discovery');
    $newFromListeningAgain = $listening->listen($businessId, $listeningObjectiveId, 'provenance disclosure', 'bluesky');
    $check($newFromListeningAgain === 0, 'listening again for the same query finds the same post, which is not counted as new a second time');

    // --- 12c: the three new AgentActionExecutor actions, invoked directly ---
    $executor = $app->container()->get(AgentActionExecutor::class);
    $executor->execute('run_social_listening', ['business_id' => $businessId, 'objective_id' => $listeningObjectiveId, 'platform_key' => 'bluesky', 'query' => 'provenance disclosure']);
    $executor->execute('record_community_intelligence', [
        'platform_key' => 'forum',
        'community_key' => 'test-executor-community',
        'business_id' => $businessId,
        'purpose' => 'Discussion of document authenticity.',
    ]);
    $executorCommunity = $communities->findByPlatformAndKey('forum', 'test-executor-community');
    $createdCommunityIds[] = (int) $executorCommunity['id'];
    $check($executorCommunity !== null && $executorCommunity['purpose'] === 'Discussion of document authenticity.', 'record_community_intelligence actually persists through the action executor');

    $anotherDiscovery = $discoveries->forBusiness($businessId, 'new')[0] ?? null;
    if ($anotherDiscovery !== null) {
        $executor->execute('evaluate_discovery', [
            'discovery_id' => $anotherDiscovery['id'],
            'commercial_relevance' => 'medium',
            'purchase_intent' => 'low',
            'applicable_rules' => 'none found',
            'potential_response' => 'n/a',
        ]);
        $check($discoveries->find((int) $anotherDiscovery['id'])['status'] === 'evaluated', 'evaluate_discovery actually persists through the action executor');
    }

    $unknownBusinessThrew = false;
    try {
        $executor->execute('run_social_listening', ['business_id' => 999999999, 'query' => 'x']);
    } catch (DomainException $e) {
        $unknownBusinessThrew = true;
    }
    $check($unknownBusinessThrew, 'run_social_listening refuses an unknown business_id before ever calling SocialListeningService');

    // --- 12d: campaign lifecycle ---
    $campaigns = $app->container()->get(CampaignRepository::class);
    $createdObjectiveIds[] = $campaignObjectiveId = $objectives->create("{$marker}: campaign objective", 1, $businessId);
    $campaignId = $campaigns->create(
        $businessId, $campaignObjectiveId, null, "{$marker} campaign",
        'Educating prospects about provenance disclosure reduces hesitation to buy.',
        'Independent authors', ['bluesky'], 'Share short educational posts.', [], 500, 'At least 5 new discoveries respond positively.',
    );
    $check($campaigns->find($campaignId)['status'] === 'draft', 'a new campaign starts in draft status');
    $campaigns->linkAccount($campaignId, $blueskyAccountId);
    $check($campaigns->accountIdsFor($campaignId) === [$blueskyAccountId], 'linking an account to a campaign is retrievable');

    $cannotActivateTwice = false;
    $campaigns->activate($campaignId);
    try {
        $campaigns->activate($campaignId);
    } catch (DomainException $e) {
        $cannotActivateTwice = true;
    }
    $check($campaigns->find($campaignId)['status'] === 'active' && $cannotActivateTwice, 'activate() succeeds from draft but refuses to activate an already-active campaign');

    $campaigns->pause($campaignId);
    $check($campaigns->find($campaignId)['status'] === 'paused', 'pause() moves an active campaign to paused');
    $campaigns->activate($campaignId);
    $check($campaigns->find($campaignId)['status'] === 'active', 'activate() also succeeds from paused, resuming the campaign');

    $evaluationId = $campaigns->recordEvaluation($campaignId, ['new_discoveries' => 3], 'Engagement is modest but positive.', 'adjust', 3.0);
    $check($evaluationId > 0 && $campaigns->find($campaignId)['status'] === 'active', 'recordEvaluation() with decision=adjust records the evaluation without changing campaign status');
    $campaigns->terminate($campaignId);
    $check($campaigns->find($campaignId)['status'] === 'terminated', 'terminate() moves an active campaign to terminated');

    $cannotReactivateTerminated = false;
    try {
        $campaigns->activate($campaignId);
    } catch (DomainException $e) {
        $cannotReactivateTerminated = true;
    }
    $check($cannotReactivateTerminated, 'a terminated campaign can never be reactivated');

    // --- 12d: AgentActionExecutor campaign actions, invoked directly ---
    $createdObjectiveIds[] = $executorCampaignObjectiveId = $objectives->create("{$marker}: executor campaign objective", 1, $businessId);
    $before = count($campaigns->forBusiness($businessId));
    $executor->execute('create_campaign', [
        'business_id' => $businessId,
        'objective_id' => $executorCampaignObjectiveId,
        'name' => "{$marker} executor campaign",
        'acquisition_hypothesis' => 'Direct replies to relevant discoveries convert better than cold posts.',
        'channels' => ['bluesky'],
        'social_account_ids' => [$blueskyAccountId],
    ]);
    $after = count($campaigns->forBusiness($businessId));
    $check($after === $before + 1, 'create_campaign actually persists through the action executor');
    $executorCampaign = $campaigns->forBusiness($businessId)[0];
    $executorCampaignId = (int) $executorCampaign['id'];
    $check($campaigns->accountIdsFor($executorCampaignId) === [$blueskyAccountId], 'create_campaign links the given social_account_ids');

    $executor->execute('activate_campaign', ['campaign_id' => $executorCampaignId]);
    $check($campaigns->find($executorCampaignId)['status'] === 'active', 'activate_campaign actually persists through the action executor');
    $executor->execute('update_campaign_strategy', ['campaign_id' => $executorCampaignId, 'content_strategy' => 'Lead with a free sample disclosure.']);
    $check($campaigns->find($executorCampaignId)['content_strategy'] === 'Lead with a free sample disclosure.', 'update_campaign_strategy actually persists through the action executor');
    $executor->execute('pause_campaign', ['campaign_id' => $executorCampaignId]);
    $check($campaigns->find($executorCampaignId)['status'] === 'paused', 'pause_campaign actually persists through the action executor');
    $executor->execute('evaluate_campaign', ['campaign_id' => $executorCampaignId, 'narrative' => 'No measurable conversions yet.', 'decision' => 'terminate', 'primary_metric_value' => 0, 'metrics' => ['conversions' => 0]]);
    $check($campaigns->find($executorCampaignId)['status'] === 'terminated', 'evaluate_campaign with decision=terminate also terminates the campaign through the action executor');
    $check(count($campaigns->evaluationsFor($executorCampaignId)) === 1, 'the campaign evaluation itself was recorded');

    // --- 12d: social publication queuing, deduplication and reply-to-discovery ---
    $publicationSettingRow = $pdo->query("SELECT setting_value FROM operational_settings WHERE setting_key = 'social_publication_enabled'")->fetch();
    $originalPublicationEnabled = $publicationSettingRow !== false ? $publicationSettingRow['setting_value'] : 'false';
    $pdo->prepare("UPDATE operational_settings SET setting_value = 'true' WHERE setting_key = 'social_publication_enabled'")->execute();
    $publications = $app->container()->get(SocialPublicationRepository::class);

    $executor->execute('publish_social_content', ['business_id' => $businessId, 'social_account_id' => $blueskyAccountId, 'body' => "{$marker}: a real educational post.", 'dedup_key' => "post:{$marker}"]);
    $queuedPost = $publications->findByDedupKey($blueskyAccountId, "post:{$marker}");
    $check($queuedPost !== null && $queuedPost['status'] === 'queued' && $queuedPost['content_type'] === 'post', 'publish_social_content queues a social_publications row with status=queued');

    $duplicatePostThrew = false;
    try {
        $executor->execute('publish_social_content', ['business_id' => $businessId, 'social_account_id' => $blueskyAccountId, 'body' => 'different body', 'dedup_key' => "post:{$marker}"]);
    } catch (DomainException $e) {
        $duplicatePostThrew = true;
    }
    $check($duplicatePostThrew, 'queuing the same dedup_key twice for the same account is refused');

    $evaluatedDiscoveries = $discoveries->forBusiness($businessId, 'evaluated');
    $check($evaluatedDiscoveries !== [], 'there is at least one evaluated discovery available to reply to');
    if ($evaluatedDiscoveries !== []) {
        $replyTarget = $evaluatedDiscoveries[0];
        $executor->execute('respond_to_discovery', [
            'business_id' => $businessId,
            'discovery_id' => $replyTarget['id'],
            'social_account_id' => $blueskyAccountId,
            'body' => "{$marker}: thanks for raising this, here is a free resource.",
        ]);
        $check($discoveries->find((int) $replyTarget['id'])['status'] === 'responded', 'respond_to_discovery marks the discovery responded');
        $queuedReply = $publications->findByDedupKey($blueskyAccountId, 'reply:' . $replyTarget['id']);
        $check($queuedReply !== null && $queuedReply['content_type'] === 'reply' && $queuedReply['discovery_id'] === (int) $replyTarget['id'], 'respond_to_discovery queues a reply-type social_publications row linked to the discovery');

        $secondReplyThrew = false;
        try {
            $executor->execute('respond_to_discovery', ['business_id' => $businessId, 'discovery_id' => $replyTarget['id'], 'social_account_id' => $blueskyAccountId, 'body' => 'again']);
        } catch (DomainException $e) {
            $secondReplyThrew = true;
        }
        $check($secondReplyThrew, 'a discovery that has already been responded to cannot be replied to a second time');
    }

    $pdo->prepare("UPDATE operational_settings SET setting_value = 'false' WHERE setting_key = 'social_publication_enabled'")->execute();
    $publicationDisabledThrew = false;
    try {
        $executor->execute('publish_social_content', ['business_id' => $businessId, 'social_account_id' => $blueskyAccountId, 'body' => 'should not queue', 'dedup_key' => "post-disabled:{$marker}"]);
    } catch (DomainException $e) {
        $publicationDisabledThrew = true;
    }
    $check($publicationDisabledThrew, 'publish_social_content refuses to queue anything while social_publication_enabled is false');

    // --- 12e: conversation management and declined-thread suppression ---
    $pdo->prepare("UPDATE operational_settings SET setting_value = 'true' WHERE setting_key = 'social_publication_enabled'")->execute();
    $conversations = $app->container()->get(SocialConversationRepository::class);

    $declinePost = [[
        'external_post_id' => 'decline-test-' . $marker,
        'external_url' => 'https://fixture.example/decline',
        'author_handle' => 'reluctant-prospect',
        'body' => 'please stop contacting me about this',
        'published_at' => '2026-12-01T00:00:00.000Z',
    ]];
    $discoveries->recordMany($businessId, null, 'bluesky', null, $declinePost);
    $declineDiscovery = $discoveries->forBusiness($businessId, 'new')[0];
    $discoveries->evaluate((int) $declineDiscovery['id'], 'low', 'low', 'none', 'n/a');

    $conversationId = $conversations->openOrContinue($businessId, $blueskyAccountId, (int) $declineDiscovery['id'], 'bluesky', $declineDiscovery['external_post_id'], 'reluctant-prospect');
    $sameConversationId = $conversations->openOrContinue($businessId, $blueskyAccountId, (int) $declineDiscovery['id'], 'bluesky', $declineDiscovery['external_post_id'], 'reluctant-prospect');
    $check($conversationId === $sameConversationId, 'openOrContinue is idempotent for the same (social_account_id, external_thread_id)');

    $conversations->recordMessage($conversationId, 'outbound', 'Here is some info that might help.');
    $check($conversations->find($conversationId)['status'] === 'awaiting_reply', 'an outbound message moves the conversation to awaiting_reply');
    $conversations->recordMessage($conversationId, 'inbound', 'Please stop contacting me about this.');
    $check($conversations->find($conversationId)['status'] === 'open', 'an inbound message moves the conversation back to open');
    $check(count($conversations->messagesFor($conversationId)) === 2, 'both messages are recorded against the conversation');

    $conversations->markDeclined($conversationId);
    $check($conversations->find($conversationId)['status'] === 'declined' && $conversations->find($conversationId)['declined_at'] !== null, 'markDeclined sets status and declined_at');

    $outboundAfterDeclineThrew = false;
    try {
        $conversations->recordMessage($conversationId, 'outbound', 'one more try');
    } catch (DomainException $e) {
        $outboundAfterDeclineThrew = true;
    }
    $check($outboundAfterDeclineThrew, 'no outbound message may be recorded against a declined conversation');

    $replyToDeclinedThrew = false;
    try {
        $executor->execute('respond_to_discovery', ['business_id' => $businessId, 'discovery_id' => $declineDiscovery['id'], 'social_account_id' => $blueskyAccountId, 'body' => 'trying again']);
    } catch (DomainException $e) {
        $replyToDeclinedThrew = true;
    }
    $check($replyToDeclinedThrew, 'respond_to_discovery refuses to queue a reply into a thread that has declined further communication');

    // --- 12f: referral link creation, through the action executor, visible to a later reasoning cycle ---
    $referralsRepo = $app->container()->get(ReferralRepository::class);
    $executor->execute('create_referral_link', ['business_id' => $businessId, 'target_path' => '/some-ebook']);
    $recentReferrals = $referralsRepo->recentForBusiness($businessId, 5);
    $check($recentReferrals !== [] && $recentReferrals[0]['target_path'] === '/some-ebook', 'create_referral_link persists a referral through the action executor');
    $check(str_contains($recentReferrals[0]['url'], 'ljref='), 'the generated referral carries its own token as a ljref query parameter in its full url');

    $unknownReferralBusinessThrew = false;
    try {
        $executor->execute('create_referral_link', ['business_id' => 999999999, 'target_path' => '/x']);
    } catch (DomainException $e) {
        $unknownReferralBusinessThrew = true;
    }
    $check($unknownReferralBusinessThrew, 'create_referral_link refuses an unknown business_id');

    // --- 12g: real delivery through the dispatcher and its two task handlers ---
    $activity = $app->container()->get(\LjHoliday\App\Business\ActivityLog::class);
    $queue = $app->container()->get(TaskQueue::class);
    $publishHandler = $app->container()->get(SocialPublishHandler::class);
    $healthHandler = $app->container()->get(SocialAccountHealthCheckHandler::class);
    $dispatcher = new Dispatcher($pdo, $queue, $settings, $activity, [
        $publishHandler->type() => $publishHandler,
        $healthHandler->type() => $healthHandler,
    ]);

    $deliveredPost = $publications->findByDedupKey($blueskyAccountId, "post:{$marker}");
    $check($deliveredPost['status'] === 'queued', 'the earlier queued post is still queued before the dispatcher runs');
    $dispatchResult = $dispatcher->run();
    $check($dispatchResult['failed'] === 0, 'the dispatcher run itself reports no failed tasks');
    $deliveredPost = $publications->find((int) $deliveredPost['id']);
    $check($deliveredPost['status'] === 'published' && $deliveredPost['external_post_id'] !== null && $deliveredPost['external_url'] !== null, 'SocialPublishHandler actually delivers a queued post through the real Bluesky adapter against the fixture, recording its external id and url');

    $queuedReplyRow = $publications->findByDedupKey($blueskyAccountId, 'reply:' . $evaluatedDiscoveries[0]['id']);
    if ($queuedReplyRow !== null && $queuedReplyRow['status'] === 'queued') {
        $queue->enqueue('social.publish', ['publication_id' => $queuedReplyRow['id']], 'discretionary');
        $dispatcher->run();
        $queuedReplyRow = $publications->find((int) $queuedReplyRow['id']);
        $check($queuedReplyRow['status'] === 'published', 'the earlier queued reply is also delivered once the dispatcher picks it up');
        $openedConversation = $conversations->findByThread($blueskyAccountId, $evaluatedDiscoveries[0]['external_post_id']);
        $check($openedConversation !== null && $openedConversation['status'] === 'awaiting_reply', 'delivering a reply opens (or continues) a conversation and records the outbound message');
        $check(count($conversations->messagesFor((int) $openedConversation['id'])) === 1, 'the delivered reply itself is recorded as the conversation\'s outbound message');
    }

    // Re-delivering an already-published row must never re-send: handle() is idempotent.
    $queue->enqueue('social.publish', ['publication_id' => $deliveredPost['id']], 'discretionary');
    $beforeReplayStatus = $publications->find((int) $deliveredPost['id']);
    $dispatcher->run();
    $afterReplayStatus = $publications->find((int) $deliveredPost['id']);
    $check($beforeReplayStatus === $afterReplayStatus, 'running social.publish again for an already-published row is a no-op, never a duplicate send');

    // --- 12g: account health check heals and fails accounts independently ---
    $healthHandler->handle([]);
    $check($accounts->find($blueskyAccountId)['status'] === 'active', 'the health check leaves an already-healthy, already-active account alone');
    $accounts->markFailed($blueskyAccountId, 'needs_reauth', 'simulated credential rotation');
    $healthHandler->handle([]);
    $check($accounts->find($blueskyAccountId)['status'] === 'active', 'the health check heals an account from needs_reauth back to active once it verifies again');

    $mastodonAccountBroken = $accounts->create($identityId, $businessId, 'mastodon', 'jj-broken.example.social', $fixtureBase, 'TEST_MASTODON_TOKEN_WRONG');
    $createdAccountIds[] = $mastodonAccountBroken;
    $accounts->resume($mastodonAccountBroken); // disabled -> needs_reauth, making it checkable
    $healthHandler->handle([]);
    $check($accounts->find($mastodonAccountBroken)['status'] === 'needs_reauth', 'the health check marks a genuinely broken account needs_reauth');
    $check($accounts->find($blueskyAccountId)['status'] === 'active', 'one account failing its health check never touches an unrelated, healthy account\'s status');

    // --- Phase 13d: SocialListeningSweepHandler -- baseline listening, free of any reasoning cycle ---
    $accounts->markVerified($mastodonAccountId);
    $products = $app->container()->get(\LjHoliday\App\Business\ProductRepository::class);
    $sweepProductSlug = 'test-acq-sweep-' . bin2hex(random_bytes(6));
    $products->create($sweepProductSlug, "{$marker} sweep product", 'digital', [], $businessId);
    $products->publish($sweepProductSlug);
    $sweepHandler = $app->container()->get(\LjHoliday\App\Tasks\Handlers\SocialListeningSweepHandler::class);

    $discoveriesBeforeSweep = count($discoveries->forBusiness($businessId));
    $pdo->prepare("UPDATE operational_settings SET setting_value = 'false' WHERE setting_key = 'social_listening_enabled'")->execute();
    $sweepHandler->handle([]);
    $check(
        count($discoveries->forBusiness($businessId)) === $discoveriesBeforeSweep,
        'the listening sweep does nothing while social_listening_enabled is false, never throwing',
    );
    $pdo->prepare("UPDATE operational_settings SET setting_value = 'true' WHERE setting_key = 'social_listening_enabled'")->execute();

    $sweepHandler->handle([]);
    $check(
        count($discoveries->forBusiness($businessId)) === $discoveriesBeforeSweep + 1,
        'the listening sweep searches a published product\'s own name across every active account on its own schedule, with no reasoning cycle or term chosen by this test',
    );
    $sweepTaskBefore = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE task_type = 'social.listening_sweep' AND status = 'pending'")->fetchColumn();
    $sweepHandler->handle([]);
    $check(
        count($discoveries->forBusiness($businessId)) === $discoveriesBeforeSweep + 1,
        'sweeping again for the same product name finds the same post, which the unique platform/external_post_id constraint does not record twice',
    );
    $sweepTaskAfter = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE task_type = 'social.listening_sweep' AND status = 'pending'")->fetchColumn();
    $check($sweepTaskAfter > $sweepTaskBefore, 'the sweep re-enqueues its own next run every time it is called directly, same as the other self-perpetuating handlers');

    $productId = $products->find($sweepProductSlug)['id'];
    $pdo->prepare('DELETE FROM opportunities WHERE product_id = ?')->execute([$productId]);
    $pdo->prepare('DELETE FROM ledger_entries WHERE product_id = ?')->execute([$productId]);
    $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$productId]);
    $keepSweepTaskId = $pdo->query("SELECT MIN(id) FROM tasks WHERE task_type = 'social.listening_sweep' AND status = 'pending'")->fetchColumn();
    if ($keepSweepTaskId !== false && $keepSweepTaskId !== null) {
        $pdo->prepare("DELETE FROM tasks WHERE task_type = 'social.listening_sweep' AND status = 'pending' AND id != ?")->execute([$keepSweepTaskId]);
    }
} finally {
    $cleanup();
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Acquisition tests passed.\n");
