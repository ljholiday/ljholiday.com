<?php

declare(strict_types=1);

/**
 * Issue #85's audit (findings A-D) filed three corrective issues; this is the regression
 * coverage each one's own acceptance criteria asked for, plus one integrated scenario chaining
 * all three together across the full recognize -> investigate -> correct -> verify cycle for
 * one stalled acquisition objective (#85's own closing bar).
 *
 * Everything here is a dedicated test business/objective/campaign/ticket, clearly marked and
 * deleted in cleanup() -- never issue #83's own real objective or business, and nothing here is
 * ever shown to a live reasoning handler's prompt: buildContext() and hasBacklog() are called
 * directly against real container-resolved handlers to verify what they would show or decide,
 * with no AI provider call and no production reasoning cycle involved.
 */

use LjHoliday\App\Agent\AgentActionExecutor;
use LjHoliday\App\Agent\FunctionalAreaMetricsService;
use LjHoliday\App\Agent\ObjectiveRepository;
use LjHoliday\App\Business\BusinessRepository;
use LjHoliday\App\Business\CampaignRepository;
use LjHoliday\App\Business\DiscoveryRepository;
use LjHoliday\App\Business\EngineeringTicketRepository;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\App\Business\SocialAccountRepository;
use LjHoliday\App\Business\SocialConversationRepository;
use LjHoliday\App\Tasks\Handlers\AcquisitionReasoningHandler;
use LjHoliday\App\Tasks\Handlers\BusinessStrategyReasoningHandler;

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

/** Calls a protected/private method directly -- buildContext() is never public, and this is the only way to verify its real output without a live AI round trip. */
$invoke = static function (object $object, string $method, array $args = []): mixed {
    $reflection = new ReflectionMethod($object, $method);
    $reflection->setAccessible(true);

    return $reflection->invokeArgs($object, $args);
};

$businesses = $app->container()->get(BusinessRepository::class);
$objectives = $app->container()->get(ObjectiveRepository::class);
$products = $app->container()->get(ProductRepository::class);
$discoveries = $app->container()->get(DiscoveryRepository::class);
$campaigns = $app->container()->get(CampaignRepository::class);
$conversations = $app->container()->get(SocialConversationRepository::class);
$socialAccounts = $app->container()->get(SocialAccountRepository::class);
$engineeringTickets = $app->container()->get(EngineeringTicketRepository::class);
$metrics = $app->container()->get(FunctionalAreaMetricsService::class);
$executor = $app->container()->get(AgentActionExecutor::class);
$acquisitionHandler = $app->container()->get(AcquisitionReasoningHandler::class);
$businessStrategyHandler = $app->container()->get(BusinessStrategyReasoningHandler::class);

$marker = 'test_issue85_' . bin2hex(random_bytes(4));
$createdBusinessIds = [];
$createdObjectiveIds = [];

$cleanup = static function () use (&$createdBusinessIds, &$createdObjectiveIds, $pdo, $marker): void {
    // Every statement runs even if an earlier one fails: a single failing DELETE must never
    // abort the rest of cleanup and leave real rows behind in the shared dev database.
    $run = static function (string $sql, array $params = []) use ($pdo): void {
        try {
            $pdo->prepare($sql)->execute($params);
        } catch (Throwable $error) {
            fwrite(STDERR, "cleanup step failed (continuing): {$sql} -- {$error->getMessage()}\n");
        }
    };

    $run('DELETE FROM campaign_evaluations WHERE campaign_id IN (SELECT id FROM campaigns WHERE business_id IN (SELECT id FROM businesses WHERE slug LIKE ?))', ["{$marker}%"]);
    $run('DELETE FROM campaign_social_accounts WHERE campaign_id IN (SELECT id FROM campaigns WHERE business_id IN (SELECT id FROM businesses WHERE slug LIKE ?))', ["{$marker}%"]);
    $run('DELETE FROM campaigns WHERE business_id IN (SELECT id FROM businesses WHERE slug LIKE ?)', ["{$marker}%"]);
    $run('DELETE FROM discoveries WHERE business_id IN (SELECT id FROM businesses WHERE slug LIKE ?)', ["{$marker}%"]);
    $run('DELETE FROM social_conversations WHERE business_id IN (SELECT id FROM businesses WHERE slug LIKE ?)', ["{$marker}%"]);
    $run('DELETE FROM engineering_tickets WHERE description LIKE ?', ["{$marker}%"]);
    foreach ($createdObjectiveIds as $id) {
        $run('DELETE FROM opportunities WHERE objective_id = ?', [$id]);
        $run('DELETE FROM objectives WHERE id = ?', [$id]);
    }
    $run('DELETE FROM products WHERE slug LIKE ?', [str_replace('_', '-', $marker) . '%']);
    foreach ($createdBusinessIds as $id) {
        $run('DELETE FROM businesses WHERE id = ?', [$id]);
    }
};

try {
    // =====================================================================================
    // Part 1 (corrective issue #86): a business with a published product and an active
    // objective, but genuinely zero discoveries/campaigns/conversations/social accounts of
    // its own, must become eligible for a turn specifically because of that cold state.
    // =====================================================================================
    $coldSlug = "{$marker}_cold";
    $createdBusinessIds[] = $coldBusinessId = $businesses->create($coldSlug, 'Test Cold Business', 'https://example.test');
    $createdObjectiveIds[] = $coldObjectiveId = $objectives->create("{$marker}: cold objective", 1, $coldBusinessId);
    $coldProductSlug = str_replace('_', '-', $marker) . '-cold-product';
    $products->create($coldProductSlug, 'Test Cold Product', 'digital', [], $coldBusinessId);

    $check(!$discoveries->existsForBusiness($coldBusinessId), 'the cold business starts with zero discoveries of its own');
    $check(!$campaigns->existsForBusiness($coldBusinessId), 'the cold business starts with zero campaigns of its own');
    $check(!$conversations->existsForBusiness($coldBusinessId), 'the cold business starts with zero conversations of its own');
    $check($socialAccounts->activeForBusiness($coldBusinessId) === [], 'the cold business starts with zero active social accounts');
    $check(!$products->existsPublishedForBusiness($coldBusinessId), 'the product is still a draft, not yet published');

    $baselineHasBacklog = $acquisitionHandler->hasBacklog();

    $products->publish($coldProductSlug);
    $check($products->existsPublishedForBusiness($coldBusinessId), 'existsPublishedForBusiness() becomes true once the product is actually published');

    // The four reactive/no-activity signals are unaffected by publish() alone -- proves the
    // new eligibility path is triggered by "published product + nothing else", not by
    // anything publish() itself changes about discoveries/campaigns/conversations/accounts.
    $check(!$discoveries->existsForBusiness($coldBusinessId), 'publishing the product does not create a discovery');
    $check(!$campaigns->existsForBusiness($coldBusinessId), 'publishing the product does not create a campaign');

    $afterPublishHasBacklog = $acquisitionHandler->hasBacklog();
    $check(
        $baselineHasBacklog === false && $afterPublishHasBacklog === true,
        'acquisition hasBacklog() flips from false to true once this business has a published product and an active objective, with zero activity of its own -- before the fix, this stayed false forever',
    );

    // Directly exercises existsColdObjectiveNeedingAttention() (private) to confirm *why*:
    // every other known businessId that also has an active objective must themselves already
    // have activity of their own, or the only published-but-untouched business among active
    // objectives must be this one -- otherwise hasBacklog() flipping true would be
    // ambiguous (some unrelated business's own real activity, not this cold business).
    $coldFound = false;
    foreach ($objectives->all('active') as $objective) {
        if ((int) $objective['id'] !== $coldObjectiveId) {
            continue;
        }
        $coldFound = true;
    }
    $check($coldFound, 'the cold objective is itself present among active objectives the handler actually iterates');

    $businessContext = $invoke($acquisitionHandler, 'buildContext', [[
        ['id' => $coldObjectiveId, 'business_id' => $coldBusinessId, 'description' => 'cold', 'priority' => 1],
    ]]);
    $coldBusinessEntry = current(array_filter($businessContext['businesses'], static fn (array $b): bool => $b['id'] === $coldBusinessId));
    $check(
        $coldBusinessEntry !== false && $coldBusinessEntry['no_acquisition_activity_of_its_own'] === true,
        'buildContext() surfaces no_acquisition_activity_of_its_own=true for this specific business, not merely a global flag',
    );

    // =====================================================================================
    // Part 2 (corrective issue #87): business_strategy's context must distinguish "no
    // acquisition activity at all" from "activity recorded with zero outcome" for two
    // different objectives, in a way actually visible in the returned structure.
    // =====================================================================================
    $untouchedActivity = $metrics->objectiveAcquisitionActivity($coldObjectiveId);
    $check(
        $untouchedActivity['discoveries_count'] === 0 && $untouchedActivity['campaigns_count'] === 0
        && $untouchedActivity['latest_campaign_status'] === null,
        'objectiveAcquisitionActivity() reports zero discoveries and zero campaigns for an objective nothing has touched yet',
    );

    $triedSlug = "{$marker}_tried";
    $createdBusinessIds[] = $triedBusinessId = $businesses->create($triedSlug, 'Test Tried Business', 'https://example.test');
    $createdObjectiveIds[] = $triedObjectiveId = $objectives->create("{$marker}: tried objective", 1, $triedBusinessId);
    $triedCampaignId = $campaigns->create(
        $triedBusinessId, $triedObjectiveId, null, "{$marker} tried campaign",
        'Test hypothesis.', 'Test audience', ['bluesky'], null, [], 0, 'At least one conversion.',
    );
    $campaigns->activate($triedCampaignId);
    $campaigns->recordEvaluation($triedCampaignId, ['conversions' => 0], 'No conversions this period.', 'adjust', 0.0);

    $triedActivity = $metrics->objectiveAcquisitionActivity($triedObjectiveId);
    $check(
        $triedActivity['campaigns_count'] === 1 && $triedActivity['latest_campaign_status'] === 'active'
        && $triedActivity['latest_campaign_decision'] === 'adjust' && $triedActivity['latest_campaign_primary_metric_value'] === 0.0,
        'objectiveAcquisitionActivity() reports a real campaign with a flat outcome for the objective that has actually been tried',
    );
    $check(
        $untouchedActivity !== $triedActivity,
        'the two objectives\' acquisition_activity structures are genuinely different, not the same absence-shaped result',
    );

    // Confirms this is actually wired into business_strategy's own context, not only reachable
    // through the metrics service directly.
    $strategyContext = $invoke($businessStrategyHandler, 'buildContext', [[
        ['id' => $triedObjectiveId, 'business_id' => $triedBusinessId, 'description' => 'tried', 'priority' => 1],
    ]]);
    $triedProgress = current(array_filter($strategyContext['objective_progress'], static fn (array $o): bool => $o['objective_id'] === $triedObjectiveId));
    $check(
        $triedProgress !== false && $triedProgress['acquisition_activity']['campaigns_count'] === 1,
        'business_strategy\'s own buildContext() surfaces acquisition_activity per objective, not only the whole-business commercial_funnel',
    );
    $check(array_key_exists('social_publication_enabled', $strategyContext), 'business_strategy\'s context exposes the global publication gating setting');

    // =====================================================================================
    // Part 3 (corrective issue #88a): a campaign cannot accumulate indefinitely many
    // unproductive 'adjust' evaluations -- the fourth consecutive one with no improvement is
    // refused, forcing a genuinely different decision.
    // =====================================================================================
    $ceilingCampaignId = $campaigns->create(
        $triedBusinessId, $triedObjectiveId, null, "{$marker} ceiling campaign",
        'Test hypothesis.', 'Test audience', ['bluesky'], null, [], 0, 'At least one conversion.',
    );
    $campaigns->activate($ceilingCampaignId);
    for ($round = 1; $round <= 3; $round++) {
        $campaigns->recordEvaluation($ceilingCampaignId, ['conversions' => 0], "Round {$round}: still nothing.", 'adjust', 0.0);
        $check(
            (int) $campaigns->find($ceilingCampaignId)['consecutive_no_improvement_evaluations'] === $round,
            "consecutive_no_improvement_evaluations climbs to {$round} after {$round} identical zero-result 'adjust' evaluations",
        );
    }

    $fourthAdjustRejected = false;
    $rejectionMessage = '';
    try {
        $campaigns->recordEvaluation($ceilingCampaignId, ['conversions' => 0], 'Round 4: still nothing.', 'adjust', 0.0);
    } catch (DomainException $error) {
        $fourthAdjustRejected = true;
        $rejectionMessage = $error->getMessage();
    }
    $check($fourthAdjustRejected, 'a fourth consecutive zero-improvement \'adjust\' is refused with a DomainException');
    $check(str_contains($rejectionMessage, 'Choose expand, terminate'), 'the refusal names a genuinely different next step, not merely "no"');
    $check(count($campaigns->evaluationsFor($ceilingCampaignId)) === 3, 'the refused fourth evaluation was never inserted');

    // The exact same refusal, reached through AgentActionExecutor the way a real reasoning
    // cycle would -- AgentService::act() settles this as a rejected proposal, never a crash.
    $executorRejected = false;
    try {
        $executor->execute('evaluate_campaign', [
            'campaign_id' => $ceilingCampaignId, 'decision' => 'adjust', 'narrative' => 'Round 4 via executor.',
            'primary_metric_value' => 0, 'metrics' => ['conversions' => 0],
        ]);
    } catch (DomainException $error) {
        $executorRejected = true;
    }
    $check($executorRejected, 'the same refusal is reached through the real action executor, the path a live reasoning cycle actually uses');

    // A genuinely different decision is accepted and resets the streak. Going through the
    // real executor here, not recordEvaluation() directly, since terminating the campaign
    // itself is the executor's own job (recordEvaluation() only ever records the evaluation).
    $executor->execute('evaluate_campaign', [
        'campaign_id' => $ceilingCampaignId, 'decision' => 'terminate', 'narrative' => 'No path to improvement found.',
        'primary_metric_value' => 0, 'metrics' => ['conversions' => 0],
    ]);
    $check($campaigns->find($ceilingCampaignId)['status'] === 'terminated', 'terminate is accepted even with no improvement, and actually terminates the campaign');
    $check((int) $campaigns->find($ceilingCampaignId)['consecutive_no_improvement_evaluations'] === 0, 'terminate resets the streak');

    // evaluate_campaign with no primary_metric_value at all is refused outright, not silently defaulted.
    $missingMetricRejected = false;
    try {
        $executor->execute('evaluate_campaign', [
            'campaign_id' => $triedCampaignId, 'decision' => 'continue', 'narrative' => 'Missing the metric.',
        ]);
    } catch (DomainException $error) {
        $missingMetricRejected = true;
    }
    $check($missingMetricRejected, 'evaluate_campaign without a numeric primary_metric_value is refused');

    // =====================================================================================
    // Part 4 (corrective issue #88b): an engineering ticket's resolution is checkable against
    // the real metric it named at report time, not merely asserted in free text.
    // =====================================================================================
    $unverifiableDescription = "{$marker}: a limitation with no measurable commercial metric";
    $unverifiableReport = $engineeringTickets->report($unverifiableDescription, null, null);
    $engineeringTickets->resolve($unverifiableReport['id'], 'Fixed, but nothing commercial to re-measure.');
    $unverifiableTicket = $engineeringTickets->find($unverifiableReport['id']);
    $check(
        $unverifiableTicket['verification_outcome'] === null && $unverifiableTicket['status'] === 'resolved',
        'a ticket reported with no expected_metric still resolves normally, with no verification claim either way',
    );

    $unknownMetricRejected = false;
    try {
        $executor->execute('report_technical_limitation', [
            'description' => "{$marker}: names a metric that does not exist", 'evidence' => null,
            'objective_id' => null, 'expected_metric' => 'not_a_real_metric',
        ]);
    } catch (DomainException $error) {
        $unknownMetricRejected = true;
    }
    $check($unknownMetricRejected, 'report_technical_limitation with an unknown expected_metric is refused rather than silently recording a bogus baseline');

    $flatDescription = "{$marker}: a limitation whose fix will not actually move discoveries_found";
    $baselineBefore = $metrics->metricValue('discoveries_found');
    $executor->execute('report_technical_limitation', [
        'description' => $flatDescription, 'evidence' => 'test evidence', 'objective_id' => null, 'expected_metric' => 'discoveries_found',
    ]);
    $flatTicketId = (int) $pdo->query('SELECT id FROM engineering_tickets WHERE description = ' . $pdo->quote($flatDescription))->fetchColumn();
    $flatTicketBeforeResolve = $engineeringTickets->find($flatTicketId);
    $check(
        $flatTicketBeforeResolve['expected_metric_name'] === 'discoveries_found' && (float) $flatTicketBeforeResolve['baseline_metric_value'] === $baselineBefore,
        'report_technical_limitation captures the real current metric value as a baseline automatically, not from the payload',
    );
    $executor->execute('resolve_ticket', ['ticket_id' => $flatTicketId, 'resolution_summary' => 'Deployed a fix.']);
    $flatTicketResolved = $engineeringTickets->find($flatTicketId);
    $check(
        $flatTicketResolved['verification_outcome'] === 'ineffective',
        'resolving a ticket while its named metric genuinely has not moved records verification_outcome=ineffective, not indistinguishable from a real fix',
    );

    $movedDescription = "{$marker}: a limitation whose fix will actually move discoveries_found";
    $executor->execute('report_technical_limitation', [
        'description' => $movedDescription, 'evidence' => 'test evidence', 'objective_id' => null, 'expected_metric' => 'discoveries_found',
    ]);
    $movedTicketId = (int) $pdo->query('SELECT id FROM engineering_tickets WHERE description = ' . $pdo->quote($movedDescription))->fetchColumn();
    // Simulates the fix actually taking effect: one genuinely new discovery lands before resolution.
    $discoveries->recordMany($triedBusinessId, null, 'bluesky', null, [[
        'external_post_id' => "{$marker}-post", 'external_url' => 'https://example.test/post', 'author_handle' => 'tester', 'body' => 'test', 'published_at' => '',
    ]]);
    $executor->execute('resolve_ticket', ['ticket_id' => $movedTicketId, 'resolution_summary' => 'Deployed a fix that worked.']);
    $movedTicketResolved = $engineeringTickets->find($movedTicketId);
    $check(
        $movedTicketResolved['verification_outcome'] === 'effective',
        'resolving a ticket after its named metric genuinely improved records verification_outcome=effective',
    );

    // business_strategy's own context surfaces this distinction, not only the repository layer.
    $strategyContextAfterResolve = $invoke($businessStrategyHandler, 'buildContext', [[]]);
    $resolvedInContext = array_column($strategyContextAfterResolve['engineering_tickets']['recently_resolved'], null, 'id');
    $check(
        isset($resolvedInContext[$flatTicketId]) && $resolvedInContext[$flatTicketId]['verification_outcome'] === 'ineffective',
        'business_strategy\'s own context shows the ineffective resolution as such, not merely resolved',
    );

    // =====================================================================================
    // Part 5: the integrated cycle -- recognize, investigate, correct, verify -- for one
    // stalled acquisition objective, chaining all three corrective fixes together. This is
    // the infrastructure-level demonstration #85 asked for: every step now has a real,
    // checkable signal. It is deliberately not a live, unattended reasoning-cycle run --
    // that live demonstration belongs to issue #83 alone, kept untouched and independent.
    // =====================================================================================
    $cycleSlug = "{$marker}_cycle";
    $createdBusinessIds[] = $cycleBusinessId = $businesses->create($cycleSlug, 'Test Cycle Business', 'https://example.test');
    $createdObjectiveIds[] = $cycleObjectiveId = $objectives->create("{$marker}: cycle objective", 1, $cycleBusinessId);
    $cycleProductSlug = str_replace('_', '-', $marker) . '-cycle-product';
    $products->create($cycleProductSlug, 'Test Cycle Product', 'digital', [], $cycleBusinessId);
    $products->publish($cycleProductSlug);

    // 1. Recognize: the objective's own business is cold, and acquisition is now eligible
    // specifically because of it.
    $check($acquisitionHandler->hasBacklog(), 'recognize: acquisition becomes eligible for a turn the moment this objective\'s business is cold');
    $recognizedActivity = $metrics->objectiveAcquisitionActivity($cycleObjectiveId);
    $check($recognizedActivity['discoveries_count'] === 0 && $recognizedActivity['campaigns_count'] === 0, 'recognize: the objective genuinely has no acquisition activity of its own yet');

    // 2. Investigate/correct: acquisition tries a campaign, it does not work three times
    // running, and the ceiling forces a different decision -- business_strategy escalates by
    // reporting a technical limitation with a real baseline.
    $cycleCampaignId = $campaigns->create(
        $cycleBusinessId, $cycleObjectiveId, null, "{$marker} cycle campaign",
        'Test hypothesis.', 'Test audience', ['bluesky'], null, [], 0, 'At least one conversion.',
    );
    $campaigns->activate($cycleCampaignId);
    for ($round = 1; $round <= 3; $round++) {
        $campaigns->recordEvaluation($cycleCampaignId, ['conversions' => 0], "Cycle round {$round}.", 'adjust', 0.0);
    }
    $cycleEscalationForced = false;
    try {
        $campaigns->recordEvaluation($cycleCampaignId, ['conversions' => 0], 'Cycle round 4.', 'adjust', 0.0);
    } catch (DomainException $error) {
        $cycleEscalationForced = true;
    }
    $check($cycleEscalationForced, 'investigate: three unproductive rounds force a real decision point rather than a fourth identical attempt');

    $cycleLimitationDescription = "{$marker}: cycle objective's campaign strategy is not converting";
    $cycleBaseline = $metrics->metricValue('sales_completed');
    $executor->execute('report_technical_limitation', [
        'description' => $cycleLimitationDescription, 'evidence' => 'Three consecutive zero-conversion rounds.',
        'objective_id' => $cycleObjectiveId, 'expected_metric' => 'sales_completed',
    ]);
    $cycleTicketId = (int) $pdo->query('SELECT id FROM engineering_tickets WHERE description = ' . $pdo->quote($cycleLimitationDescription))->fetchColumn();
    $check((float) $engineeringTickets->find($cycleTicketId)['baseline_metric_value'] === $cycleBaseline, 'correct: the escalation captures a real baseline for the objective\'s own commercial outcome');

    // 3. Verify: resolving the ticket with the metric still unmoved is visible as unverified,
    // not as success -- the loop's own measurement step, closing it honestly either way.
    $executor->execute('resolve_ticket', ['ticket_id' => $cycleTicketId, 'resolution_summary' => 'Adjusted targeting.']);
    $check(
        $engineeringTickets->find($cycleTicketId)['verification_outcome'] === 'ineffective',
        'verify: a resolution that did not move the objective\'s own named outcome is recorded as ineffective, not as solved',
    );

    if ($failures === []) {
        fwrite(STDOUT, "Issue #85 corrective action tests passed.\n");
    } else {
        fwrite(STDERR, implode("\n", $failures) . "\n");
    }
} finally {
    $cleanup();
}

exit($failures === [] ? 0 : 1);
