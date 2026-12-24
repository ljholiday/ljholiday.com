<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use LjHoliday\App\Agent\FunctionalAreaScheduler;
use LjHoliday\App\Tasks\TaskHandler;
use LjHoliday\App\Tasks\TaskQueue;

/**
 * The one task the queue dispatches for all six functional areas now (Issue #81): each
 * concrete FunctionalAreaReasoningHandler is no longer itself a TaskHandler, no longer
 * self-perpetuating on its own fixed cooldown, and no longer decides for itself whether it
 * runs. This handler asks FunctionalAreaScheduler which areas are actually due this tick
 * (workload-driven, not calendar-driven) and runs exactly those, in that order, within this
 * one cron firing -- production's own cron runs queue:work as a single one-shot process every
 * 15 minutes with no mid-run re-poll, so "scheduling separate from execution, bounded by
 * available capacity" means deciding and then executing within the same firing, not an
 * idealized continuous scheduler this infrastructure cannot actually provide.
 */
final class FunctionalAreaSchedulerHandler implements TaskHandler
{
    public function __construct(
        private readonly FunctionalAreaScheduler $scheduler,
        private readonly TaskQueue $queue,
        private readonly AcquisitionReasoningHandler $acquisition,
        private readonly MarketResearchReasoningHandler $marketResearch,
        private readonly ProductDevelopmentReasoningHandler $productDevelopment,
        private readonly SiteMaintenanceReasoningHandler $siteMaintenance,
        private readonly BusinessStrategyReasoningHandler $businessStrategy,
        private readonly EngineeringReasoningHandler $engineering,
    ) {
    }

    public function type(): string
    {
        return 'agent.reason.scheduler';
    }

    public function handle(array $payload): void
    {
        $handlersByAreaKey = [
            'acquisition' => $this->acquisition,
            'market_research' => $this->marketResearch,
            'product_development' => $this->productDevelopment,
            'site_maintenance' => $this->siteMaintenance,
            'business_strategy' => $this->businessStrategy,
            'engineering' => $this->engineering,
        ];

        foreach ($this->scheduler->pickCycles($handlersByAreaKey) as $areaKey) {
            $handlersByAreaKey[$areaKey]->runOneCycle();
        }

        // run_at left null (NOW()): production's own 15-minute cron floor, confirmed via
        // crontab, means this is picked up at the next real firing regardless, not any
        // shorter interval this infrastructure cannot actually deliver.
        $this->queue->enqueue($this->type(), [], 'discretionary');
    }
}
