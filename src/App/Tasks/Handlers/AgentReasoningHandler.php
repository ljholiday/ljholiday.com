<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use DomainException;
use LjHoliday\App\Agent\AgentProposalRepository;
use LjHoliday\App\Agent\AgentService;
use LjHoliday\App\Agent\ObjectiveRepository;
use LjHoliday\App\Agent\OpportunityRepository;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Tasks\TaskHandler;
use LjHoliday\App\Tasks\TaskQueue;
use Throwable;

/**
 * The actual autonomy: without this running on a schedule, the agent only ever acts when a
 * human types a CLI command. Each run takes one bounded step on every active objective that is
 * due, through the same AgentService::act() authorization path CLI use goes through -- nothing
 * here bypasses suspension or either budget ceiling. Self-perpetuating, same pattern as
 * orders.reconcile and email.ingest.
 */
final class AgentReasoningHandler implements TaskHandler
{
    /** Objectives are not re-reasoned about more often than this, so a growing objective list can't multiply spend per cycle. */
    private const COOLDOWN_MINUTES = 30;

    private const NEXT_RUN_DELAY_SECONDS = 1800;

    public function __construct(
        private readonly ObjectiveRepository $objectives,
        private readonly OpportunityRepository $opportunities,
        private readonly AgentProposalRepository $proposals,
        private readonly AgentService $agent,
        private readonly TaskQueue $queue,
        private readonly ActivityLog $activity,
        private readonly LedgerRepository $ledger,
    ) {
    }

    public function type(): string
    {
        return 'agent.reason';
    }

    public function handle(array $payload): void
    {
        foreach ($this->objectives->all('active') as $objective) {
            if (!$this->isDue($objective)) {
                continue;
            }

            try {
                $this->reasonAbout($objective);
            } catch (DomainException $error) {
                // Suspended, or a budget ceiling reached: nothing else will succeed this cycle either.
                break;
            } catch (Throwable $error) {
                $this->activity->record(
                    category: 'agent',
                    summary: "Scheduled reasoning about objective #{$objective['id']} failed.",
                    subjectType: 'objective',
                    subjectId: (string) $objective['id'],
                    level: 'warning',
                    detail: ['error' => $error->getMessage()],
                );
            } finally {
                $this->objectives->markReasonedNow((int) $objective['id']);
            }
        }

        $this->queue->enqueue($this->type(), [], 'discretionary', gmdate('Y-m-d H:i:s', time() + self::NEXT_RUN_DELAY_SECONDS));
    }

    /** @param array<string, mixed> $objective */
    private function isDue(array $objective): bool
    {
        if ($objective['last_reasoned_at'] === null) {
            return true;
        }

        return strtotime((string) $objective['last_reasoned_at']) <= time() - self::COOLDOWN_MINUTES * 60;
    }

    /** @param array<string, mixed> $objective */
    private function reasonAbout(array $objective): void
    {
        $context = [
            'objective' => [
                'id' => (int) $objective['id'],
                'description' => $objective['description'],
                'status' => $objective['status'],
                'priority' => (int) $objective['priority'],
            ],
            'open_opportunities' => array_map(
                static fn (array $o): array => [
                    'id' => (int) $o['id'],
                    'description' => $o['description'],
                    'status' => $o['status'],
                    'evaluation_score' => $o['evaluation_score'] !== null ? (int) $o['evaluation_score'] : null,
                ],
                $this->opportunities->allForObjective((int) $objective['id']),
            ),
            'recent_proposals' => array_map(
                static fn (array $p): array => [
                    'action_type' => $p['action_type'],
                    'status' => $p['status'],
                    'rationale' => $p['rationale'],
                ],
                $this->proposals->recent(5),
            ),
            // Financial performance evaluation: real revenue/expense, overall and per product,
            // so the model can judge whether an already-published product is working and
            // whether this objective's strategy needs to change.
            'financial_performance' => [
                'overall' => $this->ledger->totals(),
                'by_product' => $this->ledger->totalsByProduct(),
            ],
        ];

        $prompt = 'Take the single next bounded action that advances this business objective, '
            . 'using financial_performance to judge whether anything already published is '
            . 'working. If it has no opportunities yet, propose one. If an opportunity is '
            . 'proposed but not evaluated, evaluate it. If one is approved but has no product, '
            . 'create one. If a draft product has no price, price it. If it is priced, publish '
            . 'it. If a published product is performing poorly, retire it and adjust strategy: '
            . 'set_objective with a revised description or priority. If the objective is finished '
            . 'or cannot proceed, set_objective with status completed or blocked. Otherwise '
            . 'record a note explaining what you are waiting on.';

        $this->agent->act('objective.step', $prompt, $context);
    }
}
