<?php

declare(strict_types=1);

use LjHoliday\App\Agent\AgentProposalRepository;
use LjHoliday\App\Agent\ObjectiveRepository;
use LjHoliday\App\Business\AdministrativeExpenseRepository;
use LjHoliday\App\Business\BusinessRepository;
use LjHoliday\App\Business\CampaignRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\SocialAccountRepository;

/**
 * Exercises the admin dashboard's content and controls end to end, against a real local HTTP
 * server (startAdminTestServer(), tests/support.php) -- see tests/admin_auth.php for why.
 * Covers every page rendering real data (one marker objective created for this test), and
 * every control action (suspend/resume, budgets, objective create/update) actually changing the
 * real database, not just returning a plausible-looking response.
 *
 * The dashboard is five pages, not one: Financials, Activity, Commerce, Infrastructure,
 * Controls, sharing one header (operating status, last/next reasoning cycle, suspend/resume).
 * Each section's own assertions below fetch that section's own page rather than one shared
 * body, and a CSRF token is always taken from the page whose form is actually being posted to.
 */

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

$objectives = $app->container()->get(ObjectiveRepository::class);
$settings = $app->container()->get(OperationalSettings::class);
$proposals = $app->container()->get(AgentProposalRepository::class);
$ledger = $app->container()->get(LedgerRepository::class);
$administrativeExpenses = $app->container()->get(AdministrativeExpenseRepository::class);
$businesses = $app->container()->get(BusinessRepository::class);
$socialAccounts = $app->container()->get(SocialAccountRepository::class);
$campaigns = $app->container()->get(CampaignRepository::class);

// This test flips global, shared state (suspended, budgets) -- capture it so it can be restored
// exactly, regardless of what it was before this ran, consistent with every other test that
// touches operational_settings.
$originalSuspended = $settings->isSuspended();
$originalDailyBudget = $settings->get('ai_daily_budget_cents', '0');
$originalTotalCapital = $settings->get('total_operating_capital_cents', '0');
$originalListeningEnabled = $settings->get('social_listening_enabled', 'false');
$originalPublicationEnabled = $settings->get('social_publication_enabled', 'false');
$originalOwnerTimezone = $settings->ownerTimezone();

$marker = 'admin-dashboard-test-' . bin2hex(random_bytes(8));
$clearAttempts = static function () use ($pdo): void {
    $pdo->exec("DELETE FROM admin_login_attempts WHERE ip_address = '127.0.0.1'");
};
$clearAttempts();

$password = 'correct horse battery staple';
$passwordHash = password_hash($password, PASSWORD_DEFAULT);

[$process, $port] = startAdminTestServer([
    'ADMIN_PASSWORD_HASH' => $passwordHash,
    'ADMIN_LOGIN_MAX_ATTEMPTS' => '5',
    'ADMIN_LOGIN_LOCKOUT_MINUTES' => '15',
    'ADMIN_SESSION_IDLE_MINUTES' => '30',
    'ADMIN_SESSION_ABSOLUTE_HOURS' => '12',
]);
$base = "http://127.0.0.1:{$port}";

$markerObjectiveId = null;

try {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_COOKIEFILE, '');

    $loginPage = adminTestRequest($ch, 'GET', "{$base}/admin/login");
    $csrf = adminTestExtractCsrf($loginPage['body']);
    adminTestRequest($ch, 'POST', "{$base}/admin/login", ['password' => $password, '_csrf' => $csrf]);

    // --- Seed one real, marked objective, so the Activity/Controls sections have at least one
    // predictable row to assert against, without needing to know everything else already on file. ---
    $markerObjectiveId = $objectives->create($marker, 7);

    // --- 1. Every page renders its own section, with the marker objective visible in both
    // Activity and Controls ---
    $pages = [
        'financials' => adminTestRequest($ch, 'GET', "{$base}/admin/financials"),
        'activity' => adminTestRequest($ch, 'GET', "{$base}/admin/activity"),
        'commerce' => adminTestRequest($ch, 'GET', "{$base}/admin/commerce"),
        'acquisition' => adminTestRequest($ch, 'GET', "{$base}/admin/acquisition"),
        'infrastructure' => adminTestRequest($ch, 'GET', "{$base}/admin/infrastructure"),
        'controls' => adminTestRequest($ch, 'GET', "{$base}/admin/controls"),
    ];
    foreach (['financials' => 'Financials', 'activity' => 'Activity', 'commerce' => 'Commerce', 'acquisition' => 'Acquisition', 'infrastructure' => 'Infrastructure', 'controls' => 'Controls'] as $page => $heading) {
        $check($pages[$page]['status'] === 200, "the {$heading} page loads once authenticated");
        $check(str_contains($pages[$page]['body'], "<h2>{$heading}</h2>"), "the {$page} page renders the {$heading} section");
    }
    $check(str_contains($pages['activity']['body'], $marker), 'the marker objective appears on the Activity page');
    $check(str_contains($pages['controls']['body'], $marker), 'the marker objective appears on the Controls page');

    // --- 1a. Financials: revenue/expense/net profit are LJHoliday's own business result --
    // ledger (excluding Shelfpress) plus AI inference plus administrative spend, each counted
    // exactly once, at sub-cent precision -- reproduced independently here from the same
    // repositories the controller itself reads, rather than asserting a hand-picked number
    // against a shared real database other tests also contribute to. ---
    $expectedLedgerTotals = $ledger->totalsExcludingSources(['shelfpress', 'provenance_disclosure']);
    $expectedRevenueCents = (float) $expectedLedgerTotals['revenue_cents'];
    $expectedExpenseCents = $proposals->costAllTimeCents()
        + (float) $expectedLedgerTotals['expense_cents']
        + $administrativeExpenses->summary()['total_cents'];
    $expectedNetCents = $expectedRevenueCents - $expectedExpenseCents;
    $check(
        str_contains($pages['financials']['body'], '$' . number_format($expectedExpenseCents / 100, 4)),
        'Expenses shown on the Financials page equal ledger (excluding Shelfpress) plus AI inference plus administrative spend, at 4-decimal precision',
    );
    $check(
        str_contains($pages['financials']['body'], '$' . number_format($expectedNetCents / 100, 4)),
        'Net profit shown on the Financials page is revenue minus that same expense figure, not a separate all-sources ledger total',
    );
    $check(
        str_contains($pages['financials']['body'], '$' . number_format($expectedRevenueCents / 100, 2)),
        'Revenue shown on the Financials page excludes Shelfpress, the unrelated reconciled business',
    );

    // --- 1b. Objectives: consecutive reasoning failures and the last failure reason are shown on
    // Activity, distinct from queue infrastructure failures shown on Infrastructure ---
    $pdo->prepare('UPDATE objectives SET consecutive_failure_count = ?, last_failure_reason = ? WHERE id = ?')
        ->execute([2, "{$marker}: simulated reasoning failure", $markerObjectiveId]);
    $activityWithFailures = adminTestRequest($ch, 'GET', "{$base}/admin/activity");
    $check(str_contains($activityWithFailures['body'], 'Consecutive reasoning failures'), 'the Objectives table has a consecutive-reasoning-failures column');
    $check(str_contains($activityWithFailures['body'], "{$marker}: simulated reasoning failure"), 'the real last failure reason for the marker objective is shown');
    $infrastructureWithFailures = adminTestRequest($ch, 'GET', "{$base}/admin/infrastructure");
    $check(str_contains($infrastructureWithFailures['body'], 'queue infrastructure'), 'the queue/dispatcher failed-tasks note is labeled distinctly from per-objective reasoning failures');
    $pdo->prepare('UPDATE objectives SET consecutive_failure_count = 0, last_failure_reason = NULL WHERE id = ?')->execute([$markerObjectiveId]);

    // --- 2. Suspend/resume, from the shared header, actually change the real setting, not just
    // the page's own claim about it, and redirect back to the page the owner was actually on ---
    $csrf2 = adminTestExtractCsrf($pages['financials']['body']);
    $settings->suspend(); // known starting state, regardless of what this installation had before
    $resumeResponse = adminTestRequest($ch, 'POST', "{$base}/admin/controls/resume", ['_csrf' => $csrf2, 'redirect_to' => '/admin/financials']);
    $check($resumeResponse['status'] === 302 && $resumeResponse['location'] === '/admin/financials', 'resume redirects back to the page the owner was on');
    $check($settings->isSuspended() === false, 'resume actually clears the real suspended setting');

    $afterResume = adminTestRequest($ch, 'GET', "{$base}/admin/activity");
    $csrf3 = adminTestExtractCsrf($afterResume['body']);
    $suspendResponse = adminTestRequest($ch, 'POST', "{$base}/admin/controls/suspend", ['_csrf' => $csrf3, 'redirect_to' => '/admin/activity']);
    $check($suspendResponse['status'] === 302 && $suspendResponse['location'] === '/admin/activity', 'suspend redirects back to the page the owner was on');
    $check($settings->isSuspended() === true, 'suspend actually sets the real suspended setting');

    $forgedRedirect = adminTestRequest($ch, 'POST', "{$base}/admin/controls/resume", ['_csrf' => $csrf3, 'redirect_to' => 'https://evil.example/']);
    $check($forgedRedirect['location'] === '/admin/controls', 'an unrecognized redirect_to is refused rather than followed, falling back to Controls');
    $settings->suspend();

    // --- 3. Budgets: a real numeric value is saved; a non-numeric one is ignored, not crashed on ---
    $afterSuspend = adminTestRequest($ch, 'GET', "{$base}/admin/controls");
    $csrf4 = adminTestExtractCsrf($afterSuspend['body']);
    $budgetResponse = adminTestRequest($ch, 'POST', "{$base}/admin/controls/budget", [
        '_csrf' => $csrf4,
        'ai_daily_budget_cents' => '123.4500',
        'total_operating_capital_cents' => 'not-a-number',
    ]);
    $check($budgetResponse['status'] === 302 && $budgetResponse['location'] === '/admin/controls', 'setting budgets redirects back to Controls');
    $check($settings->get('ai_daily_budget_cents') === '123.45', 'a real numeric daily budget is actually saved');
    $check($settings->get('total_operating_capital_cents') === $originalTotalCapital, 'a non-numeric budget value is ignored rather than corrupting the setting');

    // --- 3b. Display timezone: a real IANA identifier is saved; a bogus one is ignored ---
    $afterTimezonePage = adminTestRequest($ch, 'GET', "{$base}/admin/controls");
    $check(str_contains($afterTimezonePage['body'], '>America/Los_Angeles<'), 'the timezone control lists real IANA identifiers as options');
    $csrfTimezone = adminTestExtractCsrf($afterTimezonePage['body']);
    $timezoneResponse = adminTestRequest($ch, 'POST', "{$base}/admin/controls/timezone", [
        '_csrf' => $csrfTimezone,
        'owner_timezone' => 'America/Los_Angeles',
    ]);
    $check($timezoneResponse['status'] === 302 && $timezoneResponse['location'] === '/admin/controls', 'setting the timezone redirects back to Controls');
    $check($settings->ownerTimezone() === 'America/Los_Angeles', 'a real timezone identifier is actually saved');
    $afterRealTimezone = adminTestRequest($ch, 'GET', "{$base}/admin/controls");
    $csrfTimezone2 = adminTestExtractCsrf($afterRealTimezone['body']);
    adminTestRequest($ch, 'POST', "{$base}/admin/controls/timezone", [
        '_csrf' => $csrfTimezone2,
        'owner_timezone' => 'Not/A/Real/Zone',
    ]);
    $check($settings->ownerTimezone() === 'America/Los_Angeles', 'an unrecognized timezone is ignored rather than corrupting the setting');
    $check(str_contains($afterRealTimezone['body'], 'PST') || str_contains($afterRealTimezone['body'], 'PDT'), 'once set, the shared header clock actually renders in the chosen zone, on every page');

    // --- 4. Objectives: create, then update, the real row ---
    $afterBudget = adminTestRequest($ch, 'GET', "{$base}/admin/controls");
    $csrf5 = adminTestExtractCsrf($afterBudget['body']);
    $newMarker = $marker . '-created';
    $createResponse = adminTestRequest($ch, 'POST', "{$base}/admin/controls/objectives", [
        '_csrf' => $csrf5,
        'description' => $newMarker,
        'priority' => '2',
    ]);
    $check($createResponse['status'] === 302, 'creating an objective redirects back to Controls');
    $created = $pdo->prepare('SELECT id, priority FROM objectives WHERE description = ?');
    $created->execute([$newMarker]);
    $createdRow = $created->fetch();
    $check($createdRow !== false && (int) $createdRow['priority'] === 2, 'the new objective is actually created with the submitted priority');
    if ($createdRow !== false) {
        $pdo->prepare('DELETE FROM objectives WHERE id = ?')->execute([$createdRow['id']]);
    }

    $afterCreate = adminTestRequest($ch, 'GET', "{$base}/admin/controls");
    $csrf6 = adminTestExtractCsrf($afterCreate['body']);
    $updatedMarker = $marker . '-updated';
    $updateResponse = adminTestRequest($ch, 'POST', "{$base}/admin/controls/objectives/{$markerObjectiveId}", [
        '_csrf' => $csrf6,
        'description' => $updatedMarker,
        'status' => 'blocked',
        'priority' => '9',
    ]);
    $check($updateResponse['status'] === 302, 'updating an objective redirects back to Controls');
    $updated = $objectives->find($markerObjectiveId);
    $check(
        $updated !== null && $updated['description'] === $updatedMarker && $updated['status'] === 'blocked' && (int) $updated['priority'] === 9,
        'the real objective row is actually updated',
    );

    // --- 5. An invalid status is rejected rather than corrupting the row ---
    $afterUpdate = adminTestRequest($ch, 'GET', "{$base}/admin/controls");
    $csrf7 = adminTestExtractCsrf($afterUpdate['body']);
    adminTestRequest($ch, 'POST', "{$base}/admin/controls/objectives/{$markerObjectiveId}", [
        '_csrf' => $csrf7,
        'description' => $updatedMarker,
        'status' => 'not-a-real-status',
        'priority' => '9',
    ]);
    $stillValid = $objectives->find($markerObjectiveId);
    $check($stillValid['status'] === 'blocked', 'an invalid status value is refused, leaving the real row unchanged');

    // --- 6. Phase 12h: the Acquisition page's own controls actually change the real database ---
    $jj = $app->container()->get(\LjHoliday\App\Business\IdentityRepository::class)->findByEmail('jj@elonara.com');
    $testBusinessId = $businesses->create('admindashtest_' . bin2hex(random_bytes(4)), $marker, 'https://example.test');
    $testAccountId = $socialAccounts->create((int) $jj['id'], $testBusinessId, 'bluesky', $marker);
    $testCampaignId = $campaigns->create($testBusinessId, $markerObjectiveId, null, $marker, 'hypothesis', 'audience', ['bluesky'], null, [], 1000, 'criteria');
    $campaigns->activate($testCampaignId);

    $acquisitionPage = adminTestRequest($ch, 'GET', "{$base}/admin/acquisition");
    $check(str_contains($acquisitionPage['body'], $marker), 'a seeded business/account/campaign all appear on the Acquisition page');
    $csrfAcq = adminTestExtractCsrf($acquisitionPage['body']);

    // Toggle listening on, then off, verifying the page reflects each real state in turn.
    adminTestRequest($ch, 'POST', "{$base}/admin/acquisition/listening", ['_csrf' => $csrfAcq, 'enabled' => 'true']);
    $check($settings->isSocialListeningEnabled() === true, 'enabling social listening from the dashboard actually sets the real setting');
    $afterEnableListening = adminTestRequest($ch, 'GET', "{$base}/admin/acquisition");
    $csrfAcq2 = adminTestExtractCsrf($afterEnableListening['body']);
    adminTestRequest($ch, 'POST', "{$base}/admin/acquisition/listening", ['_csrf' => $csrfAcq2, 'enabled' => 'false']);
    $check($settings->isSocialListeningEnabled() === false, 'disabling it again from the dashboard actually clears the real setting');

    $afterListening = adminTestRequest($ch, 'GET', "{$base}/admin/acquisition");
    $csrfAcq3 = adminTestExtractCsrf($afterListening['body']);
    adminTestRequest($ch, 'POST', "{$base}/admin/acquisition/publication", ['_csrf' => $csrfAcq3, 'enabled' => 'true']);
    $check($settings->isSocialPublicationEnabled() === true, 'enabling social publication from the dashboard actually sets the real setting');
    $settings->set('social_publication_enabled', 'false');

    // Disable, then resume, the seeded account.
    $afterPublication = adminTestRequest($ch, 'GET', "{$base}/admin/acquisition");
    $csrfAcq4 = adminTestExtractCsrf($afterPublication['body']);
    adminTestRequest($ch, 'POST', "{$base}/admin/acquisition/accounts/{$testAccountId}/disable", ['_csrf' => $csrfAcq4]);
    $check($socialAccounts->find($testAccountId)['status'] === 'disabled', 'disabling an account from the dashboard actually disables the real row');
    $afterDisable = adminTestRequest($ch, 'GET', "{$base}/admin/acquisition");
    $csrfAcq5 = adminTestExtractCsrf($afterDisable['body']);
    adminTestRequest($ch, 'POST', "{$base}/admin/acquisition/accounts/{$testAccountId}/resume", ['_csrf' => $csrfAcq5]);
    $check($socialAccounts->find($testAccountId)['status'] === 'needs_reauth', 'resuming a disabled account from the dashboard actually resumes the real row');

    // Pause, then terminate, the seeded campaign.
    $afterResume = adminTestRequest($ch, 'GET', "{$base}/admin/acquisition");
    $csrfAcq6 = adminTestExtractCsrf($afterResume['body']);
    adminTestRequest($ch, 'POST', "{$base}/admin/acquisition/campaigns/{$testCampaignId}/pause", ['_csrf' => $csrfAcq6]);
    $check($campaigns->find($testCampaignId)['status'] === 'paused', 'pausing a campaign from the dashboard actually pauses the real row');
    $afterPause = adminTestRequest($ch, 'GET', "{$base}/admin/acquisition");
    $csrfAcq7 = adminTestExtractCsrf($afterPause['body']);
    adminTestRequest($ch, 'POST', "{$base}/admin/acquisition/campaigns/{$testCampaignId}/terminate", ['_csrf' => $csrfAcq7]);
    $check($campaigns->find($testCampaignId)['status'] === 'terminated', 'terminating a campaign from the dashboard actually terminates the real row');

    // A second terminate attempt (already terminated) is refused silently, not a 500.
    $afterTerminate = adminTestRequest($ch, 'GET', "{$base}/admin/acquisition");
    $csrfAcq8 = adminTestExtractCsrf($afterTerminate['body']);
    $doubleTerminate = adminTestRequest($ch, 'POST', "{$base}/admin/acquisition/campaigns/{$testCampaignId}/terminate", ['_csrf' => $csrfAcq8]);
    $check($doubleTerminate['status'] === 302, 'terminating an already-terminated campaign redirects rather than erroring');
} finally {
    proc_terminate($process);
    $clearAttempts();
    // Campaigns reference objectives by foreign key -- deleted before the objective itself.
    if (isset($testCampaignId)) {
        $pdo->prepare('DELETE FROM campaign_social_accounts WHERE campaign_id = ?')->execute([$testCampaignId]);
        $pdo->prepare('DELETE FROM campaigns WHERE id = ?')->execute([$testCampaignId]);
    }
    if (isset($testAccountId)) {
        $pdo->prepare('DELETE FROM social_accounts WHERE id = ?')->execute([$testAccountId]);
    }
    if (isset($testBusinessId)) {
        $pdo->prepare('DELETE FROM businesses WHERE id = ?')->execute([$testBusinessId]);
    }
    if ($markerObjectiveId !== null) {
        $pdo->prepare('DELETE FROM objectives WHERE id = ?')->execute([$markerObjectiveId]);
    }
    $pdo->prepare('DELETE FROM objectives WHERE description LIKE ?')->execute([$marker . '%']);
    if ($originalSuspended) {
        $settings->suspend();
    } else {
        $settings->resume();
    }
    $settings->set('ai_daily_budget_cents', $originalDailyBudget);
    $settings->set('total_operating_capital_cents', $originalTotalCapital);
    $settings->set('social_listening_enabled', $originalListeningEnabled);
    $settings->set('social_publication_enabled', $originalPublicationEnabled);
    $settings->setOwnerTimezone($originalOwnerTimezone);
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Admin dashboard tests passed.\n");
