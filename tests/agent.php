<?php

declare(strict_types=1);

/**
 * Exercises Phase 4's reasoning/execution split against the real ljholiday database and a
 * loopback fixture standing in for the Anthropic Messages API (no network access, no real AI
 * credential). Covers: suspension and the daily spending ceiling both blocking a call before
 * it happens, a "note" action, a "reply" action that reuses Phase 3's outbound pipeline, a
 * malformed provider reply, an unknown action type, and a reply payload that fails validation.
 */

$fixtureDir = sys_get_temp_dir() . '/ljholiday-agent-test-' . bin2hex(random_bytes(8));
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
    fwrite(STDERR, "Could not find a free loopback port for the Anthropic fixture.\n");
    exit(1);
}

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

$deadline = microtime(true) + 5;
while (microtime(true) < $deadline && !@fsockopen('127.0.0.1', $port)) {
    usleep(50_000);
}

$_ENV['AI_API_KEY'] = 'sk-ant-fixture';
$_ENV['AI_API_BASE'] = "http://127.0.0.1:{$port}";
$_ENV['AI_MODEL'] = 'claude-test-fixture';
$_ENV['AI_INPUT_PRICE_CENTS_PER_1K'] = '1';
$_ENV['AI_OUTPUT_PRICE_CENTS_PER_1K'] = '2';
// A "reply" action composes through OutboundMessageService; this only needs the message
// queued, never actually delivered, so no mail transport is configured here.
$_ENV['OUTBOUND_MAIL_ENABLED'] = 'true';

use LjHoliday\App\Agent\AgentProposalRepository;
use LjHoliday\App\Agent\AgentService;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Communications\ContactRepository;
use LjHoliday\App\Communications\ConversationRepository;
use LjHoliday\App\Communications\MessageRepository;

$app = require dirname(__DIR__) . '/bootstrap/app.php';
$pdo = $app->container()->get(PDO::class);

$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        $failures[] = $message;
    }
};

$taskType = 'test.agent.respond';
$respondentEmail = 'agent-reply@test-phase4.example';

$respond = static function (array $response, int $status = 200) use ($fixtureDir): void {
    file_put_contents($fixtureDir . '/response.json', json_encode($response, JSON_THROW_ON_ERROR));
    file_put_contents($fixtureDir . '/status.txt', (string) $status);
};
$anthropicResponse = static function (array $proposal, int $inputTokens = 100, int $outputTokens = 50): array {
    return [
        'model' => 'claude-test-fixture',
        'content' => [['type' => 'text', 'text' => json_encode($proposal, JSON_THROW_ON_ERROR)]],
        'usage' => ['input_tokens' => $inputTokens, 'output_tokens' => $outputTokens],
    ];
};

$cleanupData = static function () use ($pdo, $taskType, $respondentEmail): void {
    $pdo->prepare('DELETE FROM agent_proposals WHERE task_type = ?')->execute([$taskType]);
    $pdo->prepare("DELETE FROM activity_log WHERE category = 'agent'")->execute();
    $pdo->prepare("DELETE FROM operational_settings WHERE setting_key = 'ai_daily_budget_cents'")->execute();

    $contactIds = $pdo->prepare('SELECT id FROM contacts WHERE email = ?');
    $contactIds->execute([$respondentEmail]);
    $ids = $contactIds->fetchAll(PDO::FETCH_COLUMN);
    if ($ids !== []) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $pdo->prepare("DELETE FROM messages WHERE conversation_id IN (SELECT id FROM conversations WHERE contact_id IN ({$placeholders}))")->execute($ids);
        $pdo->prepare("DELETE FROM conversations WHERE contact_id IN ({$placeholders})")->execute($ids);
        $pdo->prepare("DELETE FROM contacts WHERE id IN ({$placeholders})")->execute($ids);
    }
};
$cleanup = static function () use ($cleanupData, $fixtureDir, $fixtureProcess): void {
    $cleanupData();
    if (is_resource($fixtureProcess)) {
        proc_terminate($fixtureProcess);
        proc_close($fixtureProcess);
    }
    array_map('unlink', glob($fixtureDir . '/*') ?: []);
    @rmdir($fixtureDir);
};

$cleanupData();

try {
    $agent = $app->container()->get(AgentService::class);
    $proposals = $app->container()->get(AgentProposalRepository::class);
    $settings = $app->container()->get(OperationalSettings::class);
    $activity = $app->container()->get(ActivityLog::class);
    $settings->resume();
    $settings->set('ai_daily_budget_cents', '0');

    // --- Safe by default: no budget means no provider call is ever attempted ---
    $blockedByBudget = false;
    try {
        $agent->act($taskType, 'Say hello.', []);
    } catch (DomainException) {
        $blockedByBudget = true;
    }
    $myProposals = static fn () => array_values(array_filter($proposals->recent(50), static fn (array $p) => $p['task_type'] === $taskType));
    $check($blockedByBudget, 'a zero AI budget refuses to act before calling the provider');
    $check($myProposals() === [], 'a budget refusal never records a proposal');

    $settings->set('ai_daily_budget_cents', '1000');

    // --- Suspension also blocks acting, before any provider call ---
    $settings->suspend();
    $blockedBySuspension = false;
    try {
        $agent->act($taskType, 'Say hello.', []);
    } catch (DomainException) {
        $blockedBySuspension = true;
    }
    $check($blockedBySuspension, 'suspension refuses to act before calling the provider');
    $settings->resume();

    // --- A "note" action is always allowed: it only records a rationale ---
    $respond($anthropicResponse(['action_type' => 'note', 'action_payload' => ['summary' => 'Nothing needs a response yet.'], 'rationale' => 'No open question.'], inputTokens: 1000, outputTokens: 500));
    $result = $agent->act($taskType, 'Review this.', ['queue' => 'empty']);
    $check($result['status'] === 'executed', 'a note action is executed');
    $check((int) $result['cost_cents'] === 2, 'cost is computed from reported token usage and configured pricing');
    $noted = array_filter($activity->recent(10), static fn (array $e) => $e['category'] === 'agent' && str_contains($e['summary'], 'Nothing needs a response'));
    $check($noted !== [], 'a note action is recorded in the activity log');

    // --- A "reply" action composes a real outbound message through Phase 3's pipeline ---
    $contacts = $app->container()->get(ContactRepository::class);
    $conversations = $app->container()->get(ConversationRepository::class);
    $messages = $app->container()->get(MessageRepository::class);

    $contact = $contacts->findOrCreate($respondentEmail);
    $conversation = $conversations->findOrCreate('support', (int) $contact['id'], 'Help with my order', 'test:agent-reply-thread');

    $respond($anthropicResponse([
        'action_type' => 'reply',
        'action_payload' => ['conversation_id' => (int) $conversation['id'], 'body' => 'Happy to help with your order.'],
        'rationale' => 'Customer asked a simple question.',
    ]));
    $result = $agent->act($taskType, 'Draft a reply.', ['conversation_id' => $conversation['id']]);
    $check($result['status'] === 'executed', 'a reply action is executed');

    $sentReply = $pdo->prepare("SELECT * FROM messages WHERE conversation_id = ? AND direction = 'outbound'");
    $sentReply->execute([$conversation['id']]);
    $replyRow = $sentReply->fetch();
    $check($replyRow !== false && $replyRow['body_text'] === 'Happy to help with your order.', 'the reply action queues the exact composed message');

    // --- A reply naming a conversation that does not exist is rejected, not executed ---
    $respond($anthropicResponse([
        'action_type' => 'reply',
        'action_payload' => ['conversation_id' => 999999999, 'body' => 'Hello.'],
        'rationale' => 'Bad reference.',
    ]));
    $result = $agent->act($taskType, 'Draft a reply.', []);
    $check($result['status'] === 'rejected', 'a reply to a nonexistent conversation is rejected, not executed');

    // --- An unknown action type is rejected ---
    $respond($anthropicResponse(['action_type' => 'delete_everything', 'action_payload' => [], 'rationale' => 'n/a']));
    $result = $agent->act($taskType, 'Draft a reply.', []);
    $check($result['status'] === 'rejected', 'an action type outside the fixed set is rejected');

    // --- A malformed provider reply never becomes a trusted action ---
    $respond(['model' => 'claude-test-fixture', 'content' => [['type' => 'text', 'text' => 'not json at all']], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
    $threw = false;
    try {
        $agent->act($taskType, 'Draft a reply.', []);
    } catch (RuntimeException) {
        $threw = true;
    }
    $check($threw, 'a non-JSON provider reply fails rather than being trusted');
    $failedProposal = current(array_filter($proposals->recent(10), static fn (array $p) => $p['task_type'] === $taskType && $p['status'] === 'failed'));
    $check($failedProposal !== false, 'a failed provider call is recorded as failed, not silently dropped');

    // --- The spending ceiling, once reached, blocks further acting ---
    $settings->set('ai_daily_budget_cents', (string) $proposals->costTodayCents());
    $blockedAfterSpend = false;
    try {
        $respond($anthropicResponse(['action_type' => 'note', 'action_payload' => ['summary' => 'Should never run.'], 'rationale' => 'n/a']));
        $agent->act($taskType, 'Draft a reply.', []);
    } catch (DomainException) {
        $blockedAfterSpend = true;
    }
    $check($blockedAfterSpend, 'reaching the daily spending ceiling blocks further acting');
} finally {
    $cleanup();
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Agent tests passed.\n");
