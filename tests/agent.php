<?php

declare(strict_types=1);

/**
 * Exercises Phase 4's reasoning/execution split against the real ljholiday database and a
 * loopback fixture standing in for the Anthropic Messages API (no network access, no real AI
 * credential). Every mutation of shared operational state (suspension, the two budget
 * ceilings) is captured before the test runs and restored exactly afterward; every delete is
 * scoped to rows this test itself created, never a blanket category/table sweep, so running
 * this suite can never erase real activity history, a real budget setting or real suspension
 * state.
 *
 * Covers: the fixed action set (note, reply, outreach, objective/opportunity/product actions),
 * atomic budget reservation under concurrency, fractional-cent cost accounting, fail-closed
 * provider pricing, a reply/outreach bound to its authorized recipient regardless of what the
 * model proposes, the discretionary/fulfillment correspondence split with suspension and
 * suppression revalidated at send time, and the scheduled (not just CLI-driven) reasoning task.
 */

$fixtureDir = sys_get_temp_dir() . '/ljholiday-agent-test-' . bin2hex(random_bytes(8));
mkdir($fixtureDir);
$spoolDir = sys_get_temp_dir() . '/ljholiday-agent-mail-' . bin2hex(random_bytes(8));
mkdir($spoolDir);
$searchFixtureDir = sys_get_temp_dir() . '/ljholiday-agent-search-' . bin2hex(random_bytes(8));
mkdir($searchFixtureDir);
$stripeFixtureDir = sys_get_temp_dir() . '/ljholiday-agent-stripe-' . bin2hex(random_bytes(8));
mkdir($stripeFixtureDir);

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

$searchPort = $findPort();
$searchFixtureProcess = proc_open(
    ['php', '-S', "127.0.0.1:{$searchPort}", '-t', __DIR__ . '/fixtures', __DIR__ . '/fixtures/search-server.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $searchPipes,
    null,
    ['LJHOLIDAY_FIXTURE_DIR' => $searchFixtureDir],
);
if (!is_resource($searchFixtureProcess)) {
    fwrite(STDERR, "Could not start the search fixture server.\n");
    exit(1);
}
$waitForPort($searchPort);

$stripePort = $findPort();
$stripeFixtureProcess = proc_open(
    ['php', '-S', "127.0.0.1:{$stripePort}", '-t', __DIR__ . '/fixtures', __DIR__ . '/fixtures/stripe-server.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $stripePipes,
    null,
    ['LJHOLIDAY_FIXTURE_DIR' => $stripeFixtureDir],
);
if (!is_resource($stripeFixtureProcess)) {
    fwrite(STDERR, "Could not start the Stripe fixture server.\n");
    exit(1);
}
$waitForPort($stripePort);

$_ENV['AI_API_KEY'] = 'sk-ant-fixture';
$_ENV['AI_API_BASE'] = "http://127.0.0.1:{$port}";
$_ENV['AI_MODEL'] = 'claude-test-fixture';
$_ENV['AI_INPUT_PRICE_CENTS_PER_1K'] = '1';
$_ENV['AI_OUTPUT_PRICE_CENTS_PER_1K'] = '2';
// A "reply"/"outreach" action composes through OutboundMessageService; sending itself is
// exercised separately below via a local spool fixture, so delivery is real but never leaves the box.
$_ENV['OUTBOUND_MAIL_ENABLED'] = 'true';
$_ENV['MAIL_SPOOL'] = $spoolDir;
$_ENV['SEARCH_API_KEY'] = 'brave-fixture-token';
$_ENV['SEARCH_API_BASE'] = "http://127.0.0.1:{$searchPort}";
// This test's research_market retrieval points at the loopback search fixture itself, which
// PageContentFetcher's SSRF protection would otherwise correctly refuse as a private address.
$_ENV['PAGE_FETCHER_ALLOW_PRIVATE_HOSTS'] = 'true';
$_ENV['CHECKOUT_ENABLED'] = 'true';
$_ENV['STRIPE_SECRET_KEY'] = 'sk_test_fixture';
$_ENV['STRIPE_WEBHOOK_SECRET'] = 'whsec_fixture';
$_ENV['STRIPE_MOCK_URL'] = "http://127.0.0.1:{$stripePort}";

use LjHoliday\App\Agent\AgentActionExecutor;
use LjHoliday\App\Agent\AgentProposalRepository;
use LjHoliday\App\Agent\AgentService;
use LjHoliday\App\Agent\AiProviderUncertainException;
use LjHoliday\App\Agent\AnthropicProvider;
use LjHoliday\App\Agent\CommercialResearchService;
use LjHoliday\App\Agent\ModelRouter;
use LjHoliday\App\Agent\ModelTier;
use LjHoliday\App\Agent\ObjectiveRepository;
use LjHoliday\App\Agent\OpportunityRepository;
use LjHoliday\App\Agent\PageContentFetcher;
use LjHoliday\App\Agent\ProspectRepository;
use LjHoliday\App\Agent\ResearchEvidenceRepository;
use LjHoliday\App\Agent\SearchProvider;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\AdministrativeExpenseRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\App\Commerce\StripeGateway;
use LjHoliday\App\Commerce\StripeProductService;
use LjHoliday\App\Communications\ContactRepository;
use LjHoliday\App\Communications\ConversationRepository;
use LjHoliday\App\Communications\MessageRepository;
use LjHoliday\App\Communications\OutboundMessageService;
use LjHoliday\App\Communications\SuppressionRepository;
use LjHoliday\App\Tasks\Handlers\AgentReasoningHandler;
use LjHoliday\App\Tasks\Handlers\SendOutboundMailHandler;
use LjHoliday\App\Tasks\TaskQueue;

$app = require dirname(__DIR__) . '/bootstrap/app.php';
require __DIR__ . '/support.php';
refuseInProduction($app);
$pdo = $app->container()->get(PDO::class);
acquireSharedTestLock($pdo);
$artifactGenerators = $app->container()->get(\LjHoliday\App\Agent\Artifacts\ArtifactGeneratorRegistry::class);

$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        $failures[] = $message;
    }
};

$taskType = 'test.agent.respond';
$respondentEmail = 'agent-reply@test-phase4.example';
$otherEmail = 'agent-unauthorized@test-phase4.example';
$leadEmail = 'agent-lead@test-phase4.example';

$respond = static function (array $response, int $status = 200) use ($fixtureDir): void {
    file_put_contents($fixtureDir . '/response.json', json_encode($response, JSON_THROW_ON_ERROR));
    file_put_contents($fixtureDir . '/status.txt', (string) $status);
    @unlink($fixtureDir . '/delay_ms.txt');
};
$anthropicResponse = static function (array $proposal, int $inputTokens = 100, int $outputTokens = 50, string $stopReason = 'end_turn'): array {
    return [
        'model' => 'claude-test-fixture',
        'content' => [['type' => 'text', 'text' => json_encode($proposal, JSON_THROW_ON_ERROR)]],
        'usage' => ['input_tokens' => $inputTokens, 'output_tokens' => $outputTokens],
        'stop_reason' => $stopReason,
    ];
};

// --- Test isolation: capture real operational state before touching any of it ---
$settings = $app->container()->get(OperationalSettings::class);
$originalSuspended = $settings->isSuspended();
$originalDailyBudget = $settings->get('ai_daily_budget_cents', '0');
$originalTotalCapital = $settings->get('total_operating_capital_cents', '0');
$originalResearchEnabled = $settings->get('research_enabled', 'false');
$originalPublicationEnabled = $settings->get('publication_enabled', 'false');

$productSlug = 'test-phase4-ebook';
$downloadFile = dirname(__DIR__) . '/storage/products/' . $productSlug . '.txt';

$cleanupData = static function () use ($pdo, $taskType, $respondentEmail, $otherEmail, $leadEmail, $productSlug, $downloadFile): void {
    $pdo->prepare('DELETE FROM agent_proposals WHERE task_type = ?')->execute([$taskType]);
    // AgentReasoningHandler reasons under its own fixed task_type ('objective.step'), not this
    // suite's ad-hoc one, and now records objective_id on every such proposal -- these must go
    // before the objectives delete below, or its FK refuses the delete.
    $pdo->prepare("DELETE FROM agent_proposals WHERE objective_id IN (SELECT id FROM objectives WHERE description LIKE 'test-phase4-objective%')")->execute();
    $pdo->prepare('DELETE FROM suppressions WHERE email = ?')->execute([$leadEmail]);
    $pdo->prepare("DELETE FROM activity_log WHERE category = 'agent' AND summary IN (?, ?, ?)")->execute([
        'Nothing needs a response yet.', 'Should never run.', 'Scheduled step.',
    ]);
    // prospects reference research_evidence, which can reference objectives -- both must be
    // gone before objectives (and the opportunities/product cleanup below) runs.
    $pdo->prepare("DELETE FROM prospects WHERE email LIKE '%test-phase4%'")->execute();
    $pdo->prepare("DELETE FROM research_evidence WHERE query LIKE 'test-phase4%'")->execute();

    $pdo->prepare("DELETE FROM opportunities WHERE description LIKE 'test-phase4-objective%' OR objective_id IN (SELECT id FROM objectives WHERE description LIKE 'test-phase4-objective%')")->execute();
    $pdo->prepare("DELETE FROM objectives WHERE description LIKE 'test-phase4-objective%'")->execute();

    $productId = $pdo->prepare('SELECT id FROM products WHERE slug = ?');
    $productId->execute([$productSlug]);
    $id = $productId->fetchColumn();
    if ($id !== false) {
        $pdo->prepare('DELETE FROM opportunities WHERE product_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM ledger_entries WHERE product_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$id]);
    }
    if (is_file($downloadFile)) {
        unlink($downloadFile);
    }

    // Calling the handler directly (not through a claimed Dispatcher run) enqueues its next run
    // each time without ever consuming a prior one; collapse back to the single pending row the
    // self-perpetuating invariant expects, rather than leaving duplicates in the real queue.
    $keepId = $pdo->query("SELECT MAX(id) FROM tasks WHERE task_type = 'agent.reason' AND status = 'pending'")->fetchColumn();
    if ($keepId !== false && $keepId !== null) {
        $pdo->prepare("DELETE FROM tasks WHERE task_type = 'agent.reason' AND status = 'pending' AND id != ?")->execute([$keepId]);
    }

    $contactIds = $pdo->prepare('SELECT id FROM contacts WHERE email IN (?, ?, ?)');
    $contactIds->execute([$respondentEmail, $otherEmail, $leadEmail]);
    $ids = $contactIds->fetchAll(PDO::FETCH_COLUMN);
    if ($ids !== []) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $pdo->prepare("DELETE FROM messages WHERE conversation_id IN (SELECT id FROM conversations WHERE contact_id IN ({$placeholders}))")->execute($ids);
        $pdo->prepare("DELETE FROM conversations WHERE contact_id IN ({$placeholders})")->execute($ids);
        $pdo->prepare("DELETE FROM contacts WHERE id IN ({$placeholders})")->execute($ids);
    }
};
$cleanup = static function () use (
    $cleanupData, $fixtureDir, $spoolDir, $searchFixtureDir, $stripeFixtureDir,
    $fixtureProcess, $searchFixtureProcess, $stripeFixtureProcess, $settings,
    $originalSuspended, $originalDailyBudget, $originalTotalCapital,
    $originalResearchEnabled, $originalPublicationEnabled,
): void {
    $cleanupData();

    // Restore exactly what was there before, never a hardcoded default.
    if ($originalSuspended) {
        $settings->suspend();
    } else {
        $settings->resume();
    }
    $settings->set('ai_daily_budget_cents', (string) $originalDailyBudget);
    $settings->set('total_operating_capital_cents', (string) $originalTotalCapital);
    $settings->set('research_enabled', (string) $originalResearchEnabled);
    $settings->set('publication_enabled', (string) $originalPublicationEnabled);

    foreach ([$fixtureProcess, $searchFixtureProcess, $stripeFixtureProcess] as $process) {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }
    foreach ([$fixtureDir, $spoolDir, $searchFixtureDir, $stripeFixtureDir] as $dir) {
        array_map('unlink', glob($dir . '/*') ?: []);
        @rmdir($dir);
    }
};

$cleanupData();

try {
    $agent = $app->container()->get(AgentService::class);
    $proposals = $app->container()->get(AgentProposalRepository::class);
    $activity = $app->container()->get(ActivityLog::class);
    $settings->resume();
    $settings->set('ai_daily_budget_cents', '0');
    $settings->set('total_operating_capital_cents', '10000');
    // Most of this suite exercises the authorized happy path for research/publication; their
    // own independent-activation gates are exercised separately and explicitly below.
    $settings->set('research_enabled', 'true');
    $settings->set('publication_enabled', 'true');
    $opportunities = $app->container()->get(OpportunityRepository::class);

    // --- 1. Safe by default: no budget means no provider call is ever attempted ---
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

    // --- 2. Suspension also blocks acting, before any provider call ---
    $settings->suspend();
    $blockedBySuspension = false;
    try {
        $agent->act($taskType, 'Say hello.', []);
    } catch (DomainException) {
        $blockedBySuspension = true;
    }
    $check($blockedBySuspension, 'suspension refuses to act before calling the provider');
    $settings->resume();

    // --- 3. A "note" action is always allowed: it only records a rationale ---
    $respond($anthropicResponse(['action_type' => 'note', 'action_payload' => ['summary' => 'Nothing needs a response yet.'], 'rationale' => 'No open question.'], inputTokens: 1000, outputTokens: 500));
    $result = $agent->act($taskType, 'Review this.', ['queue' => 'empty']);
    $check($result['status'] === 'executed', 'a note action is executed');
    $check(abs((float) $result['cost_cents'] - 2.0) < 0.0001, 'cost is computed from reported token usage and configured pricing');
    $noted = array_filter($activity->recent(10), static fn (array $e) => $e['category'] === 'agent' && str_contains($e['summary'], 'Nothing needs a response'));
    $check($noted !== [], 'a note action is recorded in the activity log');

    // --- 4. Finding: fractional-cent cost survives instead of rounding to zero ---
    $respond($anthropicResponse(['action_type' => 'note', 'action_payload' => ['summary' => 'Fractional cost check.'], 'rationale' => 'n/a'], inputTokens: 40, outputTokens: 10));
    $before = $proposals->costTodayCents();
    $result = $agent->act($taskType, 'Review this.', []);
    $expectedFraction = round(40 / 1000 * 1 + 10 / 1000 * 2, 4); // 0.06 cents
    $check(abs((float) $result['cost_cents'] - $expectedFraction) < 0.0001, 'a sub-cent cost is preserved, not rounded to zero');
    $check(abs(($proposals->costTodayCents() - $before) - $expectedFraction) < 0.0001, "today's committed cost reflects the fractional charge");
    $pdo->prepare('DELETE FROM activity_log WHERE category = ? AND summary = ?')->execute(['agent', 'Fractional cost check.']);

    // --- 5. Finding: a rejected proposal still carries whatever real cost the call incurred ---
    $respond($anthropicResponse(['action_type' => 'delete_everything', 'action_payload' => [], 'rationale' => 'n/a'], inputTokens: 100, outputTokens: 50));
    $beforeRejectedCost = $proposals->costTodayCents();
    $result = $agent->act($taskType, 'Draft a reply.', []);
    $check($result['status'] === 'rejected', 'an action type outside the fixed set is rejected');
    $check((float) $result['cost_cents'] > 0, 'a rejected action still shows the real cost of the call that produced it');
    $check(($proposals->costTodayCents() - $beforeRejectedCost) > 0, 'a rejected proposal\'s real cost still counts toward the budget -- it is not a refund');

    // --- 6. Finding: fail closed when pricing is not configured, before any HTTP call ---
    $unpriced = new AnthropicProvider([
        'api_key' => 'sk-ant-fixture', 'base_url' => "http://127.0.0.1:{$port}",
        'model' => 'claude-test-fixture', 'max_tokens' => 128,
        'input_price_per_million' => 0.0, 'cached_input_price_per_million' => null, 'output_price_per_million' => 20.0,
    ], $artifactGenerators);
    $failedClosed = false;
    try {
        $unpriced->estimateMaxCostCents('Draft a reply.', []);
    } catch (RuntimeException) {
        $failedClosed = true;
    }
    $check($failedClosed, 'zero input pricing refuses to estimate a cost rather than treating the call as free');
    $failedClosed = false;
    try {
        $unpriced->propose('x', 'y', []);
    } catch (RuntimeException) {
        $failedClosed = true;
    }
    $check($failedClosed, 'zero input pricing refuses to make a paid call at all');

    // --- 7. Finding: a reply is bound to the authorized conversation, never one the model names ---
    $contacts = $app->container()->get(ContactRepository::class);
    $conversations = $app->container()->get(ConversationRepository::class);

    $contact = $contacts->findOrCreate($respondentEmail);
    $conversation = $conversations->findOrCreate('support', (int) $contact['id'], 'Help with my order', 'test:agent-reply-thread');
    $otherContact = $contacts->findOrCreate($otherEmail);
    $otherConversation = $conversations->findOrCreate('support', (int) $otherContact['id'], 'Unrelated', 'test:agent-other-thread');

    $respond($anthropicResponse([
        'action_type' => 'reply',
        // The model tries to redirect the reply to someone else's conversation; it must be ignored.
        'action_payload' => ['conversation_id' => (int) $otherConversation['id'], 'body' => 'Happy to help with your order.'],
        'rationale' => 'Customer asked a simple question.',
    ]));
    $result = $agent->act($taskType, 'Draft a reply.', ['conversation_id' => (int) $conversation['id']]);
    $check($result['status'] === 'executed', 'a reply action is executed');

    $sentReply = $pdo->prepare("SELECT * FROM messages WHERE conversation_id = ? AND direction = 'outbound'");
    $sentReply->execute([$conversation['id']]);
    $replyRow = $sentReply->fetch();
    $check($replyRow !== false && $replyRow['body_text'] === 'Happy to help with your order.', 'the reply lands on the authorized conversation with the model\'s drafted body');
    $check($replyRow !== false && $replyRow['category'] === 'fulfillment', 'a reply to an existing conversation is fulfillment, not discretionary');

    $sentToOther = $pdo->prepare("SELECT * FROM messages WHERE conversation_id = ? AND direction = 'outbound'");
    $sentToOther->execute([$otherConversation['id']]);
    $check($sentToOther->fetch() === false, 'the model naming a different conversation_id never redirects the reply there');

    // --- 8. A reply with no authorized conversation_id in context is rejected outright ---
    $respond($anthropicResponse([
        'action_type' => 'reply',
        'action_payload' => ['conversation_id' => (int) $conversation['id'], 'body' => 'Hello.'],
        'rationale' => 'n/a',
    ]));
    $result = $agent->act($taskType, 'Draft a reply.', []);
    $check($result['status'] === 'rejected', 'a reply with no authorized conversation_id in context is rejected even if the model supplies one');

    // --- 9. Outreach is bound to its authorized recipient too, and is discretionary not fulfillment ---
    $evidence = $app->container()->get(ResearchEvidenceRepository::class);
    $prospects = $app->container()->get(ProspectRepository::class);
    $leadOpportunityId = $opportunities->propose(null, 'test-phase4-objective lead opportunity for prospect tests');
    $opportunities->evaluate($leadOpportunityId, 80, 'test setup approval', 'approved');
    $evidenceId = $evidence->record(null, 'test-phase4 lead source', 'manual-test', 'https://example.test/lead', 'A lead', 'Looks interested.');
    $evidence->recordRetrieval($evidenceId, 'fetched', 'We are always looking for new customers -- please contact us to get started.');
    $leadProspectId = $prospects->discover($leadEmail, 'email', $evidenceId, 'Found via test evidence.', $leadOpportunityId, 'https://example.test/lead', 'contact us');
    $prospects->qualify($leadProspectId, 'Qualified for the test.');

    $respond($anthropicResponse([
        'action_type' => 'outreach',
        // The model tries to name its own recipient; it must be ignored in favor of context.
        'action_payload' => ['to_email' => $otherEmail, 'subject' => 'A product you might like', 'body' => 'Thought you would want to know.'],
        'rationale' => 'Prospecting a lead.',
    ]));
    $result = $agent->act($taskType, 'Reach out to this lead.', ['identity' => 'sales', 'prospect_id' => $leadProspectId]);
    $check($result['status'] === 'executed', 'an outreach action is executed');
    $leadContact = $contacts->findOrCreate($leadEmail);
    $outreachMessage = $pdo->prepare("SELECT m.* FROM messages m JOIN conversations c ON c.id = m.conversation_id WHERE c.contact_id = ? AND m.direction = 'outbound'");
    $outreachMessage->execute([$leadContact['id']]);
    $outreachRow = $outreachMessage->fetch();
    $check($outreachRow !== false && $outreachRow['category'] === 'discretionary', 'agent-initiated outreach is discretionary correspondence, so suspension can hold it');
    $check($prospects->find($leadProspectId)['status'] === 'contacted', 'a successful outreach marks the prospect contacted');

    // --- 9b. Finding: acquisition history is coordinated across products -- a contacted prospect can never be targeted again ---
    $respond($anthropicResponse(['action_type' => 'outreach', 'action_payload' => ['subject' => 'Again', 'body' => 'Second attempt.'], 'rationale' => 'n/a']));
    $result = $agent->act($taskType, 'Reach out to this lead again.', ['identity' => 'sales', 'prospect_id' => $leadProspectId]);
    $check($result['status'] === 'rejected', 'a prospect already contacted can never be contacted again, from any task');

    // --- 9c. Re-discovering an email already on file never regresses its status (cross-product dedup) ---
    $rediscoveredId = $prospects->discover($leadEmail, 'email', $evidenceId, 'A different product rediscovers the same address.', $leadOpportunityId, 'https://example.test/lead', 'contact us');
    $check($rediscoveredId === $leadProspectId, 'rediscovering an email already on file resolves to the same prospect, never a duplicate');
    $check($prospects->find($leadProspectId)['status'] === 'contacted', 'rediscovery never regresses a prospect already contacted');

    // --- 10. Suspension held before claim already stops a discretionary send; revalidate at send time as a backstop ---
    $messages = $app->container()->get(MessageRepository::class);
    $sendHandler = $app->container()->get(SendOutboundMailHandler::class);
    $settings->suspend();
    $heldForSuspension = false;
    try {
        $sendHandler->handle(['message_id' => (int) $outreachRow['id']]);
    } catch (RuntimeException) {
        $heldForSuspension = true;
    }
    $settings->resume();
    $check($heldForSuspension, 'sending a discretionary message while suspended is revalidated and held at send time');
    $stillQueued = $messages->find((int) $outreachRow['id']);
    $check($stillQueued['status'] === 'queued', 'a message held for suspension is left queued for retry, not marked failed');

    // --- 11. Finding: suppression is revalidated immediately before sending, not only at compose time ---
    $suppressions = $app->container()->get(SuppressionRepository::class);
    $suppressions->suppress($leadEmail, 'test-phase4 unsubscribed after the message was already queued');
    $sendHandler->handle(['message_id' => (int) $outreachRow['id']]);
    $skipped = $messages->find((int) $outreachRow['id']);
    $check($skipped['status'] === 'failed', 'a recipient suppressed after composing is never sent, even though compose-time allowed it');
    $suppressions->remove($leadEmail);

    // --- 12. Finding: an unauthorized action type is still rejected ---
    $respond($anthropicResponse(['action_type' => 'delete_everything', 'action_payload' => [], 'rationale' => 'n/a']));
    $result = $agent->act($taskType, 'Draft a reply.', []);
    $check($result['status'] === 'rejected', 'an action type outside the fixed set is rejected');

    // --- 13. A malformed provider reply never becomes a trusted action, but its real cost is still settled ---
    $respond(['model' => 'claude-test-fixture', 'content' => [['type' => 'text', 'text' => 'not json at all']], 'usage' => ['input_tokens' => 10, 'output_tokens' => 5], 'stop_reason' => 'end_turn']);
    $threw = false;
    try {
        $agent->act($taskType, 'Draft a reply.', []);
    } catch (RuntimeException) {
        $threw = true;
    }
    $check($threw, 'a non-JSON provider reply fails rather than being trusted');
    $failedProposal = current(array_filter($proposals->recent(10), static fn (array $p) => $p['task_type'] === $taskType && $p['status'] === 'failed'));
    $check($failedProposal !== false, 'a failed provider call is recorded as failed, not silently dropped');
    $check((float) $failedProposal['cost_cents'] > 0, 'a malformed reply\'s real reported usage is still charged, since Anthropic still billed it');

    // --- 14. Finding: two concurrent calls can never together overspend the reservation ceiling ---
    $provider = $app->container()->get(ModelRouter::class)->clientFor(ModelTier::Frontier);
    $estimate = $provider->estimateMaxCostCents('Draft a reply.', []);
    // Headroom is on top of whatever today's budget has already committed from the steps above.
    $settings->set('ai_daily_budget_cents', (string) ($proposals->costTodayCents() + $estimate * 1.5));
    // Give the total-capital ceiling ample headroom so only the daily budget above is binding here.
    $settings->set('total_operating_capital_cents', (string) ($proposals->costAllTimeCents() + $estimate * 1000));
    $respond($anthropicResponse(['action_type' => 'note', 'action_payload' => ['summary' => 'Scheduled step.'], 'rationale' => 'n/a']), );
    file_put_contents($fixtureDir . '/delay_ms.txt', '400'); // hold the HTTP response open so both reservations overlap

    $launch = static function () use ($port): array {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/console', 'agent:act', 'test.agent.respond', 'Draft a reply.', '[]'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__),
            $_ENV,
        );

        return [$process, $pipes];
    };
    [$processA, $pipesA] = $launch();
    usleep(150_000); // let the first reservation land before the second is attempted
    [$processB, $pipesB] = $launch();

    stream_get_contents($pipesA[1]);
    stream_get_contents($pipesA[2]);
    stream_get_contents($pipesB[1]);
    stream_get_contents($pipesB[2]);
    fclose($pipesA[1]);
    fclose($pipesA[2]);
    fclose($pipesB[1]);
    fclose($pipesB[2]);
    $exitA = proc_close($processA);
    $exitB = proc_close($processB);
    @unlink($fixtureDir . '/delay_ms.txt');

    $check(($exitA === 0) !== ($exitB === 0), 'exactly one of two concurrent calls against a one-reservation budget succeeds');

    // --- 15. The spending ceiling, once reached, blocks further acting ---
    $settings->set('ai_daily_budget_cents', (string) $proposals->costTodayCents());
    $blockedAfterSpend = false;
    try {
        $respond($anthropicResponse(['action_type' => 'note', 'action_payload' => ['summary' => 'Should never run.'], 'rationale' => 'n/a']));
        $agent->act($taskType, 'Draft a reply.', []);
    } catch (DomainException) {
        $blockedAfterSpend = true;
    }
    $check($blockedAfterSpend, 'reaching the daily spending ceiling blocks further acting');

    // --- 16. The total operating-capital ceiling, not just the daily one, also blocks acting ---
    $settings->set('ai_daily_budget_cents', '100000');
    $settings->set('total_operating_capital_cents', (string) $proposals->costAllTimeCents());
    $blockedByTotalCapital = false;
    try {
        $respond($anthropicResponse(['action_type' => 'note', 'action_payload' => ['summary' => 'Should never run.'], 'rationale' => 'n/a']));
        $agent->act($taskType, 'Draft a reply.', []);
    } catch (DomainException) {
        $blockedByTotalCapital = true;
    }
    $check($blockedByTotalCapital, 'reaching the total authorized operating capital blocks acting even with daily budget to spare');
    $settings->set('total_operating_capital_cents', '10000');
    $settings->set('ai_daily_budget_cents', '100000');

    // --- 17. Finding: scheduled reasoning through the task dispatcher, not just manual CLI ---
    $objectives = $app->container()->get(ObjectiveRepository::class);
    $products = $app->container()->get(ProductRepository::class);
    $queue = $app->container()->get(TaskQueue::class);
    $reasoner = $app->container()->get(AgentReasoningHandler::class);

    $objectiveId = $objectives->create('test-phase4-objective: grow a small digital product line', 1);
    $respond($anthropicResponse([
        'action_type' => 'propose_opportunity',
        'action_payload' => ['objective_id' => $objectiveId, 'description' => 'test-phase4-objective opportunity candidate'],
        'rationale' => 'Nothing proposed yet.',
    ]));
    $tasksBefore = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE task_type = 'agent.reason'")->fetchColumn();
    $reasoner->handle([]);
    $tasksAfter = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE task_type = 'agent.reason'")->fetchColumn();
    $check($tasksAfter > $tasksBefore, 'scheduled reasoning re-enqueues its own next run, same as the other recurring tasks');

    $createdOpportunity = $opportunities->allForObjective($objectiveId);
    $check($createdOpportunity !== [] && str_contains($createdOpportunity[0]['description'], 'test-phase4-objective'), 'scheduled reasoning took a real bounded step on a due objective without any CLI invocation');

    $objectiveRow = $objectives->find($objectiveId);
    $check($objectiveRow['last_reasoned_at'] !== null, 'a reasoned-about objective records when it was last reasoned about, for the cooldown');

    $opportunities->evaluate($createdOpportunity[0]['id'], 80, 'test', 'approved');
    $countBefore = count($proposals->recent(50));
    $reasoner->handle([]); // immediately again: the cooldown should skip this objective
    $countAfter = count($proposals->recent(50));
    $check($countAfter === $countBefore, 'an objective reasoned about within the cooldown window is skipped on the next scheduled run');

    // --- 18. Commercial research: a real search is run, each result's own source page is actually retrieved, and both are persisted as evidence ---
    $researchObjectiveId = $objectives->create('test-phase4-objective: research-backed line', 1);
    file_put_contents($searchFixtureDir . '/search-results.json', json_encode([
        ['title' => 'Demand signal one', 'url' => "http://127.0.0.1:{$searchPort}/one", 'description' => 'People are asking for this.'],
        ['title' => 'Demand signal two', 'url' => "http://127.0.0.1:{$searchPort}/two", 'description' => 'A second signal.'],
    ], JSON_THROW_ON_ERROR));
    $respond($anthropicResponse([
        'action_type' => 'research_market',
        'action_payload' => ['query' => 'test-phase4 demand for a short ebook', 'objective_id' => $researchObjectiveId],
        'rationale' => 'Grounding the opportunity in real demand before proposing it.',
    ]));
    $result = $agent->act($taskType, 'Research this objective.', []);
    $check($result['status'] === 'executed', 'a research_market action is executed');
    $researchRows = $evidence->recentForObjective($researchObjectiveId);
    $check(count($researchRows) === 2, 'research_market persists every result it found as evidence');
    $check($researchRows[0]['provider'] === 'brave', 'evidence is attributed to the search provider that found it');
    $check($researchRows[0]['retrieval_status'] === 'fetched' && str_contains((string) $researchRows[0]['retrieved_excerpt'], 'looking for'), 'research_market actually retrieves each result\'s own source page, not just the search engine\'s snippet');
    $researchProposal = current(array_filter($proposals->recent(10), static fn (array $p) => $p['action_type'] === 'research_market'));
    $check($researchProposal !== false && $researchProposal['provider'] === 'brave', 'the research call itself is recorded in the same proposal ledger AI calls use, so its cost is included in the operating budget');

    // --- 18b. Finding: research_enabled is an independent activation control -- refused while false, even though discretionary activity is otherwise resumed ---
    $settings->set('research_enabled', 'false');
    $respond($anthropicResponse(['action_type' => 'research_market', 'action_payload' => ['query' => 'test-phase4 should not run', 'objective_id' => $researchObjectiveId], 'rationale' => 'n/a']));
    $result = $agent->act($taskType, 'Research this objective.', []);
    $check($result['status'] === 'rejected', 'research_market is refused while research_enabled is false');
    $settings->set('research_enabled', 'true');

    // --- 18c. Finding: research expenditure is reserved against the operating budget before the search runs, just like AI inference ---
    $researchCostAgent = new AgentService(
        $app->container()->get(ModelRouter::class),
        $proposals,
        new AgentActionExecutor(
            $app->container()->get(ContactRepository::class),
            $app->container()->get(ConversationRepository::class),
            $app->container()->get(OutboundMessageService::class),
            $activity,
            $objectives,
            $opportunities,
            $products,
            $prospects,
            $evidence,
            new CommercialResearchService(
                $app->container()->get(SearchProvider::class),
                $evidence,
                $app->container()->get(PageContentFetcher::class),
                $proposals,
                $settings,
                $app->container()->get(LedgerRepository::class),
                $app->container()->get(AdministrativeExpenseRepository::class),
                50.0, // a deliberately nonzero per-query cost, to prove it is actually reserved
            ),
            $app->container()->get(StripeProductService::class),
            $settings,
            dirname(__DIR__) . '/storage/products',
            $app->container()->get(\LjHoliday\App\Agent\Artifacts\ArtifactGeneratorRegistry::class),
        ),
        $settings,
        $activity,
        $app->container()->get(LedgerRepository::class),
        $app->container()->get(AdministrativeExpenseRepository::class),
    );
    $settings->set('ai_daily_budget_cents', (string) ($proposals->costTodayCents() + 25)); // enough headroom for the AI call's own worst-case reservation (scales with the configured output-token ceiling), not enough left over for a 50-cent query
    $respond($anthropicResponse(['action_type' => 'research_market', 'action_payload' => ['query' => 'test-phase4 should not run either', 'objective_id' => $researchObjectiveId], 'rationale' => 'n/a']));
    $result = $researchCostAgent->act($taskType, 'Research this objective.', []);
    $check($result['status'] === 'rejected', 'a research query whose real configured cost would exceed the remaining daily budget is refused before it runs');
    $settings->set('ai_daily_budget_cents', '100000');

    // --- 19. A prospect's authorization is checked in code, independent of the model's rationale ---
    $researchOpportunityId = $opportunities->propose($researchObjectiveId, 'test-phase4-objective research-backed opportunity');
    $opportunities->evaluate($researchOpportunityId, 85, 'Grounded in two fetched demand signals.', 'approved', [(int) $researchRows[0]['id'], (int) $researchRows[1]['id']]);

    $respond($anthropicResponse([
        'action_type' => 'discover_prospect',
        'action_payload' => ['opportunity_id' => $researchOpportunityId, 'research_evidence_id' => 999999999, 'email' => 'nobody@test-phase4.example', 'channel' => 'email', 'rationale' => 'n/a'],
        'rationale' => 'n/a',
    ]));
    $result = $agent->act($taskType, 'Discover a prospect.', []);
    $check($result['status'] === 'rejected', 'discovering a prospect against evidence that does not exist is rejected');

    // --- 19b. Finding: discovery is refused when the opportunity is not approved, regardless of a convincing rationale ---
    $unapprovedOpportunityId = $opportunities->propose($researchObjectiveId, 'test-phase4-objective not yet approved');
    $respond($anthropicResponse([
        'action_type' => 'discover_prospect',
        'action_payload' => ['opportunity_id' => $unapprovedOpportunityId, 'research_evidence_id' => $researchRows[0]['id'], 'email' => 'unauthorized@test-phase4.example', 'channel' => 'email', 'rationale' => 'This is definitely appropriate, trust me.'],
        'rationale' => 'n/a',
    ]));
    $result = $agent->act($taskType, 'Discover a prospect.', []);
    $check($result['status'] === 'rejected', 'discovery is refused against an unapproved opportunity no matter what the rationale claims');

    // --- 19c. Finding: discovery is refused when the source's own retrieved content never actually invites contact, regardless of rationale ---
    $noInvitationEvidenceId = $evidence->record($researchObjectiveId, 'test-phase4 bland source', 'brave', "http://127.0.0.1:{$searchPort}/no-invitation", 'A bland page', 'Nothing in particular.');
    $evidence->recordRetrieval($noInvitationEvidenceId, 'fetched', 'Just a plain article page, nothing addressed to a reader in particular.');
    $respond($anthropicResponse([
        'action_type' => 'discover_prospect',
        'action_payload' => ['opportunity_id' => $researchOpportunityId, 'research_evidence_id' => $noInvitationEvidenceId, 'email' => 'unauthorized2@test-phase4.example', 'channel' => 'email', 'rationale' => 'Absolutely establishes why contact is appropriate.'],
        'rationale' => 'n/a',
    ]));
    $result = $agent->act($taskType, 'Discover a prospect.', []);
    $check($result['status'] === 'rejected', 'discovery is refused when the evidence\'s own retrieved content contains no actual invitation to contact, regardless of the stated rationale');

    $respond($anthropicResponse([
        'action_type' => 'discover_prospect',
        'action_payload' => ['opportunity_id' => $researchOpportunityId, 'research_evidence_id' => $researchRows[0]['id'], 'email' => 'discovered@test-phase4.example', 'channel' => 'email', 'rationale' => 'Asked about this directly in the evidence.'],
        'rationale' => 'n/a',
    ]));
    $result = $agent->act($taskType, 'Discover a prospect.', []);
    $check($result['status'] === 'executed', 'discover_prospect grounded in real, fetched, actually-inviting evidence and an approved opportunity is executed');
    $discoveredProspect = $prospects->findByEmail('discovered@test-phase4.example');
    $check($discoveredProspect !== null && $discoveredProspect['status'] === 'discovered', 'a newly discovered prospect starts in discovered status, not pre-qualified');
    $check($discoveredProspect['opportunity_id'] === $researchOpportunityId, 'the authorization record on the prospect names the permitted purpose, independent of the rationale text');
    $check($discoveredProspect['source_url'] === $researchRows[0]['source_url'], 'the authorization record names the real source, copied from the evidence, not retyped');
    $check(in_array($discoveredProspect['contact_invitation_signal'], ['looking for', 'contact us'], true), 'the authorization record names the actual phrase that justified contact');

    // --- 20. A prospect cannot be qualified until it has actually been discovered first ---
    $respond($anthropicResponse(['action_type' => 'qualify_prospect', 'action_payload' => ['prospect_id' => 999999999, 'rationale' => 'n/a'], 'rationale' => 'n/a']));
    $result = $agent->act($taskType, 'Qualify a prospect.', []);
    $check($result['status'] === 'rejected', 'qualifying a prospect that does not exist is rejected');

    $respond($anthropicResponse(['action_type' => 'qualify_prospect', 'action_payload' => ['prospect_id' => (int) $discoveredProspect['id'], 'rationale' => 'Clear buying signal in the evidence.'], 'rationale' => 'n/a']));
    $result = $agent->act($taskType, 'Qualify a prospect.', []);
    $check($result['status'] === 'executed', 'qualify_prospect on a discovered prospect is executed');
    $check($prospects->find((int) $discoveredProspect['id'])['status'] === 'qualified', 'the prospect is now qualified for outreach');

    // --- 21. Product development: create_product generates and stores the real deliverable, not a placeholder path ---
    $tooShort = str_repeat('x', 10);
    $respond($anthropicResponse([
        'action_type' => 'create_product',
        'action_payload' => ['opportunity_id' => $createdOpportunity[0]['id'], 'slug' => $productSlug, 'name' => 'Test Phase 4 Ebook', 'product_type' => 'digital', 'content' => $tooShort],
        'rationale' => 'n/a',
    ]));
    $result = $agent->act($taskType, 'Create the product.', []);
    $check($result['status'] === 'rejected', 'a deliverable shorter than the minimum length is rejected');
    $check(!is_file($downloadFile), 'a rejected deliverable is never written to storage');

    $realContent = str_repeat('This is a real generated ebook about a focused topic. ', 10);
    $respond($anthropicResponse([
        'action_type' => 'create_product',
        'action_payload' => ['opportunity_id' => $createdOpportunity[0]['id'], 'slug' => $productSlug, 'name' => 'Test Phase 4 Ebook', 'product_type' => 'digital', 'content' => $realContent],
        'rationale' => 'n/a',
    ]));
    $result = $agent->act($taskType, 'Create the product.', []);
    $check($result['status'] === 'executed', 'create_product with a valid deliverable is executed');
    $check(is_file($downloadFile) && file_get_contents($downloadFile) === $realContent, 'the generated deliverable is actually written to storage/products, with its real content');
    $createdProduct = $products->find($productSlug);
    $check($createdProduct['metadata']['download_path'] === $productSlug . '.txt', 'the download_path is derived from the slug by the executor, never taken from the model');
    $check(!isset($createdProduct['metadata']['amount_cents']), 'a newly created digital product has no price yet -- pricing is a separate, later step');

    // --- 22. Product development: update_product_price provisions a real Stripe price, with deterministic duplicate prevention ---
    $respond($anthropicResponse([
        'action_type' => 'update_product_price',
        'action_payload' => ['slug' => $productSlug, 'amount_cents' => 1900, 'currency' => 'usd'],
        'rationale' => 'n/a',
    ]));
    $result = $agent->act($taskType, 'Price the product.', []);
    $check($result['status'] === 'executed', 'update_product_price is executed');
    $pricedProduct = $products->find($productSlug);
    $firstPriceId = $pricedProduct['metadata']['stripe_price_id'] ?? null;
    $check(is_string($firstPriceId) && $firstPriceId !== '', 'pricing a digital product provisions a real Stripe price id');
    $check(($pricedProduct['metadata']['stripe_product_id'] ?? '') !== '', 'pricing a digital product provisions a real Stripe product id');

    // Re-pricing at the exact same amount/currency must reuse the existing price, not create another.
    $respond($anthropicResponse(['action_type' => 'update_product_price', 'action_payload' => ['slug' => $productSlug, 'amount_cents' => 1900, 'currency' => 'usd'], 'rationale' => 'n/a']));
    $agent->act($taskType, 'Price the product again, unchanged.', []);
    $check($products->find($productSlug)['metadata']['stripe_price_id'] === $firstPriceId, 'repricing at an unchanged amount reuses the same Stripe price -- deterministic duplicate prevention');

    // Changing the amount must supersede the old price (deactivated) with a new one, not stack an unbounded number of them.
    $respond($anthropicResponse(['action_type' => 'update_product_price', 'action_payload' => ['slug' => $productSlug, 'amount_cents' => 2900, 'currency' => 'usd'], 'rationale' => 'n/a']));
    $agent->act($taskType, 'Reprice the product.', []);
    $secondPriceId = $products->find($productSlug)['metadata']['stripe_price_id'];
    $check($secondPriceId !== $firstPriceId, 'changing the price provisions a genuinely new Stripe price');
    $oldPriceFile = glob($stripeFixtureDir . '/' . $firstPriceId . '.json')[0] ?? null;
    $oldPriceData = $oldPriceFile !== null ? json_decode((string) file_get_contents($oldPriceFile), true, flags: JSON_THROW_ON_ERROR) : null;
    $check($oldPriceData !== null && $oldPriceData['active'] === false, 'the superseded price is deactivated, not left dangling as a second active price');

    // --- 22a. Finding: a lookup_key match on the shared Stripe account that is not LJHoliday's own (no matching metadata.ljholiday_slug) is never reused or modified ---
    $foreignSlug = 'test-phase4-foreign-collision';
    $foreignLookupKey = 'ljholiday-' . $foreignSlug;
    $foreignPriceId = 'price_test_' . bin2hex(random_bytes(8));
    file_put_contents($stripeFixtureDir . '/' . $foreignPriceId . '.json', json_encode([
        'id' => $foreignPriceId, 'object' => 'price', 'active' => true,
        'product' => 'prod_test_someoneElsesProduct', 'unit_amount' => 999, 'currency' => 'usd',
        'lookup_key' => $foreignLookupKey, 'metadata' => ['store_product' => 'shelfpress_offline_v1'],
    ], JSON_THROW_ON_ERROR));
    $stripeProducts = $app->container()->get(StripeProductService::class);
    try {
        $stripeProducts->ensureProductAndPrice($foreignSlug, 'Collision Probe', 1500, 'usd');
        $check(false, 'a lookup_key collision with a price lacking LJHoliday\'s own metadata is refused');
    } catch (RuntimeException $error) {
        $check(str_contains($error->getMessage(), 'not LJHoliday\'s own'), 'a lookup_key collision with a price lacking LJHoliday\'s own metadata is refused');
    }
    $foreignPriceAfter = json_decode((string) file_get_contents($stripeFixtureDir . '/' . $foreignPriceId . '.json'), true, flags: JSON_THROW_ON_ERROR);
    $check($foreignPriceAfter['active'] === true && $foreignPriceAfter['metadata'] === ['store_product' => 'shelfpress_offline_v1'], 'the foreign price itself is left completely untouched, neither deactivated nor relabeled');
    unlink($stripeFixtureDir . '/' . $foreignPriceId . '.json');

    // --- 22b. Finding: publication_enabled is an independent activation control, separate from suspend/resume ---
    $settings->set('publication_enabled', 'false');
    $respond($anthropicResponse(['action_type' => 'publish_product', 'action_payload' => ['slug' => $productSlug], 'rationale' => 'n/a']));
    $result = $agent->act($taskType, 'Publish the product.', []);
    $check($result['status'] === 'rejected', 'publish_product is refused while publication_enabled is false, even while discretionary activity is otherwise resumed');
    $check($products->find($productSlug)['status'] === 'draft', 'the product stays unpublished while publication is not enabled');

    $settings->set('publication_enabled', 'true');
    $respond($anthropicResponse(['action_type' => 'publish_product', 'action_payload' => ['slug' => $productSlug], 'rationale' => 'n/a']));
    $result = $agent->act($taskType, 'Publish the product.', []);
    $check($result['status'] === 'executed', 'publish_product succeeds once publication_enabled is explicitly true');
    $check($products->find($productSlug)['status'] === 'published', 'the product is now actually published');

    // --- 22c. Finding: Stripe test mode is enforced for every real Stripe call until live provisioning is separately authorized ---
    $liveKeyBlocked = false;
    try {
        (new StripeGateway([
            'checkout_enabled' => false, 'stripe_key' => 'sk_live_fakekeyfortest', 'stripe_webhook_secret' => '',
            'stripe_checkout_origin' => '', 'stripe_mock_url' => '', 'live_authorized' => false,
        ]))->client();
    } catch (RuntimeException $error) {
        $liveKeyBlocked = str_contains($error->getMessage(), 'test mode is enforced');
    }
    $check($liveKeyBlocked, 'a live-mode Stripe key is refused until COMMERCE_LIVE_AUTHORIZED is explicitly set');

    $liveKeyAllowed = true;
    try {
        (new StripeGateway([
            'checkout_enabled' => false, 'stripe_key' => 'sk_live_fakekeyfortest', 'stripe_webhook_secret' => '',
            'stripe_checkout_origin' => '', 'stripe_mock_url' => '', 'live_authorized' => true,
        ]))->client();
    } catch (RuntimeException) {
        $liveKeyAllowed = false;
    }
    $check($liveKeyAllowed, 'a live-mode Stripe key is accepted once COMMERCE_LIVE_AUTHORIZED is explicitly set');

    $testKeyAlwaysAllowed = true;
    try {
        (new StripeGateway([
            'checkout_enabled' => false, 'stripe_key' => 'sk_test_fixture', 'stripe_webhook_secret' => '',
            'stripe_checkout_origin' => '', 'stripe_mock_url' => '', 'live_authorized' => false,
        ]))->client();
    } catch (RuntimeException) {
        $testKeyAlwaysAllowed = false;
    }
    $check($testKeyAlwaysAllowed, 'a test-mode Stripe key always works regardless of COMMERCE_LIVE_AUTHORIZED');

    // --- 23. Financial controls: a provider call that produces no HTTP response at all stays uncertain, not a guessed zero cost ---
    $deadPort = $findPort(); // nothing is listening here
    $deadRouter = new ModelRouter([
        'timeout_seconds' => 30,
        'output_tokens' => 128,
        'anthropic' => ['api_key' => 'sk-ant-fixture', 'base_url' => "http://127.0.0.1:{$deadPort}"],
        'openai' => ['api_key' => '', 'base_url' => 'https://api.openai.com'],
        'ollama' => ['url' => 'http://127.0.0.1:11434'],
        'tiers' => [
            'frontier' => [
                'enabled' => true, 'provider' => 'anthropic', 'name' => 'claude-test-fixture',
                'input_price_per_million' => 10.0, 'cached_input_price_per_million' => null, 'output_price_per_million' => 20.0,
            ],
            'cheap' => ['enabled' => false, 'provider' => '', 'name' => '', 'input_price_per_million' => 0.0, 'cached_input_price_per_million' => null, 'output_price_per_million' => 0.0],
            'in_house' => ['enabled' => false, 'provider' => '', 'name' => '', 'input_price_per_million' => 0.0, 'cached_input_price_per_million' => null, 'output_price_per_million' => 0.0],
        ],
    ], $artifactGenerators);
    $deadProvider = $deadRouter->clientFor(ModelTier::Frontier);
    $uncertainAgent = new AgentService(
        $deadRouter,
        $proposals,
        $app->container()->get(AgentActionExecutor::class),
        $settings,
        $activity,
        $app->container()->get(LedgerRepository::class),
        $app->container()->get(AdministrativeExpenseRepository::class),
    );
    $threwUncertain = false;
    try {
        $uncertainAgent->act($taskType, 'Draft a reply.', []);
    } catch (AiProviderUncertainException) {
        $threwUncertain = true;
    }
    $check($threwUncertain, 'a provider call with no response at all raises uncertainty, not a definite failure');

    $uncertainProposal = current(array_filter($proposals->recent(5), static fn (array $p) => $p['task_type'] === $taskType && $p['status'] === 'uncertain'));
    $check($uncertainProposal !== false, 'the proposal is left in an uncertain state awaiting reconciliation');
    // AgentService::act() logs the uncertain call with requiresOwnerAttention: true, which
    // enqueues an owner_notification.immediate task carrying subject_type: 'agent_proposal' and
    // this exact, real proposal id -- a uniquely identifying reference to a record this test
    // itself owns, never a before/after id diff that an unrelated concurrent notification could
    // be swept up in.
    $uncertainProposalNotificationTaskIds = $pdo->prepare(
        "SELECT id FROM tasks WHERE task_type = 'owner_notification.immediate'
         AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.subject_type')) = 'agent_proposal'
         AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.subject_id')) = ?",
    );
    $uncertainProposalNotificationTaskIds->execute([(string) $uncertainProposal['id']]);
    $uncertainProposalNotificationTaskIds = array_map('intval', $uncertainProposalNotificationTaskIds->fetchAll(PDO::FETCH_COLUMN));
    $check(count($uncertainProposalNotificationTaskIds) === 1, 'the uncertain call enqueues exactly one owner notification, tied to this exact proposal');
    $reservedEstimate = $deadProvider->estimateMaxCostCents('Draft a reply.', []);
    $check(abs((float) $uncertainProposal['cost_cents'] - $reservedEstimate) < 0.0001, 'an uncertain proposal keeps its full worst-case reservation, never settled to a guessed cost');
    $check(($proposals->costTodayCents()) >= $reservedEstimate, 'an uncertain proposal still counts at its reserved cost against the budget until reconciled');

    $proposals->resolveUncertain((int) $uncertainProposal['id'], 0.0123);
    $resolved = $proposals->find((int) $uncertainProposal['id']);
    $check($resolved['status'] === 'failed' && abs((float) $resolved['cost_cents'] - 0.0123) < 0.0001, 'reconciling an uncertain proposal against the provider\'s own billing record settles its real cost');
} finally {
    if (isset($uncertainProposalNotificationTaskIds) && $uncertainProposalNotificationTaskIds !== []) {
        $placeholders = implode(',', array_fill(0, count($uncertainProposalNotificationTaskIds), '?'));
        $pdo->prepare("DELETE FROM tasks WHERE id IN ({$placeholders})")->execute(array_values($uncertainProposalNotificationTaskIds));
    }
    $cleanup();
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Agent tests passed.\n");
