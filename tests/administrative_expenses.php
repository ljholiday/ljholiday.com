<?php

declare(strict_types=1);

/**
 * Exercises the administrative-expense accounting added to reconcile a billable provider call
 * made outside any agent_proposals task (bin/console model:diagnostic, administrative:record)
 * against total_operating_capital_cents, without ever fabricating an agent_proposals row for
 * it. Covers: the estimate/confirm lifecycle and its sub-cent precision, the ceiling-check
 * integration in AgentService (CommercialResearchService applies the identical formula, read
 * directly in its own source), and the model:diagnostic/administrative:record CLI commands
 * themselves end to end, against a real loopback fixture.
 */

use LjHoliday\App\Agent\ModelRouter;
use LjHoliday\App\Agent\ModelTier;
use LjHoliday\App\Business\AdministrativeExpenseRepository;
use LjHoliday\App\Business\OperationalSettings;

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

$fixtureDir = sys_get_temp_dir() . '/ljholiday-administrative-expenses-' . bin2hex(random_bytes(8));
mkdir($fixtureDir);
$port = $findPort();
$fixtureProcess = proc_open(
    ['php', '-S', "127.0.0.1:{$port}", '-t', __DIR__ . '/fixtures', __DIR__ . '/fixtures/anthropic-server.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    null,
    ['LJHOLIDAY_FIXTURE_DIR' => $fixtureDir],
);
if (!is_resource($fixtureProcess)) {
    fwrite(STDERR, "Could not start the fixture server.\n");
    exit(1);
}
$waitForPort($port);

// Legacy single-model env vars, read by config/config.php's frontier-tier fallback -- the
// same mechanism bin/console itself resolves frontier through when run as a subprocess below.
$_ENV['AI_API_KEY'] = 'sk-ant-fixture';
$_ENV['AI_API_BASE'] = "http://127.0.0.1:{$port}";
$_ENV['AI_MODEL'] = 'claude-test-fixture';
$_ENV['AI_INPUT_PRICE_CENTS_PER_1K'] = '1.5';
$_ENV['AI_OUTPUT_PRICE_CENTS_PER_1K'] = '2.5';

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

$respond = static function (array $response, int $status = 200) use ($fixtureDir): void {
    file_put_contents($fixtureDir . '/response.json', json_encode($response, JSON_THROW_ON_ERROR));
    file_put_contents($fixtureDir . '/status.txt', (string) $status);
};
$proposalResponse = static function (array $proposal, int $inputTokens = 100, int $outputTokens = 50): array {
    return [
        'model' => 'claude-test-fixture',
        'content' => [['type' => 'text', 'text' => json_encode($proposal, JSON_THROW_ON_ERROR)]],
        'usage' => ['input_tokens' => $inputTokens, 'output_tokens' => $outputTokens],
        'stop_reason' => 'end_turn',
    ];
};

$settings = $app->container()->get(OperationalSettings::class);
$administrativeExpenses = $app->container()->get(AdministrativeExpenseRepository::class);

$originalSuspended = $settings->isSuspended();
$originalDailyBudget = $settings->get('ai_daily_budget_cents', '0');
$originalTotalCapital = $settings->get('total_operating_capital_cents', '0');
$baselineExpenseId = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM administrative_expenses')->fetchColumn();
$settings->resume();
$settings->set('ai_daily_budget_cents', '100000');

$cleanup = static function () use ($pdo, $baselineExpenseId, $settings, $originalSuspended, $originalDailyBudget, $originalTotalCapital): void {
    $pdo->prepare('DELETE FROM administrative_expenses WHERE id > ?')->execute([$baselineExpenseId]);
    $pdo->prepare("DELETE FROM agent_proposals WHERE task_type = 'test.administrative-expenses'")->execute();
    $settings->set('ai_daily_budget_cents', $originalDailyBudget);
    $settings->set('total_operating_capital_cents', $originalTotalCapital);
    if ($originalSuspended) {
        $settings->suspend();
    } else {
        $settings->resume();
    }
};

try {
    // --- 1. recordEstimated()/confirm(): the lifecycle a live diagnostic call goes through ---
    $baselineTotal = $administrativeExpenses->totalCents();
    $id1 = $administrativeExpenses->recordEstimated('openai', null, 'test: worst-case reservation', 9.1234);
    $afterEstimate = $administrativeExpenses->recent(1)[0];
    $check((int) $afterEstimate['id'] === $id1, 'recordEstimated() returns the new row\'s real id');
    $check($afterEstimate['status'] === 'estimated', 'a freshly recorded call is estimated, not confirmed, until its real outcome is known');
    $check(abs((float) $afterEstimate['cost_cents'] - 9.1234) < 0.00005, 'the worst-case estimate is stored at full sub-cent precision');
    $check(abs($administrativeExpenses->totalCents() - $baselineTotal - 9.1234) < 0.00005, 'an unconfirmed estimate still counts toward the running total, the same discipline an unsettled agent_proposals reservation already uses');

    $administrativeExpenses->confirm($id1, 0.4237, 630, 35);
    $afterConfirm = $administrativeExpenses->recent(1)[0];
    $check($afterConfirm['status'] === 'confirmed', 'confirm() settles the reservation to confirmed');
    $check(abs((float) $afterConfirm['cost_cents'] - 0.4237) < 0.00005, 'confirm() replaces the worst-case estimate with the real sub-cent charge, not a rounded figure');
    $check((int) $afterConfirm['prompt_tokens'] === 630 && (int) $afterConfirm['completion_tokens'] === 35, 'confirm() records the real token accounting');
    $check(abs($administrativeExpenses->totalCents() - $baselineTotal - 0.4237) < 0.00005, 'the running total reflects the confirmed figure, not the original estimate');

    $confirmThrew = false;
    try {
        $administrativeExpenses->confirm(999999999, 1.0);
    } catch (DomainException) {
        $confirmThrew = true;
    }
    $check($confirmThrew, 'confirming a nonexistent administrative expense is refused rather than silently doing nothing');

    // --- 2. recordConfirmed(): reconciling a call that already happened, with no estimate phase ---
    $id2 = $administrativeExpenses->recordConfirmed('openai', 'gpt-5.6-sol', 'test: already-incurred reconciliation', 0.42, 630, 35);
    $reconciled = $administrativeExpenses->find($id2);
    $check($reconciled !== null, 'recordConfirmed() creates a findable row');
    $check($reconciled['status'] === 'confirmed', 'a reconciled, already-known charge is recorded directly as confirmed, never passing through estimated');
    $check($reconciled['model'] === 'gpt-5.6-sol', 'the model is recorded when known');
    $check(abs($administrativeExpenses->totalCents() - $baselineTotal - 0.4237 - 0.42) < 0.00005, 'both confirmed rows together make up the running total');

    $summary = $administrativeExpenses->summary();
    $check($summary['confirmed_count'] >= 2, 'summary() counts confirmed rows');
    $check(abs($summary['total_cents'] - $administrativeExpenses->totalCents()) < 0.00005, 'summary()\'s total agrees with totalCents()');

    // --- 3. The central safety property: an administrative expense counts against
    // total_operating_capital_cents exactly like an agent_proposals row already does, so it
    // can actually block further AI spending once the ceiling is reached. ---
    $proposals = $app->container()->get(\LjHoliday\App\Agent\AgentProposalRepository::class);
    $ledgerExpenseCents = (float) $app->container()->get(\LjHoliday\App\Business\LedgerRepository::class)->totalsExcludingSources(['shelfpress', 'provenance_disclosure'])['expense_cents'];
    $committedBeforeTest = $proposals->costAllTimeCents() + $ledgerExpenseCents + $administrativeExpenses->totalCents();

    $provider = $app->container()->get(ModelRouter::class)->clientFor(ModelTier::Frontier);
    $estimate = $provider->estimateMaxCostCents('Take an action.', []);

    // Headroom covers the already-committed total exactly, plus a sliver -- not enough for
    // the call's own worst-case estimate once a fresh 2-cent administrative charge also lands.
    $settings->set('total_operating_capital_cents', (string) ($committedBeforeTest + 2.0 + $estimate * 0.1));
    $administrativeExpenses->recordConfirmed('openai', 'gpt-5.6-sol', 'test: tightens the ceiling', 2.0);

    $agent = $app->container()->get(\LjHoliday\App\Agent\AgentService::class);
    $blockedByAdministrativeSpend = false;
    try {
        $agent->act('test.administrative-expenses', 'Take an action.', []);
    } catch (DomainException) {
        $blockedByAdministrativeSpend = true;
    }
    $check($blockedByAdministrativeSpend, 'an agent call is refused once administrative expenses alone have used up the remaining operating-capital headroom');

    // With the ceiling given ample headroom instead, the identical call succeeds -- isolating
    // that the administrative total, not something else, was the deciding factor above.
    $settings->set('total_operating_capital_cents', (string) ($committedBeforeTest + 1000));
    $respond($proposalResponse(['action_type' => 'note', 'action_payload' => ['summary' => 'ok'], 'rationale' => 'n/a']));
    $result = $agent->act('test.administrative-expenses', 'Take an action.', []);
    $check($result['status'] === 'executed', 'the same call succeeds once the ceiling has real headroom, confirming the administrative total was what was binding above');

    // --- 4. bin/console administrative:record end to end ---
    $countBeforeCli = (int) $pdo->query('SELECT COUNT(*) FROM administrative_expenses')->fetchColumn();
    $run = static function (array $args): array {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/console', ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__),
            $_ENV,
        );
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        return [$exit, $stdout, $stderr];
    };

    [$exit, $stdout] = $run(['administrative:record', 'openai', 'gpt-5.6-sol', '0.4200', 'cli reconciliation test', '630', '35']);
    $check($exit === 0, 'administrative:record exits cleanly');
    $check(str_contains($stdout, 'Recorded administrative expense #'), 'administrative:record reports the new row\'s id');
    $cliRecorded = $administrativeExpenses->recent(1)[0];
    $check($cliRecorded['provider'] === 'openai' && $cliRecorded['model'] === 'gpt-5.6-sol' && abs((float) $cliRecorded['cost_cents'] - 0.42) < 0.00005, 'administrative:record persists exactly the values given on the command line');
    $check((int) $pdo->query('SELECT COUNT(*) FROM administrative_expenses')->fetchColumn() === $countBeforeCli + 1, 'administrative:record creates exactly one row');

    [$exitUsage] = $run(['administrative:record', 'openai']);
    $check($exitUsage === 64, 'administrative:record reports a usage error when required arguments are missing');

    // --- 5. bin/console model:diagnostic end to end, against the real loopback fixture ---
    $settings->set('total_operating_capital_cents', (string) ($committedBeforeTest + 1000)); // ample headroom for this section
    $countBeforeDiagnostic = (int) $pdo->query('SELECT COUNT(*) FROM administrative_expenses')->fetchColumn();

    [$exitTooLow, $stdoutTooLow] = $run(['model:diagnostic', 'frontier', '0.0001', 'Take the simplest possible action.']);
    $check($exitTooLow === 1, 'model:diagnostic refuses when the worst-case estimate exceeds the given cap');
    $check(str_contains($stdoutTooLow, 'worst-case estimate'), 'model:diagnostic reports its worst-case estimate before refusing');
    $check((int) $pdo->query('SELECT COUNT(*) FROM administrative_expenses')->fetchColumn() === $countBeforeDiagnostic, 'a call refused for exceeding its cap is never recorded at all -- there is nothing to settle');

    $respond($proposalResponse(['action_type' => 'note', 'action_payload' => ['summary' => 'diagnostic ok'], 'rationale' => 'n/a']));
    [$exitOk, $stdoutOk] = $run(['model:diagnostic', 'frontier', '50', 'Take the simplest possible action.']);
    $check($exitOk === 0, 'model:diagnostic succeeds against a real (fixture) provider response');
    $check(str_contains($stdoutOk, 'authentication succeeded') && str_contains($stdoutOk, 'actual cost:'), 'model:diagnostic reports authentication and actual cost');
    $check(str_contains($stdoutOk, 'not executed'), 'model:diagnostic never claims to have executed the proposed action');
    $diagnosticRow = $administrativeExpenses->recent(1)[0];
    $check($diagnosticRow['status'] === 'confirmed' && (float) $diagnosticRow['cost_cents'] > 0, 'a successful diagnostic call is recorded as confirmed at its real reported cost');

    $respond(['model' => 'claude-test-fixture', 'content' => [['type' => 'text', 'text' => 'not json at all']], 'usage' => ['input_tokens' => 10, 'output_tokens' => 5], 'stop_reason' => 'end_turn']);
    [$exitMalformed, , $stderrMalformed] = $run(['model:diagnostic', 'frontier', '50', 'Take the simplest possible action.']);
    $check($exitMalformed === 1, 'model:diagnostic fails when the provider reply does not parse as a valid proposal');
    $check(str_contains($stderrMalformed, 'recorded as administrative expense'), 'a malformed-but-billed reply is still confirmed at its real incurred cost, not left at its worst-case estimate or silently dropped');
    $malformedRow = $administrativeExpenses->recent(1)[0];
    $check($malformedRow['status'] === 'confirmed' && (float) $malformedRow['cost_cents'] > 0, 'the provider still billed for a malformed reply, and that real cost is what gets confirmed');

    [$exitUnknownTier] = $run(['model:diagnostic', 'not-a-real-tier', '50', 'x']);
    $check($exitUnknownTier === 64, 'model:diagnostic rejects an unknown tier name');
} finally {
    $cleanup();
    proc_terminate($fixtureProcess);
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Administrative expense accounting tests passed.\n");
