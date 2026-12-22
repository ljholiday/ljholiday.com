<?php

declare(strict_types=1);

use LjHoliday\App\Agent\AgentProposalRepository;
use LjHoliday\App\Agent\ObjectiveRepository;
use LjHoliday\App\Business\AdministrativeExpenseRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;

/**
 * Exercises the admin dashboard's content and controls end to end, against a real local HTTP
 * server (startAdminTestServer(), tests/support.php) -- see tests/admin_auth.php for why.
 * Covers every section rendering real data (one marker objective created for this test), and
 * every control action (suspend/resume, budgets, objective create/update) actually changing the
 * real database, not just returning a plausible-looking response.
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

// This test flips global, shared state (suspended, budgets) -- capture it so it can be restored
// exactly, regardless of what it was before this ran, consistent with every other test that
// touches operational_settings.
$originalSuspended = $settings->isSuspended();
$originalDailyBudget = $settings->get('ai_daily_budget_cents', '0');
$originalTotalCapital = $settings->get('total_operating_capital_cents', '0');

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

    // --- 1. Every section renders, with the marker objective visible in both Activity and Controls ---
    $dashboard = adminTestRequest($ch, 'GET', "{$base}/admin");
    $check($dashboard['status'] === 200, 'the dashboard loads once authenticated');
    foreach (['Financials', 'Activity', 'Commerce', 'Infrastructure', 'Controls'] as $heading) {
        $check(str_contains($dashboard['body'], "<h2>{$heading}</h2>"), "the dashboard renders the {$heading} section");
    }
    $check(substr_count($dashboard['body'], $marker) >= 2, 'the marker objective appears in both the Activity and Controls sections');

    // --- 1a. Financials: revenue/expense/net profit are LJHoliday's own business result --
    // ledger (excluding Shelfpress) plus AI inference plus administrative spend, each counted
    // exactly once, at sub-cent precision -- reproduced independently here from the same
    // repositories the controller itself reads, rather than asserting a hand-picked number
    // against a shared real database other tests also contribute to. ---
    $expectedLedgerTotals = $ledger->totalsExcludingSource('shelfpress');
    $expectedRevenueCents = (float) $expectedLedgerTotals['revenue_cents'];
    $expectedExpenseCents = $proposals->costAllTimeCents()
        + (float) $expectedLedgerTotals['expense_cents']
        + $administrativeExpenses->summary()['total_cents'];
    $expectedNetCents = $expectedRevenueCents - $expectedExpenseCents;
    $check(
        str_contains($dashboard['body'], '$' . number_format($expectedExpenseCents / 100, 4)),
        'Expenses shown on the dashboard equal ledger (excluding Shelfpress) plus AI inference plus administrative spend, at 4-decimal precision',
    );
    $check(
        str_contains($dashboard['body'], '$' . number_format($expectedNetCents / 100, 4)),
        'Net profit shown on the dashboard is revenue minus that same expense figure, not a separate all-sources ledger total',
    );
    $check(
        str_contains($dashboard['body'], '$' . number_format($expectedRevenueCents / 100, 2)),
        'Revenue shown on the dashboard excludes Shelfpress, the unrelated reconciled business',
    );

    // --- 1b. Objectives: consecutive reasoning failures and the last failure reason are shown,
    // distinct from queue infrastructure failures ---
    $pdo->prepare('UPDATE objectives SET consecutive_failure_count = ?, last_failure_reason = ? WHERE id = ?')
        ->execute([2, "{$marker}: simulated reasoning failure", $markerObjectiveId]);
    $withFailures = adminTestRequest($ch, 'GET', "{$base}/admin");
    $check(str_contains($withFailures['body'], 'Consecutive reasoning failures'), 'the Objectives table has a consecutive-reasoning-failures column');
    $check(str_contains($withFailures['body'], "{$marker}: simulated reasoning failure"), 'the real last failure reason for the marker objective is shown');
    $check(str_contains($withFailures['body'], 'queue infrastructure'), 'the queue/dispatcher failed-tasks table is labeled distinctly from per-objective reasoning failures');
    $pdo->prepare('UPDATE objectives SET consecutive_failure_count = 0, last_failure_reason = NULL WHERE id = ?')->execute([$markerObjectiveId]);

    // --- 2. Suspend/resume actually change the real setting, not just the page's own claim about it ---
    $csrf2 = adminTestExtractCsrf($dashboard['body']);
    $settings->suspend(); // known starting state, regardless of what this installation had before
    $resumeResponse = adminTestRequest($ch, 'POST', "{$base}/admin/controls/resume", ['_csrf' => $csrf2]);
    $check($resumeResponse['status'] === 302 && $resumeResponse['location'] === '/admin', 'resume redirects back to the dashboard');
    $check($settings->isSuspended() === false, 'resume actually clears the real suspended setting');

    $afterResume = adminTestRequest($ch, 'GET', "{$base}/admin");
    $csrf3 = adminTestExtractCsrf($afterResume['body']);
    $suspendResponse = adminTestRequest($ch, 'POST', "{$base}/admin/controls/suspend", ['_csrf' => $csrf3]);
    $check($suspendResponse['status'] === 302, 'suspend redirects back to the dashboard');
    $check($settings->isSuspended() === true, 'suspend actually sets the real suspended setting');

    // --- 3. Budgets: a real numeric value is saved; a non-numeric one is ignored, not crashed on ---
    $afterSuspend = adminTestRequest($ch, 'GET', "{$base}/admin");
    $csrf4 = adminTestExtractCsrf($afterSuspend['body']);
    $budgetResponse = adminTestRequest($ch, 'POST', "{$base}/admin/controls/budget", [
        '_csrf' => $csrf4,
        'ai_daily_budget_cents' => '123.4500',
        'total_operating_capital_cents' => 'not-a-number',
    ]);
    $check($budgetResponse['status'] === 302, 'setting budgets redirects back to the dashboard');
    $check($settings->get('ai_daily_budget_cents') === '123.45', 'a real numeric daily budget is actually saved');
    $check($settings->get('total_operating_capital_cents') === $originalTotalCapital, 'a non-numeric budget value is ignored rather than corrupting the setting');

    // --- 4. Objectives: create, then update, the real row ---
    $afterBudget = adminTestRequest($ch, 'GET', "{$base}/admin");
    $csrf5 = adminTestExtractCsrf($afterBudget['body']);
    $newMarker = $marker . '-created';
    $createResponse = adminTestRequest($ch, 'POST', "{$base}/admin/controls/objectives", [
        '_csrf' => $csrf5,
        'description' => $newMarker,
        'priority' => '2',
    ]);
    $check($createResponse['status'] === 302, 'creating an objective redirects back to the dashboard');
    $created = $pdo->prepare('SELECT id, priority FROM objectives WHERE description = ?');
    $created->execute([$newMarker]);
    $createdRow = $created->fetch();
    $check($createdRow !== false && (int) $createdRow['priority'] === 2, 'the new objective is actually created with the submitted priority');
    if ($createdRow !== false) {
        $pdo->prepare('DELETE FROM objectives WHERE id = ?')->execute([$createdRow['id']]);
    }

    $afterCreate = adminTestRequest($ch, 'GET', "{$base}/admin");
    $csrf6 = adminTestExtractCsrf($afterCreate['body']);
    $updatedMarker = $marker . '-updated';
    $updateResponse = adminTestRequest($ch, 'POST', "{$base}/admin/controls/objectives/{$markerObjectiveId}", [
        '_csrf' => $csrf6,
        'description' => $updatedMarker,
        'status' => 'blocked',
        'priority' => '9',
    ]);
    $check($updateResponse['status'] === 302, 'updating an objective redirects back to the dashboard');
    $updated = $objectives->find($markerObjectiveId);
    $check(
        $updated !== null && $updated['description'] === $updatedMarker && $updated['status'] === 'blocked' && (int) $updated['priority'] === 9,
        'the real objective row is actually updated',
    );

    // --- 5. An invalid status is rejected rather than corrupting the row ---
    $afterUpdate = adminTestRequest($ch, 'GET', "{$base}/admin");
    $csrf7 = adminTestExtractCsrf($afterUpdate['body']);
    adminTestRequest($ch, 'POST', "{$base}/admin/controls/objectives/{$markerObjectiveId}", [
        '_csrf' => $csrf7,
        'description' => $updatedMarker,
        'status' => 'not-a-real-status',
        'priority' => '9',
    ]);
    $stillValid = $objectives->find($markerObjectiveId);
    $check($stillValid['status'] === 'blocked', 'an invalid status value is refused, leaving the real row unchanged');
} finally {
    proc_terminate($process);
    $clearAttempts();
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
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Admin dashboard tests passed.\n");
