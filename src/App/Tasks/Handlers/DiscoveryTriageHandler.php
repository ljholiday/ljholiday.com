<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use DomainException;
use LjHoliday\App\Agent\AgentService;
use LjHoliday\App\Agent\FunctionalAreaBudget;
use LjHoliday\App\Agent\FunctionalAreaRepository;
use LjHoliday\App\Agent\ModelRouter;
use LjHoliday\App\Agent\ModelTier;
use LjHoliday\App\Business\DiscoveryRepository;
use LjHoliday\App\Tasks\TaskQueue;
use LjHoliday\App\Tasks\TaskHandler;

/**
 * Hourly cheap-tier classification pass over discoveries still awaiting triage: a single,
 * narrow judgment -- promising or discarded -- cheap enough to run on every new discovery
 * before frontier's own, far more expensive evaluate_discovery ever sees it. Routed through
 * AgentService::act() exactly like every other proposal, so suspension, budget reservation and
 * acquisition's own functional-area allocation (this is still acquisition's own work, simply
 * on the cheap tier) all apply unchanged; the only thing specific to this handler is checking
 * ModelRouter::isDirectlyConfigured() first, so a cheap tier that is not actually configured
 * skips this sweep entirely -- discoveries stay triage_status=pending, picked up once it
 * genuinely is configured -- rather than ever letting a bulk classification workload ride
 * clientFor()'s own resilience fallback and get billed at frontier rates.
 */
final class DiscoveryTriageHandler implements TaskHandler
{
    private const NEXT_RUN_DELAY_SECONDS = 3600;
    private const BATCH_LIMIT = 20;

    public function __construct(
        private readonly DiscoveryRepository $discoveries,
        private readonly AgentService $agent,
        private readonly ModelRouter $router,
        private readonly FunctionalAreaRepository $areas,
        private readonly FunctionalAreaBudget $budget,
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
        if (!$this->router->isDirectlyConfigured(ModelTier::Cheap)) {
            return;
        }

        $area = $this->areas->find('acquisition');
        if ($area === null || $this->budget->remainingTodayCents($area) <= 0) {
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
                $this->agent->act(
                    $this->type(),
                    $this->promptText(),
                    $context,
                    ModelTier::Cheap,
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
