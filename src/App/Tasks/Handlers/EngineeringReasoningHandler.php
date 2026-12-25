<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use LjHoliday\App\Agent\EngineeringRegistryClient;
use LjHoliday\App\Business\EngineeringTicketRepository;

/**
 * Engineering (Issue #83): the sixth functional area, and the only one whose own actions never
 * execute anything directly -- it submits a job to lonnholiday.com's engineering registry and
 * reads a job's own live result back, the same arm's-length relationship every other area has
 * with an external system it does not own. It holds no shell, no GitHub credential and no SSH
 * access; those exist only inside worker/engineering-sandbox.php and
 * worker/engineering-deployer.php's own environments, on a different machine than this
 * application runs on, reachable only through EngineeringRegistryClient.
 *
 * Its backlog is exactly the open tickets report_technical_limitation (business_strategy's own
 * action, not this handler's) has put on file -- engineering never originates a ticket about
 * its own area, only works the ones another area's real reasoning cycle already decided were
 * genuine capability gaps.
 */
final class EngineeringReasoningHandler extends FunctionalAreaReasoningHandler
{
    public function __construct(
        \LjHoliday\App\Agent\FunctionalAreaRepository $areas,
        \LjHoliday\App\Agent\ObjectiveRepository $objectives,
        \LjHoliday\App\Agent\AgentProposalRepository $proposals,
        \LjHoliday\App\Agent\AgentService $agent,
        \LjHoliday\App\Business\ActivityLog $activity,
        \LjHoliday\App\Agent\AgentReasoningGuard $guard,
        private readonly EngineeringTicketRepository $tickets,
        private readonly EngineeringRegistryClient $registry,
    ) {
        parent::__construct($areas, $objectives, $proposals, $agent, $activity, $guard);
    }

    public function areaKey(): string
    {
        return 'engineering';
    }

    public function hasBacklog(): bool
    {
        return $this->registry->configured() && $this->tickets->open() !== [];
    }

    public function allowedActions(): array
    {
        return ['submit_sandbox_job', 'submit_deploy_job', 'resolve_ticket', 'note'];
    }

    protected function buildContext(array $activeObjectives): array
    {
        return [
            'active_objectives' => $activeObjectives,
            'open_tickets' => array_map(
                fn (array $ticket): array => $this->ticketContext($ticket),
                $this->tickets->open(),
            ),
            'recently_resolved' => array_map(
                static fn (array $t): array => [
                    'id' => (int) $t['id'],
                    'description' => $t['description'],
                    'resolution_summary' => $t['resolution_summary'],
                    'expected_metric_name' => $t['expected_metric_name'],
                    'baseline_metric_value' => $t['baseline_metric_value'] !== null ? (float) $t['baseline_metric_value'] : null,
                    'verified_metric_value' => $t['verified_metric_value'] !== null ? (float) $t['verified_metric_value'] : null,
                    'verification_outcome' => $t['verification_outcome'],
                ],
                $this->tickets->recentlyResolved(5),
            ),
            'recent_proposals' => array_map(
                static fn (array $p): array => [
                    'action_type' => $p['action_type'],
                    'status' => $p['status'],
                    'rationale' => $p['rationale'],
                    'rejection_reason' => $p['rejection_reason'],
                    'action_payload' => $p['action_payload'] !== null
                        ? json_decode((string) $p['action_payload'], true)
                        : null,
                ],
                $this->proposals->recentForArea($this->areaKey(), 10),
            ),
        ];
    }

    /** @param array<string, mixed> $ticket @return array<string, mixed> */
    private function ticketContext(array $ticket): array
    {
        $context = [
            'id' => (int) $ticket['id'],
            'description' => $ticket['description'],
            'evidence' => $ticket['evidence'],
            'stage' => $ticket['stage'],
            'last_job_note' => $ticket['last_job_note'],
            'sandbox_job' => null,
            'deploy_job' => null,
            'pr_number' => $ticket['pr_number'] !== null ? (int) $ticket['pr_number'] : null,
            // Issue #85 corrective action (#88): the figure, and its value at report time,
            // resolve_ticket will automatically re-measure and compare the moment this ticket
            // is resolved -- null when this limitation never named one, in which case it
            // resolves exactly as before, with no verification claim either way.
            'expected_metric_name' => $ticket['expected_metric_name'],
            'baseline_metric_value' => $ticket['baseline_metric_value'] !== null ? (float) $ticket['baseline_metric_value'] : null,
        ];

        if ($ticket['sandbox_job_id'] !== null) {
            $context['sandbox_job'] = $this->liveJob(fn () => $this->registry->sandboxJob((int) $ticket['sandbox_job_id']), (int) $ticket['sandbox_job_id']);
        }
        if ($ticket['deploy_job_id'] !== null) {
            $context['deploy_job'] = $this->liveJob(fn () => $this->registry->deployJob((int) $ticket['deploy_job_id']), (int) $ticket['deploy_job_id']);
        }

        return $context;
    }

    /** @param callable(): (array<string, mixed>|null) $fetch @return array<string, mixed> */
    private function liveJob(callable $fetch, int $jobId): array
    {
        $job = $fetch();
        if ($job === null) {
            return ['job_id' => $jobId, 'status' => 'unknown'];
        }

        return [
            'job_id' => $jobId,
            'job_type' => $job['job_type'] ?? null,
            'status' => $job['status'],
            'result' => $job['result'],
            'error' => $job['error'],
        ];
    }

    protected function promptText(): string
    {
        return 'You are this business\'s engineering function, the only one of the six '
            . 'functional areas that ever touches the business\'s own source code, acting on '
            . 'tickets business_strategy has already reported through report_technical_limitation '
            . '-- you never originate a ticket about your own area, only work open_tickets as '
            . 'given. You never execute anything yourself: submit_sandbox_job and '
            . 'submit_deploy_job each queue exactly one job on lonnholiday.com\'s engineering '
            . 'registry and return immediately; a job\'s own live status (sandbox_job / '
            . 'deploy_job on each ticket) is what a later cycle of yours reads back -- never '
            . 'assume a job finished just because you submitted it. The real workflow for one '
            . 'ticket, roughly in order: read_file (sandbox) to see the actual code behind the '
            . 'reported limitation; apply_patch (sandbox, {"files": [{"path", "content"}], '
            . '"description"}) to write a real fix as full file contents, which returns the '
            . 'real git diff, never a diff you write yourself; run_tests (sandbox) against that '
            . 'exact diff, including a regression test for the specific failure -- never '
            . 'declare a fix verified without a passing run_tests result for it; open_pr '
            . '(deploy, {"title", "body", "branch", "diff"} -- diff must be the exact text '
            . 'run_tests just validated, never hand-edited) once tests pass; check_pr_status '
            . '(deploy, {"pr_number"}) to see real CI, not an assumption; merge (deploy, '
            . '{"pr_number"}) only once CI shows success -- it is independently re-verified by '
            . 'the deployer regardless of what you believe; deploy (deploy, {}) to ship current '
            . 'main to production once merged; rollback (deploy, {"reason"}) if a deployed '
            . 'change needs reverting. A held result (protected path, failing CI, a rate limit) '
            . 'is not a failure to retry blindly -- read its reason and decide a genuinely '
            . 'different next step, or record a note explaining why the ticket cannot proceed '
            . 'right now. resolve_ticket ({"ticket_id", "resolution_summary"}) only once the '
            . 'fix is actually deployed and you have real evidence it resolved the reported '
            . 'limitation, not merely merged -- when a ticket carries an expected_metric_name, '
            . 'resolving it automatically re-measures that exact figure and compares it to '
            . 'baseline_metric_value, recorded as verification_outcome regardless of what '
            . 'resolution_summary says, so resolve only once you expect that comparison to '
            . 'actually favor the fix, not merely once the deploy succeeded. recently_resolved '
            . 'showing verification_outcome "ineffective" is not a closed matter -- it is the '
            . 'same open gap, measurably unresolved, and business_strategy is the one who '
            . 'decides whether to report it again. If open_tickets is empty, record a brief '
            . 'note saying so.';
    }
}
