<?php

declare(strict_types=1);

/**
 * Exercises Phase 12f's Provenance Disclosure reconciliation against the real ljholiday
 * database and a loopback Stripe fixture (no network access, no real Stripe account, and no
 * connection at all to the real Provenance Disclosure application, which has no database of
 * its own to connect to). Fixture payment intents are written directly as files, standing in
 * for transactions Provenance Disclosure already created in its own, separately configured
 * Stripe account: LJHoliday only ever reads them. Covers: reconciliation disabled by default
 * makes no Stripe request and logs nothing, identifying a Provenance Disclosure transaction by
 * its existing metadata, recording revenue/fee/refund history idempotently, ignoring a
 * transaction that is not Provenance Disclosure's, attribution via an incoming referral token,
 * the scheduled sweep's watermark, and excluding Provenance Disclosure's reconciled history
 * from the agent's own operating-capital ceiling.
 */

$fixtureDir = sys_get_temp_dir() . '/ljholiday-provenance-disclosure-test-' . bin2hex(random_bytes(8));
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
    fwrite(STDERR, "Could not find a free loopback port for the Stripe fixture.\n");
    exit(1);
}

$fixtureProcess = proc_open(
    ['php', '-S', "127.0.0.1:{$port}", '-t', __DIR__ . '/fixtures', __DIR__ . '/fixtures/stripe-server.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    null,
    ['LJHOLIDAY_FIXTURE_DIR' => $fixtureDir],
);
if (!is_resource($fixtureProcess)) {
    fwrite(STDERR, "Could not start the Stripe fixture server.\n");
    exit(1);
}

$deadline = microtime(true) + 5;
while (microtime(true) < $deadline && !@fsockopen('127.0.0.1', $port)) {
    usleep(50_000);
}

$_ENV['PROVENANCE_DISCLOSURE_STRIPE_SECRET_KEY'] = 'sk_test_fixture';
$_ENV['PROVENANCE_DISCLOSURE_STRIPE_MOCK_URL'] = "http://127.0.0.1:{$port}";

use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\BusinessRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\ReferralRepository;
use LjHoliday\App\Commerce\ProvenanceDisclosureReconciliationService;
use LjHoliday\App\Tasks\Dispatcher;
use LjHoliday\App\Tasks\Handlers\ReconcileProvenanceDisclosureHandler;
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

$writeIntent = static function (array $overrides) use ($fixtureDir): array {
    $intent = array_replace_recursive([
        'id' => 'pi_provdisc' . bin2hex(random_bytes(6)),
        'object' => 'payment_intent',
        'status' => 'succeeded',
        'currency' => 'usd',
        'created' => time(),
        'metadata' => ['store_product' => 'provenance_disclosure_v1'],
        'latest_charge' => [
            'object' => 'charge',
            'amount' => 2900,
            'amount_refunded' => 0,
            'disputed' => false,
            'balance_transaction' => ['object' => 'balance_transaction', 'fee' => 115, 'net' => 2785],
        ],
    ], $overrides);
    file_put_contents($fixtureDir . '/' . $intent['id'] . '.json', json_encode($intent, JSON_THROW_ON_ERROR));

    return $intent;
};

$settings = $app->container()->get(OperationalSettings::class);
$originalTotalCapital = $settings->get('total_operating_capital_cents', '0');
$originalWatermark = $settings->get('provenance_disclosure_reconciled_until', '0');
$originalReconciliationEnabled = $settings->get('provenance_disclosure_reconciliation_enabled', 'false');

$createdReferralIds = [];
$cleanupData = static function () use ($pdo, &$createdReferralIds): void {
    $pdo->prepare(
        "DELETE FROM referral_conversions WHERE ledger_entry_id IN
         (SELECT id FROM ledger_entries WHERE external_reference LIKE 'provenance_disclosure:%')",
    )->execute();
    foreach ($createdReferralIds as $id) {
        $pdo->prepare('DELETE FROM referrals WHERE id = ?')->execute([$id]);
    }
    $createdReferralIds = [];
    $pdo->prepare("DELETE FROM ledger_entries WHERE external_reference LIKE 'provenance_disclosure:%'")->execute();
};
$cleanup = static function () use (
    $cleanupData, $fixtureDir, $fixtureProcess, $settings, $originalTotalCapital, $originalWatermark,
    $originalReconciliationEnabled,
): void {
    $cleanupData();
    $settings->set('total_operating_capital_cents', (string) $originalTotalCapital);
    $settings->set('provenance_disclosure_reconciled_until', (string) $originalWatermark);
    $settings->set('provenance_disclosure_reconciliation_enabled', (string) $originalReconciliationEnabled);

    if (is_resource($fixtureProcess)) {
        proc_terminate($fixtureProcess);
        proc_close($fixtureProcess);
    }
    array_map('unlink', glob($fixtureDir . '/*') ?: []);
    @rmdir($fixtureDir);
};

$cleanupData();

try {
    $reconciliation = $app->container()->get(ProvenanceDisclosureReconciliationService::class);
    $ledger = $app->container()->get(LedgerRepository::class);
    $queue = $app->container()->get(TaskQueue::class);
    $activity = $app->container()->get(ActivityLog::class);
    $businesses = $app->container()->get(BusinessRepository::class);
    $referralsRepo = $app->container()->get(ReferralRepository::class);

    // --- Disabled by default: no Stripe request, no log entry, still re-enqueues itself ---
    $settings->set('provenance_disclosure_reconciliation_enabled', 'false');
    $check($settings->isProvenanceDisclosureReconciliationEnabled() === false, 'Provenance Disclosure reconciliation is disabled by default');
    $disabledIntent = $writeIntent([]);
    $watermarkBeforeDisabled = $settings->get('provenance_disclosure_reconciled_until', '0');
    $activityCountBefore = (int) $pdo->query("SELECT COUNT(*) FROM activity_log WHERE category = 'commerce'")->fetchColumn();
    $pendingBeforeDisabled = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE task_type = 'provenance_disclosure.reconcile' AND status = 'pending'")->fetchColumn();
    $pdHandler = $app->container()->get(ReconcileProvenanceDisclosureHandler::class);
    $pdHandler->handle([]);
    $check($settings->get('provenance_disclosure_reconciled_until', '0') === $watermarkBeforeDisabled, 'a disabled sweep never advances its watermark -- it never ran');
    $activityCountAfter = (int) $pdo->query("SELECT COUNT(*) FROM activity_log WHERE category = 'commerce'")->fetchColumn();
    $check($activityCountAfter === $activityCountBefore, 'a disabled sweep logs nothing, not even a routine warning');
    $pendingAfterDisabled = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE task_type = 'provenance_disclosure.reconcile' AND status = 'pending'")->fetchColumn();
    $check($pendingAfterDisabled === $pendingBeforeDisabled + 1, 'a disabled sweep still re-enqueues its own next run, so enabling it later takes effect without a redeploy');
    $disabledLedgerRow = $pdo->prepare('SELECT * FROM ledger_entries WHERE external_reference = ?');
    $disabledLedgerRow->execute(['provenance_disclosure:' . $disabledIntent['id']]);
    $check($disabledLedgerRow->fetch() === false, 'a disabled sweep makes no Stripe request and records nothing, even though a matching transaction exists');
    $pdo->prepare("DELETE FROM tasks WHERE task_type = 'provenance_disclosure.reconcile' AND status = 'pending' ORDER BY id DESC LIMIT 1")->execute();
    array_map('unlink', glob($fixtureDir . '/pi_*.json') ?: []);

    // --- The manual provenance_disclosure:reconcile command respects the same disabled
    // setting as the scheduled sweep: a CLI invocation is never a bypass of it ---
    $runReconcileCommand = static function (string $paymentIntentId) use ($port): array {
        $env = $_ENV;
        $env['PROVENANCE_DISCLOSURE_STRIPE_MOCK_URL'] = "http://127.0.0.1:{$port}";
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/console', 'provenance_disclosure:reconcile', $paymentIntentId],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__),
            $env,
        );
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        return [$exit, $stdout, $stderr];
    };

    $settings->set('provenance_disclosure_reconciliation_enabled', 'false');
    $commandIntent = $writeIntent([]);
    [$exit, $stdout, $stderr] = $runReconcileCommand($commandIntent['id']);
    $check($exit !== 0, 'the manual command refuses while reconciliation is disabled, exiting non-zero');
    $check(str_contains($stderr, 'provenance_disclosure_reconciliation_enabled'), 'the manual command explains why it refused');
    $commandLedgerRowDisabled = $pdo->prepare('SELECT * FROM ledger_entries WHERE external_reference = ?');
    $commandLedgerRowDisabled->execute(['provenance_disclosure:' . $commandIntent['id']]);
    $check($commandLedgerRowDisabled->fetch() === false, 'the manual command makes no Stripe request and records nothing while disabled');

    $settings->set('provenance_disclosure_reconciliation_enabled', 'true');
    [$exit, $stdout, $stderr] = $runReconcileCommand($commandIntent['id']);
    $check($exit === 0, 'the manual command succeeds once reconciliation is explicitly enabled');
    $commandLedgerRowEnabled = $pdo->prepare('SELECT * FROM ledger_entries WHERE external_reference = ?');
    $commandLedgerRowEnabled->execute(['provenance_disclosure:' . $commandIntent['id']]);
    $check($commandLedgerRowEnabled->fetch() !== false, 'the manual command actually reconciles the transaction once enabled');
    $settings->set('provenance_disclosure_reconciliation_enabled', 'false');
    $pdo->prepare('DELETE FROM ledger_entries WHERE external_reference LIKE ?')->execute(['provenance_disclosure:' . $commandIntent['id'] . '%']);
    array_map('unlink', glob($fixtureDir . '/pi_*.json') ?: []);

    // --- A Provenance Disclosure transaction is identified by its existing metadata alone ---
    $intent = $writeIntent([]);
    $matched = $reconciliation->reconcileOne($intent['id']);
    $check($matched === true, 'a payment intent tagged store_product=provenance_disclosure_v1 is recognized as Provenance Disclosure\'s');

    $revenueRow = $pdo->prepare('SELECT * FROM ledger_entries WHERE external_reference = ?');
    $revenueRow->execute(['provenance_disclosure:' . $intent['id']]);
    $revenue = $revenueRow->fetch();
    $check($revenue !== false && (int) $revenue['amount_cents'] === 2900 && $revenue['entry_type'] === 'revenue' && $revenue['source'] === 'provenance_disclosure', 'the gross charge is recorded as Provenance-Disclosure-sourced revenue');
    $check($revenue !== false && $revenue['product_id'] === null, 'a Provenance Disclosure sale is attributed to no LJHoliday product -- no competing record is created');

    $feeRow = $pdo->prepare('SELECT * FROM ledger_entries WHERE external_reference = ?');
    $feeRow->execute(['provenance_disclosure:' . $intent['id'] . ':fee']);
    $fee = $feeRow->fetch();
    $check($fee !== false && (int) $fee['amount_cents'] === 115 && $fee['entry_type'] === 'expense', 'the Stripe processing fee is recorded as a separate expense');

    // --- Idempotent: reconciling the same payment intent again never double-counts ---
    $reconciliation->reconcileOne($intent['id']);
    $recount = $pdo->prepare('SELECT COUNT(*) FROM ledger_entries WHERE external_reference = ?');
    $recount->execute(['provenance_disclosure:' . $intent['id']]);
    $check((int) $recount->fetchColumn() === 1, 'reconciling the same transaction twice never duplicates its revenue entry');

    // --- A Provenance Disclosure sale tagged with LJHoliday's own attribution token is
    // recorded as a conversion against the referral that generated it ---
    $pdBusiness = $businesses->findBySlug('provenance_disclosure');
    $referral = $referralsRepo->create((int) $pdBusiness['id'], null, null, null, '/review');
    $createdReferralIds[] = $referral['id'];

    $attributedIntent = $writeIntent(['metadata' => ['store_product' => 'provenance_disclosure_v1', 'ljh_ref' => $referral['token']]]);
    $reconciliation->reconcileOne($attributedIntent['id']);
    $attributedLedgerRow = $pdo->prepare('SELECT id FROM ledger_entries WHERE external_reference = ?');
    $attributedLedgerRow->execute(['provenance_disclosure:' . $attributedIntent['id']]);
    $attributedLedgerEntryId = (int) $attributedLedgerRow->fetchColumn();
    $conversionRow = $pdo->prepare('SELECT * FROM referral_conversions WHERE referral_id = ? AND ledger_entry_id = ?');
    $conversionRow->execute([$referral['id'], $attributedLedgerEntryId]);
    $check($conversionRow->fetch() !== false, 'a Provenance Disclosure sale tagged with a valid ljh_ref token is recorded as a conversion against that referral');

    $reconciliation->reconcileOne($attributedIntent['id']);
    $conversionCount = $pdo->prepare('SELECT COUNT(*) FROM referral_conversions WHERE referral_id = ?');
    $conversionCount->execute([$referral['id']]);
    $check((int) $conversionCount->fetchColumn() === 1, 'reconciling the same attributed sale twice never duplicates its conversion record');

    // A referral token that belongs to a different business (ljholiday, not provenance_disclosure) is never attributed here.
    $ljholidayBusiness = $businesses->findBySlug('ljholiday');
    $wrongBusinessReferral = $referralsRepo->create((int) $ljholidayBusiness['id'], null, null, null, '/some-ebook');
    $createdReferralIds[] = $wrongBusinessReferral['id'];
    $crossBusinessIntent = $writeIntent(['id' => 'pi_provdisc' . bin2hex(random_bytes(6)), 'metadata' => ['store_product' => 'provenance_disclosure_v1', 'ljh_ref' => $wrongBusinessReferral['token']]]);
    $reconciliation->reconcileOne($crossBusinessIntent['id']);
    $crossBusinessConversions = $pdo->prepare('SELECT COUNT(*) FROM referral_conversions WHERE referral_id = ?');
    $crossBusinessConversions->execute([$wrongBusinessReferral['id']]);
    $check((int) $crossBusinessConversions->fetchColumn() === 0, 'a referral token created for a different business is never attributed to a Provenance Disclosure sale');

    // --- A refund/dispute is recorded as its own expense ---
    $refundedIntent = $writeIntent(['id' => 'pi_provdisc' . bin2hex(random_bytes(6)), 'latest_charge' => ['amount_refunded' => 2900, 'balance_transaction' => ['fee' => 0]]]);
    $reconciliation->reconcileOne($refundedIntent['id']);
    $refundRow = $pdo->prepare('SELECT * FROM ledger_entries WHERE external_reference = ?');
    $refundRow->execute(['provenance_disclosure:' . $refundedIntent['id'] . ':refund:2900']);
    $refund = $refundRow->fetch();
    $check($refund !== false && (int) $refund['amount_cents'] === 2900 && $refund['entry_type'] === 'expense', 'a refunded Provenance Disclosure charge is recorded as a reversal expense');

    // --- A transaction that is not Provenance Disclosure's is never reconciled ---
    $foreignIntent = $writeIntent(['id' => 'pi_provdisc' . bin2hex(random_bytes(6)), 'metadata' => ['store_product' => 'something_else']]);
    $notMatched = $reconciliation->reconcileOne($foreignIntent['id']);
    $check($notMatched === false, 'a payment intent without Provenance Disclosure\'s metadata is left alone');
    $foreignRow = $pdo->prepare('SELECT * FROM ledger_entries WHERE external_reference = ?');
    $foreignRow->execute(['provenance_disclosure:' . $foreignIntent['id']]);
    $check($foreignRow->fetch() === false, 'no ledger entry is created for a non-Provenance-Disclosure transaction');

    // --- The scheduled sweep finds only transactions created after its watermark ---
    array_map('unlink', glob($fixtureDir . '/pi_*.json') ?: []);
    $settings->set('provenance_disclosure_reconciled_until', (string) (time() - 60));
    $sweepIntent = $writeIntent(['id' => 'pi_provdisc' . bin2hex(random_bytes(6)), 'created' => time()]);
    $staleIntent = $writeIntent(['id' => 'pi_provdisc' . bin2hex(random_bytes(6)), 'created' => time() - 3600]);
    $found = $reconciliation->reconcileRecent(time() - 60);
    $check($found === 1, 'the sweep finds only transactions created after its watermark');
    $staleRow = $pdo->prepare('SELECT * FROM ledger_entries WHERE external_reference = ?');
    $staleRow->execute(['provenance_disclosure:' . $staleIntent['id']]);
    $check($staleRow->fetch() === false, 'a transaction older than the watermark is left for a prior sweep to have already handled');

    // --- The self-perpetuating handler advances its watermark and re-enqueues its own next
    // run, once the owner has opted in ---
    $settings->set('provenance_disclosure_reconciliation_enabled', 'true');
    $dispatcher = new Dispatcher($pdo, $queue, $settings, $activity, [$pdHandler->type() => $pdHandler]);
    $pdo->exec("UPDATE tasks SET run_at = NOW() WHERE task_type = 'provenance_disclosure.reconcile' AND status = 'pending'");
    $watermarkBefore = (int) $settings->get('provenance_disclosure_reconciled_until', '0');
    $dispatcher->run();
    $watermarkAfter = (int) $settings->get('provenance_disclosure_reconciled_until', '0');
    $check($watermarkAfter >= $watermarkBefore, 'the scheduled sweep advances its watermark after running');
    $pendingAfter = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE task_type = 'provenance_disclosure.reconcile' AND status = 'pending'")->fetchColumn();
    $check($pendingAfter === 1, 'the scheduled sweep keeps exactly one pending successor, not a growing pile');

    // --- Provenance Disclosure's reconciled expenses never count against the agent's own
    // operating-capital ceiling ---
    array_map('unlink', glob($fixtureDir . '/pi_*.json') ?: []);
    $beforeExcluding = $ledger->totalsExcludingSources(['shelfpress', 'provenance_disclosure'])['expense_cents'];
    $beforeOverall = $ledger->totals()['expense_cents'];
    $bigRefund = $writeIntent(['id' => 'pi_provdisc' . bin2hex(random_bytes(6)), 'latest_charge' => ['amount' => 500000, 'amount_refunded' => 500000, 'balance_transaction' => ['fee' => 0]]]);
    $reconciliation->reconcileOne($bigRefund['id']); // a $5,000 refund -- far more than the $100 operating-capital cap
    $check($ledger->totals()['expense_cents'] === $beforeOverall + 500000, 'the overall ledger does show the large Provenance Disclosure refund');
    $check($ledger->totalsExcludingSources(['shelfpress', 'provenance_disclosure'])['expense_cents'] === $beforeExcluding, 'the same refund is excluded from the figure the agent\'s $100 operating-capital ceiling checks against');
} finally {
    $cleanup();
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Provenance Disclosure reconciliation tests passed.\n");
