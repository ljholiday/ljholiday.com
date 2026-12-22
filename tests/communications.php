<?php

declare(strict_types=1);

/**
 * Exercises Phase 3 communications against the real ljholiday database, a local mail spool
 * fixture standing in for mail(), and a loopback IMAP fixture standing in for the business
 * mailbox (no network access, no real credentials). Covers: outbound composition and
 * delivery, reply threading, inbound ingestion and conversation threading, message_id
 * duplicate prevention, bounce correlation and suppression, and outbound authorization.
 */

$spoolDir = sys_get_temp_dir() . '/ljholiday-mail-spool-' . bin2hex(random_bytes(8));
mkdir($spoolDir);

$imapDir = sys_get_temp_dir() . '/ljholiday-imap-test-' . bin2hex(random_bytes(8));
mkdir($imapDir);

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
    fwrite(STDERR, "Could not find a free loopback port for the IMAP fixture.\n");
    exit(1);
}

$imapProcess = proc_open(
    ['php', __DIR__ . '/fixtures/imap-server.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    null,
    [
        'LJHOLIDAY_IMAP_PORT' => (string) $port,
        'LJHOLIDAY_IMAP_MESSAGES_DIR' => $imapDir,
        'LJHOLIDAY_IMAP_USER' => 'testuser',
        'LJHOLIDAY_IMAP_PASS' => 'testpass',
    ],
);
if (!is_resource($imapProcess)) {
    fwrite(STDERR, "Could not start the IMAP fixture server.\n");
    exit(1);
}

$deadline = microtime(true) + 5;
while (microtime(true) < $deadline && !@fsockopen('127.0.0.1', $port)) {
    usleep(50_000);
}

$_ENV['OUTBOUND_MAIL_ENABLED'] = 'true';
$_ENV['MAIL_SPOOL'] = $spoolDir;
$_ENV['IMAP_HOST'] = '127.0.0.1';
$_ENV['IMAP_PORT'] = (string) $port;
$_ENV['IMAP_TLS'] = 'false';
$_ENV['IMAP_USERNAME'] = 'testuser';
$_ENV['IMAP_PASSWORD'] = 'testpass';
$_ENV['IMAP_MAILBOX'] = 'INBOX';

use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Communications\MessageRepository;
use LjHoliday\App\Communications\OutboundMessageService;
use LjHoliday\App\Communications\SuppressionRepository;
use LjHoliday\App\Tasks\Dispatcher;
use LjHoliday\App\Tasks\Handlers\IngestMailHandler;
use LjHoliday\App\Tasks\Handlers\PruneActivityLogHandler;
use LjHoliday\App\Tasks\Handlers\ReconcileOrdersHandler;
use LjHoliday\App\Tasks\Handlers\SendOutboundMailHandler;
use LjHoliday\App\Tasks\TaskQueue;

$app = require dirname(__DIR__) . '/bootstrap/app.php';
require __DIR__ . '/support.php';
refuseInProduction($app);
$pdo = $app->container()->get(PDO::class);
acquireSharedTestLock($pdo);

// The same handler set bin/console's queue:work registers, so the real recurring tasks
// (orders.reconcile, email.ingest) run normally instead of failing with "no handler".
$ingestHandler = $app->container()->get(IngestMailHandler::class);
$dispatcher = new Dispatcher(
    $pdo,
    $app->container()->get(TaskQueue::class),
    $app->container()->get(OperationalSettings::class),
    $app->container()->get(ActivityLog::class),
    [
        (new PruneActivityLogHandler($pdo))->type() => new PruneActivityLogHandler($pdo),
        'orders.reconcile' => $app->container()->get(ReconcileOrdersHandler::class),
        'email.outbound' => $app->container()->get(SendOutboundMailHandler::class),
        'email.ingest' => $ingestHandler,
    ],
);

$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        $failures[] = $message;
    }
};

$buyerEmail = 'buyer@test-phase3.example';
$bounceTargetEmail = 'bouncing@test-phase3.example';

// Only database/file state is cleaned both before and after. The IMAP fixture process
// belongs solely to this run and is torn down once, at the very end.
$cleanupData = static function () use ($pdo, $buyerEmail, $bounceTargetEmail, $spoolDir): void {
    $contactIds = $pdo->prepare('SELECT id FROM contacts WHERE email IN (?, ?)');
    $contactIds->execute([$buyerEmail, $bounceTargetEmail]);
    $ids = $contactIds->fetchAll(PDO::FETCH_COLUMN);
    if ($ids !== []) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $pdo->prepare("DELETE FROM messages WHERE conversation_id IN (SELECT id FROM conversations WHERE contact_id IN ({$placeholders}))")->execute($ids);
        $pdo->prepare("DELETE FROM conversations WHERE contact_id IN ({$placeholders})")->execute($ids);
        $pdo->prepare("DELETE FROM contacts WHERE id IN ({$placeholders})")->execute($ids);
    }
    $pdo->prepare('DELETE FROM suppressions WHERE email IN (?, ?)')->execute([$buyerEmail, $bounceTargetEmail]);
    $pdo->prepare("DELETE FROM activity_log WHERE summary LIKE '%test-phase3.example%'")->execute();
    // IngestMailHandler logs every successfully ingested message with requiresOwnerAttention:
    // true, embedding the sender address in the summary it enqueues -- matched here by the same
    // fixture-only domain as the activity_log delete above, so only this test's own fabricated
    // messages are removed, never a real owner-notification task that happens to exist.
    $pdo->prepare("DELETE FROM tasks WHERE task_type = 'owner_notification.immediate' AND payload LIKE '%test-phase3.example%'")->execute();
    array_map('unlink', glob($spoolDir . '/*') ?: []);
};
$cleanup = static function () use ($cleanupData, $spoolDir, $imapDir, $imapProcess): void {
    $cleanupData();
    @rmdir($spoolDir);
    if (is_resource($imapProcess)) {
        proc_terminate($imapProcess);
        proc_close($imapProcess);
    }
    array_map('unlink', glob($imapDir . '/*') ?: []);
    @rmdir($imapDir);
};

$cleanupData();

// There should be exactly one pending email.ingest row (the recurring singleton); bringing
// it due now, then letting the real Dispatcher claim and run it, keeps that invariant intact
// instead of accumulating extra pending rows the way calling the handler directly would.
$runIngestNow = static function () use ($pdo, $dispatcher): void {
    $pdo->exec("UPDATE tasks SET run_at = NOW() WHERE task_type = 'email.ingest' AND status = 'pending'");
    $dispatcher->run();
};

try {
    $outbound = $app->container()->get(OutboundMessageService::class);
    $messages = $app->container()->get(MessageRepository::class);
    $suppressions = $app->container()->get(SuppressionRepository::class);

    // --- Outbound composition, authorization and delivery ---
    $firstId = $outbound->compose('sales', $buyerEmail, 'Question about pricing', "Hi,\n\nHere is our price list.\n");
    $first = $messages->find($firstId);
    $check($first['status'] === 'queued', 'a composed message starts queued');

    // --- Reply threading: a second message in reply to the first lands in the same conversation ---
    $replyId = $outbound->compose('sales', $buyerEmail, 'Re: Question about pricing', "Following up.\n", inReplyTo: $first['message_id']);
    $reply = $messages->find($replyId);
    $check($reply['conversation_id'] === $first['conversation_id'], 'a reply to an existing message threads into the same conversation');

    $dispatcher->run();
    $first = $messages->find($firstId);
    $check($first['status'] === 'sent', 'the queued send task delivers the message');

    $spoolFile = $spoolDir . '/' . $first['message_id'] . '.eml';
    $check(is_file($spoolFile), 'sending writes the message to the local mail fixture');
    $check(str_contains((string) file_get_contents($spoolFile), 'Here is our price list.'), 'the spooled file carries the message body');

    // --- Inbound ingestion: a real message threads by References, resolves identity, and is recorded ---
    file_put_contents($imapDir . '/1.eml', implode("\r\n", [
        'Message-ID: <inbound-1@test-phase3.example>',
        "In-Reply-To: <{$reply['message_id']}>",
        "References: <{$first['message_id']}> <{$reply['message_id']}>",
        'From: A Buyer <' . $buyerEmail . '>',
        'Delivered-To: sales@ljholiday.com',
        'To: sales@ljholiday.com',
        'Subject: Re: Question about pricing',
        'Content-Type: text/plain; charset=UTF-8',
        '',
        'Thanks, that answers it.',
        '',
    ]));

    $runIngestNow();

    $inboundRow = $messages->find((static function () use ($pdo): int {
        $select = $pdo->prepare("SELECT id FROM messages WHERE message_id = 'inbound-1@test-phase3.example'");
        $select->execute();

        return (int) $select->fetchColumn();
    })());
    $check($inboundRow !== null, 'an ingested message is recorded');
    $check($inboundRow !== null && (int) $inboundRow['conversation_id'] === (int) $reply['conversation_id'], 'an ingested reply threads into the existing conversation by References');

    // --- Duplicate prevention: the same message_id is never recorded twice ---
    $duplicate = $messages->recordInbound(
        (int) $reply['conversation_id'],
        'inbound-1@test-phase3.example',
        null,
        $buyerEmail,
        'sales@ljholiday.com',
        'Re: Question about pricing',
        'A duplicate delivery.',
    );
    $check($duplicate === null, 'recording a previously-seen message_id again is a no-op');

    // --- Bounce correlation: a bounce naming an outbound Message-ID suppresses its recipient ---
    // A bounce can only be reported after the message was actually sent, so deliver it first.
    $bounceTargetId = $outbound->compose('support', $bounceTargetEmail, 'Your order', "Details.\n");
    $dispatcher->run();
    $bounceTarget = $messages->find($bounceTargetId);
    $check($bounceTarget['status'] === 'sent', 'the message that will bounce is sent before the bounce arrives');

    file_put_contents($imapDir . '/2.eml', implode("\r\n", [
        'Message-ID: <bounce-1@mail.example>',
        'From: Mail Delivery Subsystem <mailer-daemon@mail.example>',
        'To: support@ljholiday.com',
        'Subject: Undelivered Mail Returned to Sender',
        'Content-Type: text/plain; charset=UTF-8',
        '',
        'The following message could not be delivered:',
        "Message-ID: <{$bounceTarget['message_id']}>",
        '',
    ]));

    $runIngestNow();

    $bounceTarget = $messages->find($bounceTargetId);
    $check($bounceTarget['status'] === 'bounced', 'a bounce notification marks the original outbound message bounced');
    $check($suppressions->isSuppressed($bounceTargetEmail), 'a bounced recipient is suppressed');

    // --- Outbound authorization: a suppressed recipient cannot receive further mail ---
    $blocked = false;
    try {
        $outbound->compose('support', $bounceTargetEmail, 'Another try', 'Body.');
    } catch (DomainException) {
        $blocked = true;
    }
    $check($blocked, 'composing to a suppressed address is refused');

    // --- The self-perpetuating ingest task re-enqueues itself ---
    $pendingBefore = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE task_type = 'email.ingest' AND status = 'pending'")->fetchColumn();
    $check($pendingBefore >= 1, 'the recurring ingest task keeps a pending successor');
} finally {
    $cleanup();
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Communications tests passed.\n");
