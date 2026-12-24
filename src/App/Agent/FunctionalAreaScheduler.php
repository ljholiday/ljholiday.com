<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use LjHoliday\App\Tasks\Handlers\FunctionalAreaReasoningHandler;

/**
 * Pure scheduling decision for one cron firing: which functional areas actually get a
 * reasoning cycle this tick, and in what order. Knows nothing about AgentService, the task
 * queue, or dollars -- it only ever asks a handler two cheap questions (isBlocked(),
 * hasBacklog()) and FunctionalAreaRepository for one SWRR round at a time, so it is testable
 * with fake handlers and no database beyond functional_areas itself.
 *
 * One 15-minute cron firing runs as a single, one-shot PHP process (confirmed via production's
 * own crontab) with no real parallelism and no way to re-poll mid-run, so "bounded concurrency"
 * here honestly means "a bounded number of cycles run one after another within this process,"
 * not simultaneous execution -- MAX_CYCLES_PER_TICK is that explicit bound.
 *
 * If exactly one area is backlogged and the other four are idle, that one area wins every
 * SWRR round by definition (it is the only backlogged key in the set each round), so it is
 * picked MAX_CYCLES_PER_TICK times in a row: a single area with sufficient eligible work
 * consumes all of this tick's available capacity rather than sitting idle while unused
 * capacity goes nowhere. The backlog check is re-run before every single round (not once per
 * tick) specifically so that once that area's own real backlog actually runs out mid-tick,
 * the loop stops handing it further turns instead of forcing it through empty cycles just to
 * fill the bound.
 */
final class FunctionalAreaScheduler
{
    public const MAX_CYCLES_PER_TICK = 3;

    public function __construct(private readonly FunctionalAreaRepository $areas)
    {
    }

    /**
     * @param array<string, FunctionalAreaReasoningHandler> $handlersByAreaKey
     * @return list<string> area_keys, in the order they should be run, each appearing once per
     *     occurrence (an area with ongoing backlog can appear more than once in the list)
     */
    public function pickCycles(array $handlersByAreaKey): array
    {
        $picks = [];

        for ($cycle = 0; $cycle < self::MAX_CYCLES_PER_TICK; $cycle++) {
            $backlogged = [];
            foreach ($handlersByAreaKey as $areaKey => $handler) {
                if (!$handler->isBlocked() && $handler->hasBacklog()) {
                    $backlogged[] = $areaKey;
                }
            }

            if ($backlogged === []) {
                break;
            }

            $winner = $this->areas->applySwrrRound($backlogged);
            if ($winner === null) {
                break;
            }

            $picks[] = $winner;
        }

        return $picks;
    }
}
