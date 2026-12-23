<?php

declare(strict_types=1);

/**
 * Exercises the three corrections made to the autonomous reasoning architecture, against a
 * real loopback Anthropic fixture (no network access, no real AI credential):
 *
 * 1. Capability-driven instructions -- ProposalContract::systemPrompt() and each reasoning
 *    cycle's manufacturing_capabilities are generated from ArtifactGeneratorRegistry itself,
 *    never a separately maintained description of the same formats.
 * 2. Decision feedback -- a reasoning cycle sees its own objective's real prior rejections
 *    (reason and payload), not another objective's history and not merely a status.
 * 3. Repetition prevention -- three consecutive rejections of the same action for the same
 *    reason, on one objective, auto-blocks it; a different reason breaks the streak; an
 *    independent objective's own count is never combined with another's.
 *
 * Also reproduces the real failure this corrected (a digital product proposed with no format/
 * spec against an opportunity whose own text claims a non-default format), using a generic
 * priced-itemization example throughout, never the business's own real cash-flow product or
 * strategy -- these corrections apply to every registered format, not to one product.
 */

use LjHoliday\App\Agent\AgentProposalRepository;
use LjHoliday\App\Agent\Artifacts\ArtifactGeneratorRegistry;
use LjHoliday\App\Agent\ObjectiveRepository;
use LjHoliday\App\Agent\OpportunityRepository;
use LjHoliday\App\Agent\ProposalContract;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\App\Tasks\Handlers\AgentReasoningHandler;
use PhpOffice\PhpSpreadsheet\IOFactory;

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

$fixtureDir = sys_get_temp_dir() . '/ljholiday-reasoning-architecture-' . bin2hex(random_bytes(8));
mkdir($fixtureDir);
$port = $findPort();
$process = proc_open(
    ['php', '-S', "127.0.0.1:{$port}", '-t', __DIR__ . '/fixtures', __DIR__ . '/fixtures/anthropic-server.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    null,
    ['LJHOLIDAY_FIXTURE_DIR' => $fixtureDir],
);
if (!is_resource($process)) {
    fwrite(STDERR, "Could not start the Anthropic fixture server.\n");
    exit(1);
}
$waitForPort($port);

$_ENV['AI_API_KEY'] = 'sk-ant-reasoning-architecture-fixture';
$_ENV['AI_API_BASE'] = "http://127.0.0.1:{$port}";
$_ENV['AI_MODEL'] = 'claude-test-fixture';
$_ENV['AI_INPUT_PRICE_CENTS_PER_1K'] = '1';
$_ENV['AI_OUTPUT_PRICE_CENTS_PER_1K'] = '2';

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
$anthropicResponse = static function (array $proposal, int $inputTokens = 200, int $outputTokens = 80): array {
    return [
        'model' => 'claude-test-fixture',
        'content' => [['type' => 'text', 'text' => json_encode($proposal, JSON_THROW_ON_ERROR)]],
        'usage' => ['input_tokens' => $inputTokens, 'output_tokens' => $outputTokens],
        'stop_reason' => 'end_turn',
    ];
};
/** The real context (not just the prompt string) the most recent call actually sent, decoded from the fixture's own captured request. */
$lastSentContext = static function () use ($fixtureDir): array {
    $request = json_decode((string) file_get_contents($fixtureDir . '/request.json'), true, flags: JSON_THROW_ON_ERROR);
    $userText = $request['messages'][0]['content'];
    $marker = "\n\nContext:\n";
    $jsonStart = strpos($userText, $marker) + strlen($marker);

    return json_decode(substr($userText, $jsonStart), true, flags: JSON_THROW_ON_ERROR);
};

$objectives = $app->container()->get(ObjectiveRepository::class);
$opportunities = $app->container()->get(OpportunityRepository::class);
$proposals = $app->container()->get(AgentProposalRepository::class);
$products = $app->container()->get(ProductRepository::class);
$registry = $app->container()->get(ArtifactGeneratorRegistry::class);
$reasoner = $app->container()->get(AgentReasoningHandler::class);
$settings = $app->container()->get(OperationalSettings::class);

$taskType = 'objective.step'; // the real task type AgentReasoningHandler::reasonAbout() invokes AgentService::act() under
$originalSuspended = $settings->isSuspended();
$originalDailyBudget = $settings->get('ai_daily_budget_cents', '0');
$originalTotalCapital = $settings->get('total_operating_capital_cents', '0');
$settings->resume();
$settings->set('ai_daily_budget_cents', '100000');
$settings->set('total_operating_capital_cents', '1000000');

$storageDir = dirname(__DIR__) . '/storage/products';
$objectiveIds = [];
$productSlugs = [];

$cleanup = static function () use (
    $pdo, $taskType, $settings, $originalSuspended, $originalDailyBudget, $originalTotalCapital,
    &$objectiveIds, &$productSlugs, $storageDir,
): void {
    $pdo->prepare('DELETE FROM agent_proposals WHERE task_type = ?')->execute([$taskType]);
    foreach ($productSlugs as $slug) {
        $product = $pdo->prepare('SELECT id FROM products WHERE slug = ?');
        $product->execute([$slug]);
        $id = $product->fetchColumn();
        if ($id !== false) {
            $pdo->prepare('DELETE FROM opportunities WHERE product_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$id]);
        }
        foreach ([$storageDir . '/' . $slug . '.txt', $storageDir . '/' . $slug . '.xlsx'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
    foreach ($objectiveIds as $id) {
        $pdo->prepare('DELETE FROM opportunities WHERE objective_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM objectives WHERE id = ?')->execute([$id]);
    }
    $settings->set('ai_daily_budget_cents', $originalDailyBudget);
    $settings->set('total_operating_capital_cents', $originalTotalCapital);
    if ($originalSuspended) {
        $settings->suspend();
    } else {
        $settings->resume();
    }
};

try {
    // --- 1. Capability-driven instructions: the reasoning contract's format instructions are
    // the registry's own generated text, not a second, hand-written description of the same
    // formats -- so the reasoning and execution contracts cannot drift apart. ---
    $systemPrompt = ProposalContract::systemPrompt($registry);
    $check(
        str_contains($systemPrompt, $registry->promptInstructions()),
        'the reasoning contract embeds the registry\'s own generated format instructions verbatim',
    );
    foreach ($registry->all() as $spec) {
        $check(
            str_contains($systemPrompt, $spec->generator->promptInstructions()),
            "the reasoning contract includes {$spec->key}'s own real instructions, not a separate description of it",
        );
    }
    $check(
        str_contains($systemPrompt, '"format"') && str_contains($systemPrompt, '"spec"'),
        'create_product\'s digital-product instructions name format and spec, not only a bare content string',
    );

    // --- 2 & 4(a-b). Decision feedback, and reproducing proposal #15's real failure: a digital
    // product proposed with no format/spec, against an opportunity whose own text claims a
    // format other than the default -- generic priced-itemization content throughout, never
    // the business's own real product. ---
    $objectiveIds[] = $feedbackObjectiveId = $objectives->create(
        'test-phase9-objective: sell a small priced-itemization spreadsheet to clients',
        1,
    );
    $feedbackOpportunityId = $opportunities->propose(
        $feedbackObjectiveId,
        'test-phase9: a small priced-itemization spreadsheet product for freelance invoicing',
    );
    $opportunities->evaluate($feedbackOpportunityId, 80, 'test fixture rationale', 'approved');
    $productSlugs[] = $feedbackSlug = 'test-phase9-product';

    $noFormatPayload = [
        'opportunity_id' => $feedbackOpportunityId,
        'slug' => $feedbackSlug,
        'name' => 'Test Phase 9 Product',
        'product_type' => 'digital',
        // No format/spec at all -- the executor's own documented, unchanged backward-compatible
        // default (plain content, implicitly markdown.text) -- exactly proposal #15's shape.
        'content' => str_repeat('Generic filler deliverable text for a non-spreadsheet product. ', 4),
    ];

    $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$feedbackObjectiveId]);
    $respond($anthropicResponse(['action_type' => 'create_product', 'action_payload' => $noFormatPayload, 'rationale' => 'test rationale']));
    $reasoner->handle([]);

    $firstProposal = $proposals->recentForObjective($feedbackObjectiveId, 1)[0];
    $check($firstProposal['status'] === 'rejected', 'a digital product defaulting to markdown.text against a spreadsheet-claiming opportunity is rejected, not executed');
    $check(
        str_contains((string) $firstProposal['rejection_reason'], 'spreadsheet.xlsx') && str_contains((string) $firstProposal['rejection_reason'], 'markdown.text'),
        'the rejection names the real claimed format and the real format actually used',
    );
    $check($objectives->find($feedbackObjectiveId)['status'] === 'active', 'a single rejection does not block the objective');

    // Second cycle: the exact same mistake proposed again -- inspect what this cycle's own
    // context actually sent the provider, before it responds, to confirm the previous
    // rejection's real reason and payload are present, not merely its existence.
    $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$feedbackObjectiveId]);
    $respond($anthropicResponse(['action_type' => 'create_product', 'action_payload' => $noFormatPayload, 'rationale' => 'test rationale']));
    $reasoner->handle([]);

    $sentContext = $lastSentContext();
    $sentRecentProposals = $sentContext['recent_proposals'] ?? [];
    $check($sentRecentProposals !== [], 'the second cycle\'s own context actually includes recent_proposals for this objective');
    $check(
        isset($sentRecentProposals[0]['rejection_reason']) && str_contains((string) $sentRecentProposals[0]['rejection_reason'], 'spreadsheet.xlsx'),
        'the context sent to the provider carries the previous rejection\'s real reason, not merely a status',
    );
    $check(
        isset($sentRecentProposals[0]['action_payload']['content']),
        'the context sent to the provider carries the previous rejection\'s real action_payload, decoded, not an opaque string',
    );
    $sentCapabilities = $sentContext['manufacturing_capabilities'] ?? [];
    $spreadsheetCapability = null;
    foreach ($sentCapabilities as $capability) {
        if (($capability['format_key'] ?? null) === 'spreadsheet.xlsx') {
            $spreadsheetCapability = $capability;
        }
    }
    $check(
        $spreadsheetCapability !== null && ($spreadsheetCapability['spec_instructions'] ?? null) === $registry->find('spreadsheet.xlsx')->generator->promptInstructions(),
        'the context sent to the provider tells it exactly how to build a valid spreadsheet.xlsx spec, the same instructions the reasoning contract itself uses',
    );

    // --- 3. Repetition prevention: a third consecutive rejection of the same action for the
    // same reason automatically blocks the objective and notifies the owner. ---
    $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$feedbackObjectiveId]);
    $respond($anthropicResponse(['action_type' => 'create_product', 'action_payload' => $noFormatPayload, 'rationale' => 'test rationale']));
    $reasoner->handle([]);

    $afterThird = $objectives->find($feedbackObjectiveId);
    $check($afterThird['status'] === 'blocked', 'three consecutive equivalent rejections automatically block the objective');
    $blockTaskId = $reasoner->lastObjectiveBlockedNotificationTaskId();
    $check($blockTaskId !== null, 'auto-blocking on repeated rejection notifies the owner by exact task id');
    if ($blockTaskId !== null) {
        // lastObjectiveBlockedNotificationTaskId() is the owner_notification.immediate task
        // id activity_log->record() enqueued, not an activity_log row id -- its own payload
        // carries the real summary that was recorded.
        $blockTaskRow = $pdo->prepare('SELECT payload FROM tasks WHERE id = ?');
        $blockTaskRow->execute([$blockTaskId]);
        $blockPayload = json_decode((string) $blockTaskRow->fetchColumn(), true);
        $check(
            is_array($blockPayload) && str_contains((string) ($blockPayload['summary'] ?? ''), (string) $feedbackObjectiveId),
            'the notification names the real blocked objective',
        );
    }
    $check($products->find($feedbackSlug) === null, 'no product row was ever created for the repeatedly-refused proposal');

    // A cycle after blocking never reconsiders this objective -- its history is untouched.
    $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$feedbackObjectiveId]);
    $reasoner->handle([]);
    $check(count($proposals->recentForObjective($feedbackObjectiveId, 10)) === 3, 'a blocked objective is never reasoned about again -- its proposal history stops growing');

    // --- 3b. A different rejection reason breaks the streak; a fresh run of three consecutive
    // equivalent rejections after that still blocks. ---
    $objectiveIds[] = $streakObjectiveId = $objectives->create('test-phase9-objective: streak-reset behavior', 1);
    $streakOpportunityId = $opportunities->propose($streakObjectiveId, 'test-phase9: a small priced-itemization spreadsheet for streak-reset testing');
    $opportunities->evaluate($streakOpportunityId, 80, 'test fixture rationale', 'approved');
    $productSlugs[] = $streakSlug = 'test-phase9-streak-product';

    $reasonXPayload = ['opportunity_id' => $streakOpportunityId, 'slug' => $streakSlug, 'name' => 'Streak Test Product', 'product_type' => 'digital', 'content' => str_repeat('Generic filler text. ', 10)];
    // A differently-shaped failure against the same action_type: missing a required field
    // produces a distinct, unrelated rejection_reason (reason Y), never a spreadsheet claim.
    $reasonYPayload = ['opportunity_id' => $streakOpportunityId, 'slug' => $streakSlug, 'product_type' => 'digital', 'content' => 'x'];

    foreach ([$reasonXPayload, $reasonXPayload, $reasonYPayload] as $payload) {
        $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$streakObjectiveId]);
        $respond($anthropicResponse(['action_type' => 'create_product', 'action_payload' => $payload, 'rationale' => 'test rationale']));
        $reasoner->handle([]);
    }
    $check($objectives->find($streakObjectiveId)['status'] === 'active', 'two equivalent rejections followed by a differently-reasoned one does not reach three in a row, so the objective is not blocked');

    foreach ([$reasonYPayload, $reasonYPayload] as $payload) {
        $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$streakObjectiveId]);
        $respond($anthropicResponse(['action_type' => 'create_product', 'action_payload' => $payload, 'rationale' => 'test rationale']));
        $reasoner->handle([]);
    }
    $check($objectives->find($streakObjectiveId)['status'] === 'blocked', 'three fresh consecutive rejections of reason Y, following a broken streak, still auto-block the objective');

    // --- 3c. An independent objective's own rejection count is never combined with another
    // objective's -- a single rejection, even naming the exact same action_type and
    // rejection_reason as an objective that has already been auto-blocked, does not itself
    // block a different objective that has only seen that one rejection. ---
    $objectiveIds[] = $independentObjectiveId = $objectives->create('test-phase9-objective: independent of another objective\'s streak', 1);
    $independentOpportunityId = $opportunities->propose($independentObjectiveId, 'test-phase9: a small priced-itemization spreadsheet for independence testing');
    $opportunities->evaluate($independentOpportunityId, 80, 'test fixture rationale', 'approved');
    $productSlugs[] = $independentSlug = 'test-phase9-independent-product';

    $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$independentObjectiveId]);
    $respond($anthropicResponse([
        'action_type' => 'create_product',
        'action_payload' => ['opportunity_id' => $independentOpportunityId, 'slug' => $independentSlug, 'name' => 'Independent Test Product', 'product_type' => 'digital', 'content' => str_repeat('x', 300)],
        'rationale' => 'test rationale',
    ]));
    $reasoner->handle([]);
    $check($objectives->find($independentObjectiveId)['status'] === 'active', 'a single rejection on a fresh, independent objective never blocks it, regardless of another objective\'s own already-blocked streak');
    $check(count($proposals->recentForObjective($independentObjectiveId, 10)) === 1, 'an independent objective\'s own proposal history contains only its own proposals');

    // --- 4(c). A correctly specified spreadsheet proposal, driven through the full reasoning
    // and provider pipeline, produces a real, independently-reloadable XLSX deliverable with a
    // working formula -- a generic priced itemization, never the business's own real product. ---
    $objectiveIds[] = $xlsxObjectiveId = $objectives->create('test-phase9-objective: deliver a correctly specified spreadsheet', 1);
    $xlsxOpportunityId = $opportunities->propose($xlsxObjectiveId, 'test-phase9: a small priced-itemization spreadsheet for a freelance client');
    $opportunities->evaluate($xlsxOpportunityId, 85, 'test fixture rationale', 'approved');
    $productSlugs[] = $xlsxSlug = 'test-phase9-xlsx-product';

    $validSpec = [
        'sheets' => [[
            'name' => 'Itemization',
            'columns' => [
                ['header' => 'Item', 'type' => 'text'],
                ['header' => 'Quantity', 'type' => 'number'],
                ['header' => 'Unit Price', 'type' => 'currency'],
                ['header' => 'Total', 'type' => 'currency'],
            ],
            'rows' => [
                ['Widget', 3, 9.99, '=B2*C2'],
                ['Gadget', 2, 14.50, '=B3*C3'],
            ],
        ]],
    ];
    $pdo->prepare('UPDATE objectives SET last_reasoned_at = NULL WHERE id = ?')->execute([$xlsxObjectiveId]);
    $respond($anthropicResponse([
        'action_type' => 'create_product',
        'action_payload' => [
            'opportunity_id' => $xlsxOpportunityId,
            'slug' => $xlsxSlug,
            'name' => 'Test Priced Itemization',
            'product_type' => 'digital',
            'format' => 'spreadsheet.xlsx',
            'spec' => $validSpec,
        ],
        'rationale' => 'test rationale',
    ]));
    $reasoner->handle([]);

    $xlsxProposal = $proposals->recentForObjective($xlsxObjectiveId, 1)[0];
    $check($xlsxProposal['status'] === 'executed', 'a correctly specified spreadsheet.xlsx proposal, built to its own registry instructions, is executed, not rejected');

    $xlsxProduct = $products->find($xlsxSlug);
    $check($xlsxProduct !== null, 'the correctly specified proposal created a real product row');
    $check(($xlsxProduct['metadata']['download_path'] ?? null) === "{$xlsxSlug}.xlsx", 'the deliverable is stored with the real .xlsx extension');

    $xlsxPath = $storageDir . '/' . $xlsxSlug . '.xlsx';
    $check(is_file($xlsxPath), 'the generated spreadsheet actually exists on disk');
    if (is_file($xlsxPath)) {
        $reloaded = IOFactory::load($xlsxPath);
        $sheet = $reloaded->getSheet(0);
        $check($sheet->getTitle() === 'Itemization', 'the reloaded workbook has the spec\'s own sheet name');
        $check($sheet->getCell('D2')->getCalculatedValue() == 29.97, 'the first row\'s Total formula actually calculates (3 * 9.99 = 29.97)'); // phpcs:ignore -- PhpSpreadsheet may return int or float
        $check($sheet->getCell('D3')->getCalculatedValue() == 29.00, 'the second row\'s Total formula actually calculates (2 * 14.50 = 29.00)'); // phpcs:ignore -- PhpSpreadsheet may return int or float
    }
} finally {
    $cleanup();
    proc_terminate($process);
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Reasoning architecture corrections tests passed.\n");
