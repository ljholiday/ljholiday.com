<?php

declare(strict_types=1);

/**
 * Exercises the reasoning tier architecture -- ModelTier, ModelPricing, ModelRouter and the
 * OpenAI/Ollama providers added alongside Anthropic -- against real loopback fixtures, no
 * network access and no real AI credential. Covers: the legacy single-model configuration's
 * pricing conversion and fallback into the frontier tier, tier enable/fallback resolution
 * (including falling back on a missing shared credential, and failing closed when neither the
 * requested tier nor frontier can resolve), each new provider's own transport, and -- the
 * central safety property this feature must never weaken -- that AgentService's
 * estimate-then-reserve-then-call sequence runs identically whether a tier resolves directly
 * or falls back, so fallback can never spend what a properly configured tier would not also
 * have been allowed to.
 */

use LjHoliday\App\Agent\AgentActionExecutor;
use LjHoliday\App\Agent\AgentProposalRepository;
use LjHoliday\App\Agent\AgentService;
use LjHoliday\App\Agent\AiProviderException;
use LjHoliday\App\Agent\AiProviderUncertainException;
use LjHoliday\App\Agent\Artifacts\ArtifactGeneratorRegistry;
use LjHoliday\App\Agent\ModelPricing;
use LjHoliday\App\Agent\ModelRouter;
use LjHoliday\App\Agent\ModelTier;
use LjHoliday\App\Agent\UnavailableAiProvider;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\AdministrativeExpenseRepository;
use LjHoliday\App\Business\LedgerRepository;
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
$startFixture = static function (string $script, string $fixtureDir) use ($findPort, $waitForPort): array {
    $port = $findPort();
    $process = proc_open(
        ['php', '-S', "127.0.0.1:{$port}", '-t', __DIR__ . '/fixtures', __DIR__ . '/fixtures/' . $script],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        ['LJHOLIDAY_FIXTURE_DIR' => $fixtureDir],
    );
    if (!is_resource($process)) {
        fwrite(STDERR, "Could not start fixture server {$script}.\n");
        exit(1);
    }
    $waitForPort($port);

    return [$process, $port];
};

$anthropicFixtureDir = sys_get_temp_dir() . '/ljholiday-model-router-anthropic-' . bin2hex(random_bytes(8));
$openAiFixtureDir = sys_get_temp_dir() . '/ljholiday-model-router-openai-' . bin2hex(random_bytes(8));
$ollamaFixtureDir = sys_get_temp_dir() . '/ljholiday-model-router-ollama-' . bin2hex(random_bytes(8));
mkdir($anthropicFixtureDir);
mkdir($openAiFixtureDir);
mkdir($ollamaFixtureDir);

[$anthropicProcess, $anthropicPort] = $startFixture('anthropic-server.php', $anthropicFixtureDir);
[$openAiProcess, $openAiPort] = $startFixture('openai-server.php', $openAiFixtureDir);
[$ollamaProcess, $ollamaPort] = $startFixture('ollama-server.php', $ollamaFixtureDir);

// Legacy single-model env vars, read by config/config.php's frontier-tier fallback -- proves
// an existing deployment's configuration keeps working unchanged under the new architecture.
$_ENV['AI_API_KEY'] = 'sk-ant-fixture';
$_ENV['AI_API_BASE'] = "http://127.0.0.1:{$anthropicPort}";
$_ENV['AI_MODEL'] = 'claude-test-fixture';
$_ENV['AI_INPUT_PRICE_CENTS_PER_1K'] = '1.5';
$_ENV['AI_OUTPUT_PRICE_CENTS_PER_1K'] = '2.5';

$app = require dirname(__DIR__) . '/bootstrap/app.php';
require __DIR__ . '/support.php';
refuseInProduction($app);
$pdo = $app->container()->get(PDO::class);
acquireSharedTestLock($pdo);
$artifactGenerators = new ArtifactGeneratorRegistry();

$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        $failures[] = $message;
    }
};

$taskType = 'test.model-router';
$settings = $app->container()->get(OperationalSettings::class);
$proposals = $app->container()->get(AgentProposalRepository::class);
$originalSuspended = $settings->isSuspended();
$originalDailyBudget = $settings->get('ai_daily_budget_cents', '0');
$originalTotalCapital = $settings->get('total_operating_capital_cents', '0');
$settings->resume();
$settings->set('ai_daily_budget_cents', '100000');
$settings->set('total_operating_capital_cents', '1000000');

$cleanup = static function () use ($pdo, $taskType, $settings, $originalSuspended, $originalDailyBudget, $originalTotalCapital): void {
    $pdo->prepare('DELETE FROM agent_proposals WHERE task_type = ?')->execute([$taskType]);
    $settings->set('ai_daily_budget_cents', $originalDailyBudget);
    $settings->set('total_operating_capital_cents', $originalTotalCapital);
    if ($originalSuspended) {
        $settings->suspend();
    } else {
        $settings->resume();
    }
};

$respond = static function (string $fixtureDir, array $response, int $status = 200): void {
    file_put_contents($fixtureDir . '/response.json', json_encode($response, JSON_THROW_ON_ERROR));
    file_put_contents($fixtureDir . '/status.txt', (string) $status);
};
$anthropicProposalResponse = static function (array $proposal, int $inputTokens = 100, int $outputTokens = 50, string $stopReason = 'end_turn'): array {
    return [
        'model' => 'claude-test-fixture',
        'content' => [['type' => 'text', 'text' => json_encode($proposal, JSON_THROW_ON_ERROR)]],
        'usage' => ['input_tokens' => $inputTokens, 'output_tokens' => $outputTokens],
        'stop_reason' => $stopReason,
    ];
};
$openAiProposalResponse = static function (array $proposal, int $inputTokens = 100, int $outputTokens = 50, int $cachedTokens = 0, string $status = 'completed'): array {
    return [
        'model' => 'gpt-test-fixture',
        'output_text' => json_encode($proposal, JSON_THROW_ON_ERROR),
        'usage' => [
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'input_tokens_details' => ['cached_tokens' => $cachedTokens],
        ],
        'status' => $status,
    ];
};
$ollamaProposalResponse = static function (array $proposal, int $inputTokens = 100, int $outputTokens = 50, string $doneReason = 'stop'): array {
    return [
        'message' => ['content' => json_encode($proposal, JSON_THROW_ON_ERROR)],
        'prompt_eval_count' => $inputTokens,
        'eval_count' => $outputTokens,
        'done_reason' => $doneReason,
    ];
};

try {
    // --- 1. ModelPricing: the legacy cents-per-1,000-tokens unit converts to this feature's
    // USD-per-1,000,000-tokens unit without changing the cost a call actually produces ---
    $legacyInputCentsPer1k = 1.5;
    $legacyOutputCentsPer1k = 2.5;
    $legacyCostCents = 1000 / 1000 * $legacyInputCentsPer1k + 500 / 1000 * $legacyOutputCentsPer1k;
    $convertedPricing = new ModelPricing(
        ModelPricing::fromLegacyCentsPer1k($legacyInputCentsPer1k),
        null,
        ModelPricing::fromLegacyCentsPer1k($legacyOutputCentsPer1k),
    );
    $check(
        abs($convertedPricing->costCents(1000, 0, 500) - $legacyCostCents) < 0.0001,
        'converting legacy cents-per-1,000-tokens pricing to price-per-million reproduces the exact same cost',
    );

    $unconfiguredPricing = new ModelPricing(0.0, null, 1.0);
    $pricingFailedClosed = false;
    try {
        $unconfiguredPricing->assertValid('Test');
    } catch (RuntimeException) {
        $pricingFailedClosed = true;
    }
    $check($pricingFailedClosed, 'zero input price per million fails closed rather than pricing a call as free');

    // --- 2. Frontier's legacy fallback: the real application config, built only from
    // AI_API_KEY/AI_MODEL/AI_INPUT_PRICE_CENTS_PER_1K/AI_OUTPUT_PRICE_CENTS_PER_1K above (no
    // MODEL_FRONTIER_* key is set anywhere in this process), still resolves a working provider ---
    $router = $app->container()->get(ModelRouter::class);
    $frontierProvider = $router->clientFor(ModelTier::Frontier);
    $check($frontierProvider->name() === 'anthropic', 'frontier falls back to the legacy AI_* configuration and resolves an Anthropic provider');
    $check((int) $app->config('model.output_tokens') === 8192, 'the configured output-token allowance defaults to 8192, large enough for a create_product content field plus its JSON envelope');

    // An AnthropicProvider built directly with the *explicitly converted* per-million rate
    // (1.5 and 2.5 cents/1k, the exact values AI_INPUT_PRICE_CENTS_PER_1K / AI_OUTPUT_PRICE_
    // CENTS_PER_1K are set to above) must estimate the identical cost as the one config/config.php
    // itself derived from those same legacy env vars -- proving the fallback conversion is wired
    // correctly, not just individually correct in isolation.
    $explicitlyConvertedProvider = new \LjHoliday\App\Agent\AnthropicProvider([
        'api_key' => 'sk-ant-fixture', 'base_url' => "http://127.0.0.1:{$anthropicPort}", 'model' => 'claude-test-fixture',
        'max_tokens' => (int) $app->config('model.output_tokens'),
        'input_price_per_million' => ModelPricing::fromLegacyCentsPer1k(1.5),
        'cached_input_price_per_million' => null,
        'output_price_per_million' => ModelPricing::fromLegacyCentsPer1k(2.5),
    ], $artifactGenerators);
    $check(
        abs($frontierProvider->estimateMaxCostCents('Take an action.', ['k' => 'v']) - $explicitlyConvertedProvider->estimateMaxCostCents('Take an action.', ['k' => 'v'])) < 0.0001,
        'the legacy-fallback frontier provider prices a call identically to one built with the explicitly converted per-million rate',
    );

    // --- 3. ModelRouter tier resolution, fallback and fail-closed behavior, independent of
    // the real application config (explicit, self-contained configurations below) ---
    $baseRouterConfig = [
        'timeout_seconds' => 30,
        'output_tokens' => 256,
        'anthropic' => ['api_key' => 'sk-ant-fixture', 'base_url' => "http://127.0.0.1:{$anthropicPort}"],
        'openai' => ['api_key' => 'sk-openai-fixture', 'base_url' => "http://127.0.0.1:{$openAiPort}"],
        'ollama' => ['url' => "http://127.0.0.1:{$ollamaPort}"],
    ];
    $tier = static fn (bool $enabled, string $provider = '', string $name = '') => [
        'enabled' => $enabled, 'provider' => $provider, 'name' => $name,
        'input_price_per_million' => 10.0, 'cached_input_price_per_million' => null, 'output_price_per_million' => 20.0,
    ];

    $frontierOnly = new ModelRouter($baseRouterConfig + [
        'tiers' => [
            'frontier' => $tier(true, 'anthropic', 'claude-test-fixture'),
            'cheap' => $tier(false),
            'in_house' => $tier(false),
        ],
    ], $artifactGenerators);
    $check($frontierOnly->clientFor(ModelTier::Cheap)->name() === 'anthropic', 'a disabled cheap tier falls back to the configured frontier provider');
    $check($frontierOnly->clientFor(ModelTier::InHouse)->name() === 'anthropic', 'a disabled in_house tier falls back to the configured frontier provider');

    $cheapOpenAi = new ModelRouter($baseRouterConfig + [
        'tiers' => [
            'frontier' => $tier(true, 'anthropic', 'claude-test-fixture'),
            'cheap' => $tier(true, 'openai', 'gpt-test-fixture'),
            'in_house' => $tier(true, 'ollama', 'ollama-test-fixture'),
        ],
    ], $artifactGenerators);
    $check($cheapOpenAi->clientFor(ModelTier::Cheap)->name() === 'openai', 'an enabled, configured cheap tier resolves its own OpenAI provider rather than falling back');
    $check($cheapOpenAi->clientFor(ModelTier::InHouse)->name() === 'ollama', 'an enabled, configured in_house tier resolves its own Ollama provider rather than falling back');

    $cheapBlankName = new ModelRouter($baseRouterConfig + [
        'tiers' => [
            'frontier' => $tier(true, 'anthropic', 'claude-test-fixture'),
            'cheap' => $tier(true, 'openai', ''), // enabled, but no model name configured
            'in_house' => $tier(false),
        ],
    ], $artifactGenerators);
    $check($cheapBlankName->clientFor(ModelTier::Cheap)->name() === 'anthropic', 'an enabled tier with no model name configured is treated as unconfigured and falls back to frontier');

    $cheapMissingCredential = new ModelRouter([
        'timeout_seconds' => 30,
        'output_tokens' => 256,
        'anthropic' => ['api_key' => 'sk-ant-fixture', 'base_url' => "http://127.0.0.1:{$anthropicPort}"],
        'openai' => ['api_key' => '', 'base_url' => "http://127.0.0.1:{$openAiPort}"], // shared credential not supplied
        'ollama' => ['url' => "http://127.0.0.1:{$ollamaPort}"],
        'tiers' => [
            'frontier' => $tier(true, 'anthropic', 'claude-test-fixture'),
            'cheap' => $tier(true, 'openai', 'gpt-test-fixture'),
            'in_house' => $tier(false),
        ],
    ], $artifactGenerators);
    $check($cheapMissingCredential->clientFor(ModelTier::Cheap)->name() === 'anthropic', 'a configured tier whose provider credential is blank falls back to frontier rather than failing outright');

    $nothingConfigured = new ModelRouter([
        'timeout_seconds' => 30,
        'output_tokens' => 256,
        'anthropic' => ['api_key' => '', 'base_url' => "http://127.0.0.1:{$anthropicPort}"],
        'openai' => ['api_key' => '', 'base_url' => "http://127.0.0.1:{$openAiPort}"],
        'ollama' => ['url' => "http://127.0.0.1:{$ollamaPort}"],
        'tiers' => [
            'frontier' => $tier(false),
            'cheap' => $tier(true, 'openai', 'gpt-test-fixture'), // enabled, but its credential is blank
            'in_house' => $tier(false),
        ],
    ], $artifactGenerators);
    $check($nothingConfigured->clientFor(ModelTier::Cheap) instanceof UnavailableAiProvider, 'when neither the requested tier nor frontier can resolve, the router fails closed to UnavailableAiProvider');
    $check($nothingConfigured->clientFor(ModelTier::Frontier) instanceof UnavailableAiProvider, 'an unconfigured frontier itself also resolves to UnavailableAiProvider');

    $unavailableFailsClosed = false;
    try {
        $nothingConfigured->clientFor(ModelTier::Cheap)->estimateMaxCostCents('x', []);
    } catch (RuntimeException) {
        $unavailableFailsClosed = true;
    }
    $check($unavailableFailsClosed, 'UnavailableAiProvider refuses to estimate a cost rather than treating an unconfigured tier as free');

    // --- 3a. AnthropicProvider: explicit incomplete-response detection before JSON parsing ---
    $anthropicDirectProvider = new \LjHoliday\App\Agent\AnthropicProvider([
        'api_key' => 'sk-ant-fixture', 'base_url' => "http://127.0.0.1:{$anthropicPort}", 'model' => 'claude-test-fixture',
        'max_tokens' => 256,
        'input_price_per_million' => 10.0, 'cached_input_price_per_million' => null, 'output_price_per_million' => 20.0,
    ], $artifactGenerators);
    $respond($anthropicFixtureDir, [
        'model' => 'claude-test-fixture',
        'content' => [['type' => 'text', 'text' => '{"action_type":"']],
        'usage' => ['input_tokens' => 500, 'output_tokens' => 256],
        'stop_reason' => 'max_tokens',
    ]);
    $anthropicIncompleteError = null;
    try {
        $anthropicDirectProvider->propose($taskType, 'Take an action.', []);
    } catch (AiProviderException $error) {
        $anthropicIncompleteError = $error;
    }
    $check($anthropicIncompleteError !== null, 'AnthropicProvider refuses a stop_reason "max_tokens" reply rather than attempting to parse the fragment');
    $check($anthropicIncompleteError !== null && $anthropicIncompleteError->terminationReason === 'max_tokens', 'the incomplete exception carries the real stop_reason Anthropic reported');
    $check(
        $anthropicIncompleteError !== null
            && $anthropicIncompleteError->model === 'claude-test-fixture'
            && $anthropicIncompleteError->promptTokens === 500
            && $anthropicIncompleteError->completionTokens === 256
            && $anthropicIncompleteError->incurredCostCents > 0,
        'the incomplete exception carries the real model, token usage and incurred cost the response already reported',
    );

    // --- 4. OpenAiProvider: real transport round trip, structured output validation, and the
    // same financial-safety behaviors AnthropicProvider already has ---
    $respond($openAiFixtureDir, $openAiProposalResponse(['action_type' => 'note', 'action_payload' => ['summary' => 'openai ok'], 'rationale' => 'n/a'], inputTokens: 1000, outputTokens: 200, cachedTokens: 400));
    $openAiProvider = $cheapOpenAi->clientFor(ModelTier::Cheap);
    $openAiProposal = $openAiProvider->propose($taskType, 'Take an action.', []);
    $check($openAiProposal['action_type'] === 'note', 'OpenAiProvider parses a valid proposal from a Responses-shaped reply');
    $check($openAiProposal['prompt_tokens'] === 1000 && $openAiProposal['completion_tokens'] === 200, 'OpenAiProvider reports the real token usage Responses returned');
    $check($openAiProposal['cached_tokens'] === 400, 'OpenAiProvider reports its real cached-token usage rather than discarding it after pricing');
    // 600 uncached input tokens + 400 cached input tokens (no cached rate configured, so billed
    // at the same input rate) + 200 output tokens, at 10.0/20.0 USD per million.
    $expectedOpenAiCostCents = (600 / 1_000_000 * 10.0 + 400 / 1_000_000 * 10.0 + 200 / 1_000_000 * 20.0) * 100;
    $check(abs($openAiProposal['cost_cents'] - $expectedOpenAiCostCents) < 0.0001, 'OpenAiProvider prices cached input tokens, falling back to the uncached rate when no cached rate is configured');

    $respond($openAiFixtureDir, ['model' => 'gpt-test-fixture', 'output_text' => 'not json at all', 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]]);
    $openAiMalformed = false;
    try {
        $openAiProvider->propose($taskType, 'Take an action.', []);
    } catch (AiProviderException $error) {
        $openAiMalformed = $error->incurredCostCents > 0;
    }
    $check($openAiMalformed, 'OpenAiProvider rejects a non-JSON reply but still carries its real incurred cost');

    // An "incomplete" status (most commonly max_output_tokens) is detected and refused before
    // any attempt to parse the (truncated, fragment) text as a proposal, carrying the real
    // model/token/cost detail the response itself reported plus the provider's own reason.
    $respond($openAiFixtureDir, [
        'model' => 'gpt-test-fixture',
        'output_text' => '{"action_type":"',
        'status' => 'incomplete',
        'incomplete_details' => ['reason' => 'max_output_tokens'],
        'usage' => ['input_tokens' => 1200, 'output_tokens' => 256, 'input_tokens_details' => ['cached_tokens' => 0]],
    ]);
    $openAiIncompleteError = null;
    try {
        $openAiProvider->propose($taskType, 'Take an action.', []);
    } catch (AiProviderException $error) {
        $openAiIncompleteError = $error;
    }
    $check($openAiIncompleteError !== null, 'OpenAiProvider refuses an incomplete (non-"completed") reply rather than attempting to parse the fragment');
    $check($openAiIncompleteError !== null && $openAiIncompleteError->terminationReason === 'max_output_tokens', 'the incomplete exception carries the real reason the Responses API reported');
    $check(
        $openAiIncompleteError !== null
            && $openAiIncompleteError->model === 'gpt-test-fixture'
            && $openAiIncompleteError->promptTokens === 1200
            && $openAiIncompleteError->completionTokens === 256
            && $openAiIncompleteError->incurredCostCents > 0,
        'the incomplete exception carries the real model, token usage and incurred cost the response already reported',
    );

    $deadOpenAiPort = $findPort(); // nothing is listening here
    $deadOpenAi = new ModelRouter(array_merge($baseRouterConfig, [
        'openai' => ['api_key' => 'sk-openai-fixture', 'base_url' => "http://127.0.0.1:{$deadOpenAiPort}"],
        'tiers' => ['frontier' => $tier(false), 'cheap' => $tier(true, 'openai', 'gpt-test-fixture'), 'in_house' => $tier(false)],
    ]), $artifactGenerators);
    $openAiUncertain = false;
    try {
        $deadOpenAi->clientFor(ModelTier::Cheap)->propose($taskType, 'x', []);
    } catch (AiProviderUncertainException) {
        $openAiUncertain = true;
    }
    $check($openAiUncertain, 'OpenAiProvider raises uncertainty, not a definite failure, when no HTTP response is reached at all');

    $openAiZeroPriced = new \LjHoliday\App\Agent\OpenAiProvider([
        'api_key' => 'sk-openai-fixture', 'base_url' => "http://127.0.0.1:{$openAiPort}", 'model' => 'gpt-test-fixture',
        'max_tokens' => 256, 'timeout_seconds' => 30,
        'input_price_per_million' => 0.0, 'cached_input_price_per_million' => null, 'output_price_per_million' => 20.0,
    ], $artifactGenerators);
    $openAiFailedClosed = false;
    try {
        $openAiZeroPriced->propose($taskType, 'x', []);
    } catch (RuntimeException) {
        $openAiFailedClosed = true;
    }
    $check($openAiFailedClosed, 'OpenAiProvider fails closed on unconfigured pricing before making any call');

    // --- 5. OllamaProvider: real transport round trip; no cache concept, so cached tokens are
    // always zero regardless of what a cached rate is configured as ---
    $respond($ollamaFixtureDir, $ollamaProposalResponse(['action_type' => 'note', 'action_payload' => ['summary' => 'ollama ok'], 'rationale' => 'n/a'], inputTokens: 300, outputTokens: 100));
    $ollamaProvider = $cheapOpenAi->clientFor(ModelTier::InHouse);
    $ollamaProposal = $ollamaProvider->propose($taskType, 'Take an action.', []);
    $check($ollamaProposal['action_type'] === 'note', 'OllamaProvider parses a valid proposal from a chat-shaped reply');
    $check($ollamaProposal['cached_tokens'] === 0, 'OllamaProvider always reports zero cached tokens, having no cache concept');
    $expectedOllamaCostCents = (300 / 1_000_000 * 10.0 + 100 / 1_000_000 * 20.0) * 100;
    $check(abs($ollamaProposal['cost_cents'] - $expectedOllamaCostCents) < 0.0001, 'OllamaProvider prices its real reported usage, with no cached-input contribution');

    // done_reason "length" means num_predict (this provider's max_tokens) was reached before
    // generation finished -- refused before parsing, same as the other two providers.
    $respond($ollamaFixtureDir, [
        'message' => ['content' => '{"action_type":"'],
        'prompt_eval_count' => 400,
        'eval_count' => 256,
        'done_reason' => 'length',
    ]);
    $ollamaIncompleteError = null;
    try {
        $ollamaProvider->propose($taskType, 'Take an action.', []);
    } catch (AiProviderException $error) {
        $ollamaIncompleteError = $error;
    }
    $check($ollamaIncompleteError !== null, 'OllamaProvider refuses a done_reason "length" reply rather than attempting to parse the fragment');
    $check($ollamaIncompleteError !== null && $ollamaIncompleteError->terminationReason === 'length', 'the incomplete exception carries the real done_reason Ollama reported');
    $check(
        $ollamaIncompleteError !== null
            && $ollamaIncompleteError->promptTokens === 400
            && $ollamaIncompleteError->completionTokens === 256
            && $ollamaIncompleteError->incurredCostCents > 0,
        'the incomplete exception carries the real token usage and incurred cost the response already reported',
    );

    $respond($ollamaFixtureDir, ['message' => ['content' => 'not json at all'], 'prompt_eval_count' => 10, 'eval_count' => 5]);
    $ollamaMalformed = false;
    try {
        $ollamaProvider->propose($taskType, 'x', []);
    } catch (AiProviderException $error) {
        $ollamaMalformed = $error->incurredCostCents > 0;
    }
    $check($ollamaMalformed, 'OllamaProvider rejects a non-JSON reply but still carries its real incurred cost');

    // --- 6. The central safety property: fallback never bypasses AgentService's budget
    // reservation, and an unresolvable tier never reserves anything at all ---
    $agent = new AgentService(
        $frontierOnly,
        $proposals,
        $app->container()->get(AgentActionExecutor::class),
        $settings,
        $app->container()->get(ActivityLog::class),
        $app->container()->get(LedgerRepository::class),
        $app->container()->get(AdministrativeExpenseRepository::class),
    );

    $beforeFallbackCost = $proposals->costTodayCents();
    $respond($anthropicFixtureDir, $anthropicProposalResponse(['action_type' => 'note', 'action_payload' => ['summary' => 'fallback ok'], 'rationale' => 'n/a']));
    $fallbackResult = $agent->act($taskType, 'Take an action.', [], ModelTier::Cheap);
    $check($fallbackResult['status'] === 'executed', 'requesting an unconfigured cheap tier still executes, via fallback to frontier');
    $check($fallbackResult['provider'] === 'anthropic', 'the executed proposal is attributed to the real provider fallback actually used, not the tier that was requested');
    $check($proposals->costTodayCents() > $beforeFallbackCost, 'a fallback call is reserved and settled against the real operating budget exactly like a direct one');

    $respond($anthropicFixtureDir, $anthropicProposalResponse(['action_type' => 'note', 'action_payload' => ['summary' => 'default tier ok'], 'rationale' => 'n/a']));
    $defaultTierResult = $agent->act($taskType, 'Take an action.', []);
    $check($defaultTierResult['status'] === 'executed' && $defaultTierResult['provider'] === 'anthropic', 'omitting the tier argument still resolves frontier, unchanged from before this feature existed');

    $agentNothingConfigured = new AgentService(
        $nothingConfigured,
        $proposals,
        $app->container()->get(AgentActionExecutor::class),
        $settings,
        $app->container()->get(ActivityLog::class),
        $app->container()->get(LedgerRepository::class),
        $app->container()->get(AdministrativeExpenseRepository::class),
    );
    $beforeUnavailableCost = $proposals->costTodayCents();
    $countBefore = count($proposals->recent(50));
    $unavailableThrew = false;
    try {
        $agentNothingConfigured->act($taskType, 'Take an action.', [], ModelTier::Cheap);
    } catch (RuntimeException) {
        $unavailableThrew = true;
    }
    $check($unavailableThrew, 'a tier that cannot resolve at all, even via fallback, raises rather than proceeding');
    $check($proposals->costTodayCents() === $beforeUnavailableCost, 'an unresolvable tier never reserves any budget at all -- it fails before reservation, not after');
    $check(count($proposals->recent(50)) === $countBefore, 'an unresolvable tier never creates a proposal row -- there is nothing to settle or reconcile');
} finally {
    $cleanup();
    proc_terminate($anthropicProcess);
    proc_terminate($openAiProcess);
    proc_terminate($ollamaProcess);
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Model router tests passed.\n");
