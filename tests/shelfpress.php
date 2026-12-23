<?php

declare(strict_types=1);

/**
 * Exercises Phase 5's Shelfpress reconciliation against the real ljholiday database and a
 * loopback Stripe fixture (no network access, no real Stripe account, and no connection at all
 * to the real Shelfpress application or its database). Fixture payment intents are written
 * directly as files, standing in for transactions Shelfpress already created in Stripe:
 * LJHoliday only ever reads them. Covers: reconciliation disabled by default makes no Stripe
 * request and logs nothing, identifying a Shelfpress transaction by its existing metadata,
 * recording revenue/fee/refund history idempotently, ignoring a transaction that is not
 * Shelfpress's, the scheduled sweep's watermark, and excluding Shelfpress's reconciled history
 * from the agent's own operating-capital ceiling.
 */

$fixtureDir = sys_get_temp_dir() . '/ljholiday-shelfpress-test-' . bin2hex(random_bytes(8));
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

$_ENV['CHECKOUT_ENABLED'] = 'true';
$_ENV['STRIPE_SECRET_KEY'] = 'sk_test_fixture';
$_ENV['STRIPE_WEBHOOK_SECRET'] = 'whsec_fixture';
$_ENV['STRIPE_MOCK_URL'] = "http://127.0.0.1:{$port}";

use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\BusinessRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\ReferralRepository;
use LjHoliday\App\Commerce\ShelfpressReconciliationService;
use LjHoliday\App\Tasks\Dispatcher;
use LjHoliday\App\Tasks\Handlers\ReconcileShelfpressHandler;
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
        'id' => 'pi_shelfpress' . bin2hex(random_bytes(6)),
        'object' => 'payment_intent',
        'status' => 'succeeded',
        'currency' => 'usd',
        'created' => time(),
        'metadata' => ['store_product' => 'shelfpress_offline_v1', 'order_id' => '1'],
        'latest_charge' => [
            'object' => 'charge',
            'amount' => 1900,
            'amount_refunded' => 0,
            'disputed' => false,
            'balance_transaction' => ['object' => 'balance_transaction', 'fee' => 85, 'net' => 1815],
        ],
    ], $overrides);
    file_put_contents($fixtureDir . '/' . $intent['id'] . '.json', json_encode($intent, JSON_THROW_ON_ERROR));

    return $intent;
};

$settings = $app->container()->get(OperationalSettings::class);
$originalTotalCapital = $settings->get('total_operating_capital_cents', '0');
$originalWatermark = $settings->get('shelfpress_reconciled_until', '0');
$originalReconciliationEnabled = $settings->get('shelfpress_reconciliation_enabled', 'false');

$createdReferralIds = [];
$cleanupData = static function () use ($pdo, &$createdReferralIds): void {
    $pdo->prepare(
        "DELETE FROM referral_conversions WHERE ledger_entry_id IN
         (SELECT id FROM ledger_entries WHERE external_reference LIKE 'shelfpress:%')",
    )->execute();
    foreach ($createdReferralIds as $id) {
        $pdo->prepare('DELETE FROM referrals WHERE id = ?')->execute([$id]);
    }
    $createdReferralIds = [];
    $pdo->prepare("DELETE FROM ledger_entries WHERE external_reference LIKE 'shelfpress:%'")->execute();
};
$cleanup = static function () use (
    $cleanupData, $fixtureDir, $fixtureProcess, $settings, $originalTotalCapital, $originalWatermark,
    $originalReconciliationEnabled,
): void {
    $cleanupData();
    $settings->set('total_operating_capital_cents', (string) $originalTotalCapital);
    $settings->set('shelfpress_reconciled_until', (string) $originalWatermark);
    $settings->set('shelfpress_reconciliation_enabled', (string) $originalReconciliationEnabled);

    if (is_resource($fixtureProcess)) {
        proc_terminate($fixtureProcess);
        proc_close($fixtureProcess);
    }
    array_map('unlink', glob($fixtureDir . '/*') ?: []);
    @rmdir($fixtureDir);
};

$cleanupData();

try {
    $reconciliation = $app->container()->get(ShelfpressReconciliationService::class);
    $ledger = $app->container()->get(LedgerRepository::class);
    $queue = $app->container()->get(TaskQueue::class);
    $activity = $app->container()->get(ActivityLog::class);

    // --- Disabled by default: no Stripe request, no log entry, still re-enqueues itself ---
    $settings->set('shelfpress_reconciliation_enabled', 'false');
    $check($settings->isShelfpressReconciliationEnabled() === false, 'Shelfpress reconciliation is disabled by default');
    $disabledIntent = $writeIntent([]);
    $watermarkBeforeDisabled = $settings->get('shelfpress_reconciled_until', '0');
    $activityCountBefore = (int) $pdo->query("SELECT COUNT(*) FROM activity_log WHERE category = 'commerce'")->fetchColumn();
    $pendingBeforeDisabled = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE task_type = 'shelfpress.reconcile' AND status = 'pending'")->fetchColumn();
    $shelfpressHandler = $app->container()->get(ReconcileShelfpressHandler::class);
    $shelfpressHandler->handle([]);
    $check($settings->get('shelfpress_reconciled_until', '0') === $watermarkBeforeDisabled, 'a disabled sweep never advances its watermark -- it never ran');
    $activityCountAfter = (int) $pdo->query("SELECT COUNT(*) FROM activity_log WHERE category = 'commerce'")->fetchColumn();
    $check($activityCountAfter === $activityCountBefore, 'a disabled sweep logs nothing, not even a routine warning');
    $pendingAfterDisabled = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE task_type = 'shelfpress.reconcile' AND status = 'pending'")->fetchColumn();
    $check($pendingAfterDisabled === $pendingBeforeDisabled + 1, 'a disabled sweep still re-enqueues its own next run, so enabling it later takes effect without a redeploy');
    $disabledLedgerRow = $pdo->prepare("SELECT * FROM ledger_entries WHERE external_reference = ?");
    $disabledLedgerRow->execute(['shelfpress:' . $disabledIntent['id']]);
    $check($disabledLedgerRow->fetch() === false, 'a disabled sweep makes no Stripe request and records nothing, even though a matching transaction exists');
    $pdo->prepare("DELETE FROM tasks WHERE task_type = 'shelfpress.reconcile' AND status = 'pending' ORDER BY id DESC LIMIT 1")->execute();
    array_map('unlink', glob($fixtureDir . '/pi_*.json') ?: []);

    // --- The manual shelfpress:reconcile command respects the same disabled setting as the
    // scheduled sweep: a CLI invocation is never a bypass of it ---
    $runReconcileCommand = static function (string $paymentIntentId) use ($port): array {
        $env = $_ENV;
        $env['STRIPE_MOCK_URL'] = "http://127.0.0.1:{$port}";
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/console', 'shelfpress:reconcile', $paymentIntentId],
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

    $settings->set('shelfpress_reconciliation_enabled', 'false');
    $commandIntent = $writeIntent([]);
    [$exit, $stdout, $stderr] = $runReconcileCommand($commandIntent['id']);
    $check($exit !== 0, 'the manual command refuses while reconciliation is disabled, exiting non-zero');
    $check(str_contains($stderr, 'shelfpress_reconciliation_enabled'), 'the manual command explains why it refused');
    $commandLedgerRowDisabled = $pdo->prepare('SELECT * FROM ledger_entries WHERE external_reference = ?');
    $commandLedgerRowDisabled->execute(['shelfpress:' . $commandIntent['id']]);
    $check($commandLedgerRowDisabled->fetch() === false, 'the manual command makes no Stripe request and records nothing while disabled');

    $settings->set('shelfpress_reconciliation_enabled', 'true');
    [$exit, $stdout, $stderr] = $runReconcileCommand($commandIntent['id']);
    $check($exit === 0, 'the manual command succeeds once reconciliation is explicitly enabled');
    $commandLedgerRowEnabled = $pdo->prepare('SELECT * FROM ledger_entries WHERE external_reference = ?');
    $commandLedgerRowEnabled->execute(['shelfpress:' . $commandIntent['id']]);
    $check($commandLedgerRowEnabled->fetch() !== false, 'the manual command actually reconciles the transaction once enabled');
    $settings->set('shelfpress_reconciliation_enabled', 'false');
    // Removes the ledger rows this check itself created, not just the fixture file -- otherwise
    // recheckRefunds() below would later try to re-retrieve this same intent from Stripe by id
    // (recentRevenueReferences() surfaces anything recorded within its lookback window) and find
    // no fixture file left to answer it.
    $pdo->prepare("DELETE FROM ledger_entries WHERE external_reference LIKE ?")->execute(['shelfpress:' . $commandIntent['id'] . '%']);
    array_map('unlink', glob($fixtureDir . '/pi_*.json') ?: []);

    // --- A Shelfpress transaction is identified by its existing metadata alone ---
    $intent = $writeIntent([]);
    $matched = $reconciliation->reconcileOne($intent['id']);
    $check($matched === true, 'a payment intent tagged store_product=shelfpress_offline_v1 is recognized as Shelfpress\'s');

    $revenueRow = $pdo->prepare("SELECT * FROM ledger_entries WHERE external_reference = ?");
    $revenueRow->execute(['shelfpress:' . $intent['id']]);
    $revenue = $revenueRow->fetch();
    $check($revenue !== false && (int) $revenue['amount_cents'] === 1900 && $revenue['entry_type'] === 'revenue' && $revenue['source'] === 'shelfpress', 'the gross charge is recorded as Shelfpress-sourced revenue');
    $check($revenue !== false && $revenue['product_id'] === null, 'a Shelfpress sale is attributed to no LJHoliday product -- no competing record is created');

    $feeRow = $pdo->prepare("SELECT * FROM ledger_entries WHERE external_reference = ?");
    $feeRow->execute(['shelfpress:' . $intent['id'] . ':fee']);
    $fee = $feeRow->fetch();
    $check($fee !== false && (int) $fee['amount_cents'] === 85 && $fee['entry_type'] === 'expense', 'the Stripe processing fee is recorded as a separate expense');

    // --- Idempotent: reconciling the same payment intent again never double-counts ---
    $reconciliation->reconcileOne($intent['id']);
    $recount = $pdo->prepare("SELECT COUNT(*) FROM ledger_entries WHERE external_reference = ?");
    $recount->execute(['shelfpress:' . $intent['id']]);
    $check((int) $recount->fetchColumn() === 1, 'reconciling the same transaction twice never duplicates its revenue entry');

    // --- Phase 12f: a Shelfpress sale tagged with LJHoliday's own attribution token is recorded
    // as a conversion against the referral that generated it ---
    $businesses = $app->container()->get(BusinessRepository::class);
    $referralsRepo = $app->container()->get(ReferralRepository::class);
    $shelfpressBusiness = $businesses->findBySlug('shelfpress');
    $referral = $referralsRepo->create((int) $shelfpressBusiness['id'], null, null, null, '/');
    $createdReferralIds[] = $referral['id'];

    $attributedIntent = $writeIntent(['metadata' => ['order_id' => '77', 'ljh_ref' => $referral['token']]]);
    $reconciliation->reconcileOne($attributedIntent['id']);
    $attributedLedgerRow = $pdo->prepare('SELECT id FROM ledger_entries WHERE external_reference = ?');
    $attributedLedgerRow->execute(['shelfpress:' . $attributedIntent['id']]);
    $attributedLedgerEntryId = (int) $attributedLedgerRow->fetchColumn();
    $conversionRow = $pdo->prepare('SELECT * FROM referral_conversions WHERE referral_id = ? AND ledger_entry_id = ?');
    $conversionRow->execute([$referral['id'], $attributedLedgerEntryId]);
    $check($conversionRow->fetch() !== false, 'a Shelfpress sale tagged with a valid ljh_ref token is recorded as a conversion against that referral');

    // Reconciling the same intent again never double-records the conversion.
    $reconciliation->reconcileOne($attributedIntent['id']);
    $conversionCount = $pdo->prepare('SELECT COUNT(*) FROM referral_conversions WHERE referral_id = ?');
    $conversionCount->execute([$referral['id']]);
    $check((int) $conversionCount->fetchColumn() === 1, 'reconciling the same attributed sale twice never duplicates its conversion record');

    // A referral token that belongs to a different business (ljholiday, not shelfpress) is never attributed here.
    $ljholidayBusiness = $businesses->findBySlug('ljholiday');
    $wrongBusinessReferral = $referralsRepo->create((int) $ljholidayBusiness['id'], null, null, null, '/some-ebook');
    $createdReferralIds[] = $wrongBusinessReferral['id'];
    $crossBusinessIntent = $writeIntent(['id' => 'pi_shelfpress' . bin2hex(random_bytes(6)), 'metadata' => ['order_id' => '78', 'ljh_ref' => $wrongBusinessReferral['token']]]);
    $reconciliation->reconcileOne($crossBusinessIntent['id']);
    $crossBusinessConversions = $pdo->prepare('SELECT COUNT(*) FROM referral_conversions WHERE referral_id = ?');
    $crossBusinessConversions->execute([$wrongBusinessReferral['id']]);
    $check((int) $crossBusinessConversions->fetchColumn() === 0, 'a referral token created for a different business is never attributed to a Shelfpress sale');

    // --- A refund/dispute is recorded as its own expense ---
    $refundedIntent = $writeIntent(['id' => 'pi_shelfpress' . bin2hex(random_bytes(6)), 'latest_charge' => ['amount_refunded' => 1900, 'balance_transaction' => ['fee' => 0]]]);
    $reconciliation->reconcileOne($refundedIntent['id']);
    $refundRow = $pdo->prepare("SELECT * FROM ledger_entries WHERE external_reference = ?");
    $refundRow->execute(['shelfpress:' . $refundedIntent['id'] . ':refund:1900']);
    $refund = $refundRow->fetch();
    $check($refund !== false && (int) $refund['amount_cents'] === 1900 && $refund['entry_type'] === 'expense', 'a refunded Shelfpress charge is recorded as a reversal expense');

    // --- Finding: a refund or dispute issued well after the transaction was first discovered and
    // recorded is still caught and recorded correctly, as only the delta past what was already
    // recorded -- not by reconcileRecent()'s own created>N watermark (which only ever looks
    // forward by creation time), but by re-examining transactions already on file.
    $laterRefundIntent = $writeIntent(['id' => 'pi_shelfpress' . bin2hex(random_bytes(6)), 'created' => time() - 86400 * 30, 'latest_charge' => ['amount_refunded' => 0, 'balance_transaction' => ['fee' => 0]]]);
    $reconciliation->reconcileOne($laterRefundIntent['id']); // first discovered a month ago, no refund yet
    $refundReference = 'shelfpress:' . $laterRefundIntent['id'] . ':refund:';
    $noRefundYet = $pdo->prepare("SELECT COUNT(*) FROM ledger_entries WHERE external_reference LIKE ?");
    $noRefundYet->execute([$refundReference . '%']);
    $check((int) $noRefundYet->fetchColumn() === 0, 'a transaction with no refund yet records none');

    // Stripe now reports a partial refund against the same (old) transaction.
    $writeIntent(['id' => $laterRefundIntent['id'], 'created' => $laterRefundIntent['created'], 'latest_charge' => ['amount_refunded' => 700, 'balance_transaction' => ['fee' => 0]]]);
    $rechecked = $reconciliation->recheckRefunds();
    $check($rechecked >= 1, 'recheckRefunds re-examines transactions already on file, not only ones created since the last sweep');
    $partialRefund = $pdo->prepare("SELECT SUM(amount_cents) FROM ledger_entries WHERE external_reference LIKE ?");
    $partialRefund->execute([$refundReference . '%']);
    $check((int) $partialRefund->fetchColumn() === 700, 'a refund that happens after original discovery is still recorded, outside reconcileRecent\'s own creation-time window');

    // The same partial refund, re-examined again with nothing new: must never double-record.
    $reconciliation->recheckRefunds();
    $partialRefundAgain = $pdo->prepare("SELECT SUM(amount_cents) FROM ledger_entries WHERE external_reference LIKE ?");
    $partialRefundAgain->execute([$refundReference . '%']);
    $check((int) $partialRefundAgain->fetchColumn() === 700, 're-examining an unchanged refund is a safe no-op, not a duplicate');

    // The refund later grows to a full refund: only the delta past the partial refund is recorded.
    $writeIntent(['id' => $laterRefundIntent['id'], 'created' => $laterRefundIntent['created'], 'latest_charge' => ['amount' => 1900, 'amount_refunded' => 1900, 'balance_transaction' => ['fee' => 0]]]);
    $reconciliation->recheckRefunds();
    $fullRefundTotal = $pdo->prepare("SELECT SUM(amount_cents) FROM ledger_entries WHERE external_reference LIKE ?");
    $fullRefundTotal->execute([$refundReference . '%']);
    $check((int) $fullRefundTotal->fetchColumn() === 1900, 'a refund that grows later is recorded as only the new delta, summing correctly to the real total refunded');

    // --- A transaction that is not Shelfpress's is never reconciled ---
    $foreignIntent = $writeIntent(['id' => 'pi_shelfpress' . bin2hex(random_bytes(6)), 'metadata' => ['store_product' => 'something_else']]);
    $notMatched = $reconciliation->reconcileOne($foreignIntent['id']);
    $check($notMatched === false, 'a payment intent without Shelfpress\'s metadata is left alone');
    $foreignRow = $pdo->prepare("SELECT * FROM ledger_entries WHERE external_reference = ?");
    $foreignRow->execute(['shelfpress:' . $foreignIntent['id']]);
    $check($foreignRow->fetch() === false, 'no ledger entry is created for a non-Shelfpress transaction');

    // --- The scheduled sweep finds only transactions created after its watermark ---
    // Isolated from the fixture files the steps above already wrote.
    array_map('unlink', glob($fixtureDir . '/pi_*.json') ?: []);
    $settings->set('shelfpress_reconciled_until', (string) (time() - 60));
    $sweepIntent = $writeIntent(['id' => 'pi_shelfpress' . bin2hex(random_bytes(6)), 'created' => time()]);
    $staleIntent = $writeIntent(['id' => 'pi_shelfpress' . bin2hex(random_bytes(6)), 'created' => time() - 3600]);
    $found = $reconciliation->reconcileRecent(time() - 60);
    $check($found === 1, 'the sweep finds only transactions created after its watermark');
    $staleRow = $pdo->prepare("SELECT * FROM ledger_entries WHERE external_reference = ?");
    $staleRow->execute(['shelfpress:' . $staleIntent['id']]);
    $check($staleRow->fetch() === false, 'a transaction older than the watermark is left for a prior sweep to have already handled');

    // --- The self-perpetuating handler advances its watermark and re-enqueues its own next run,
    // once the owner has opted in ---
    $settings->set('shelfpress_reconciliation_enabled', 'true');
    $dispatcher = new Dispatcher($pdo, $queue, $settings, $activity, [$shelfpressHandler->type() => $shelfpressHandler]);
    $pdo->exec("UPDATE tasks SET run_at = NOW() WHERE task_type = 'shelfpress.reconcile' AND status = 'pending'");
    $watermarkBefore = (int) $settings->get('shelfpress_reconciled_until', '0');
    $dispatcher->run();
    $watermarkAfter = (int) $settings->get('shelfpress_reconciled_until', '0');
    $check($watermarkAfter >= $watermarkBefore, 'the scheduled sweep advances its watermark after running');
    $pendingAfter = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE task_type = 'shelfpress.reconcile' AND status = 'pending'")->fetchColumn();
    $check($pendingAfter === 1, 'the scheduled sweep keeps exactly one pending successor, not a growing pile');

    // --- Shelfpress's reconciled expenses never count against the agent's own operating-capital ceiling ---
    array_map('unlink', glob($fixtureDir . '/pi_*.json') ?: []);
    $beforeExcluding = $ledger->totalsExcludingSources(['shelfpress', 'provenance_disclosure'])['expense_cents'];
    $beforeOverall = $ledger->totals()['expense_cents'];
    $bigRefund = $writeIntent(['id' => 'pi_shelfpress' . bin2hex(random_bytes(6)), 'latest_charge' => ['amount' => 500000, 'amount_refunded' => 500000, 'balance_transaction' => ['fee' => 0]]]);
    $reconciliation->reconcileOne($bigRefund['id']); // a $5,000 refund -- far more than the $100 operating-capital cap
    $check($ledger->totals()['expense_cents'] === $beforeOverall + 500000, 'the overall ledger does show the large Shelfpress refund');
    $check($ledger->totalsExcludingSources(['shelfpress', 'provenance_disclosure'])['expense_cents'] === $beforeExcluding, 'the same refund is excluded from the figure the agent\'s $100 operating-capital ceiling checks against');
} finally {
    $cleanup();
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Shelfpress reconciliation tests passed.\n");
