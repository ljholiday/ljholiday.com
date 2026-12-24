<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use DomainException;
use LjHoliday\App\Agent\AgentService;
use LjHoliday\App\Agent\ModelRouter;
use LjHoliday\App\Agent\ModelTier;
use LjHoliday\App\Business\DiscoveryRepository;
use LjHoliday\App\Tasks\TaskQueue;
use LjHoliday\App\Tasks\TaskHandler;

/**
 * Hourly classification pass over discoveries still awaiting triage: a single, narrow
 * judgment -- promising or discarded -- cheap enough to run on every new discovery before
 * frontier's own, far more expensive evaluate_discovery ever sees it. Routed through
 * AgentService::actWithFallback() with tier chain [InHouse, Cheap] (Issue #81's
 * task-suitability routing): the in-house tier, opportunistic and free when the laptop worker
 * is online, is tried first since this exact narrow single-label shape is what it was
 * empirically verified suitable for; cheap is the fallback when it is not configured or no
 * worker is available right now. Deliberately no Frontier arm at all, so a bulk classification
 * workload can never ride a fallback chain up to frontier rates. Routed through
 * AgentService exactly like every other proposal, so suspension and both global budget
 * ceilings apply unchanged; acquisition's own eligibility for a turn is governed by
 * FunctionalAreaScheduler's weighted workload scheduling, not a per-area dollar ceiling.
 */
final class DiscoveryTriageHandler implements TaskHandler
{
    private const NEXT_RUN_DELAY_SECONDS = 3600;
    private const BATCH_LIMIT = 20;

    public function __construct(
        private readonly DiscoveryRepository $discoveries,
        private readonly AgentService $agent,
        private readonly ModelRouter $router,
        private readonly TaskQueue $queue,
    ) {
    }

    public function type(): string
    {
        return 'acquisition.discovery_triage';
    }

    public function handle(array $payload): void
    {
        try {
            $this->triageBatch();
        } finally {
            $this->queue->enqueue($this->type(), [], 'discretionary', gmdate('Y-m-d H:i:s', time() + self::NEXT_RUN_DELAY_SECONDS));
        }
    }

    private function triageBatch(): void
    {
        if (!$this->router->isDirectlyConfigured(ModelTier::InHouse) && !$this->router->isDirectlyConfigured(ModelTier::Cheap)) {
            return;
        }

        foreach ($this->discoveries->pendingTriage(self::BATCH_LIMIT) as $discovery) {
            $context = [
                'discovery_id' => (int) $discovery['id'],
                'platform_key' => $discovery['platform_key'],
                'author_handle' => $discovery['author_handle'],
                'expressed_problem' => $discovery['expressed_problem'],
            ];

            try {
                $this->agent->actWithFallback(
                    $this->type(),
                    $this->promptText(),
                    $context,
                    [ModelTier::InHouse, ModelTier::Cheap],
                    functionalArea: 'acquisition',
                    allowedActions: ['triage_discovery'],
                );
            } catch (DomainException $error) {
                // The daily budget or total operating capital ceiling, or suspension: stop this
                // run rather than keep spending into a ceiling discovery by discovery. Every
                // discovery left pending stays triage_status=pending for the next scheduled run.
                if (str_contains($error->getMessage(), 'budget')
                    || str_contains($error->getMessage(), 'operating capital')
                    || str_contains($error->getMessage(), 'suspended')) {
                    return;
                }
            }
        }
    }

    private function promptText(): string
    {
        return 'You are a narrow, cheap-tier classification pass over exactly one discovery at '
            . 'a time, judging only whether expressed_problem shows real commercial relevance '
            . 'worth a later, more expensive evaluate_discovery -- never the full judgment '
            . 'evaluate_discovery itself makes (commercial_relevance, purchase_intent, a '
            . 'potential response). Call triage_discovery with verdict "promising" for a post '
            . 'that expresses a real problem or interest this business\'s own products could '
            . 'plausibly address, and "discarded" for spam, an unrelated topic, or a post with '
            . 'no real commercial signal at all. When genuinely unsure, prefer "promising" -- '
            . 'the cost of a wasted frontier evaluation is far lower than silently discarding a '
            . 'real prospect.';
    }
}
