<?php

declare(strict_types=1);

namespace LjHoliday\App\Controller;

use LjHoliday\App\Agent\ObjectiveRepository;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\Framework\Http\Request;
use LjHoliday\Framework\Http\Response;

/**
 * The one place the admin dashboard changes anything, as opposed to only showing it: suspend,
 * resume, spending budgets and objectives. Every action is recorded in the same ActivityLog
 * `bin/console suspend`/`resume` already write to, marked as coming from the dashboard, so the
 * audit trail never has to guess which interface made a change.
 */
final class AdminControlsController
{
    private const OBJECTIVE_STATUSES = ['active', 'completed', 'blocked'];

    /** Suspend/resume is reachable from every admin page's header, so it redirects back to whichever one the owner was actually on -- never to an arbitrary address a request could supply. */
    private const REDIRECTABLE_PAGES = ['/admin', '/admin/financials', '/admin/activity', '/admin/commerce', '/admin/infrastructure', '/admin/controls', '/admin/acquisition'];

    public function __construct(
        private readonly OperationalSettings $settings,
        private readonly ActivityLog $activityLog,
        private readonly ObjectiveRepository $objectives,
    ) {
    }

    public function suspend(Request $request): Response
    {
        $this->settings->suspend();
        $this->activityLog->record('system', 'Owner suspended new discretionary activity (admin dashboard).', level: 'warning');

        return $this->redirectBack($request);
    }

    public function resume(Request $request): Response
    {
        $this->settings->resume();
        $this->activityLog->record('system', 'Owner resumed discretionary activity (admin dashboard).');

        return $this->redirectBack($request);
    }

    private function redirectBack(Request $request): Response
    {
        $target = (string) $request->input('redirect_to', '/admin/controls');

        return Response::redirect(in_array($target, self::REDIRECTABLE_PAGES, true) ? $target : '/admin/controls');
    }

    public function setBudget(Request $request): Response
    {
        $this->setNonNegativeCents($request, 'ai_daily_budget_cents', 'AI daily budget');
        $this->setNonNegativeCents($request, 'total_operating_capital_cents', 'total operating capital');

        return Response::redirect('/admin/controls');
    }

    /** Display only; see OperationalSettings::ownerTimezone(). A plain HTML form picking from a real <select> of valid identifiers, so an invalid value should never actually arrive -- still refused rather than trusted if one somehow does. */
    public function setTimezone(Request $request): Response
    {
        $timezone = (string) $request->input('owner_timezone', '');
        try {
            $this->settings->setOwnerTimezone($timezone);
            $this->activityLog->record('system', "Owner set the dashboard display timezone to {$timezone} (admin dashboard).");
        } catch (\DomainException) {
            // Plain HTML form, not an API with a contract to enforce -- an unrecognized value is
            // silently ignored, the same tolerance setNonNegativeCents() already applies.
        }

        return Response::redirect('/admin/controls');
    }

    public function createObjective(Request $request): Response
    {
        $description = trim((string) $request->input('description', ''));
        if ($description === '') {
            return Response::redirect('/admin/controls');
        }

        $priority = (int) $request->input('priority', '0');
        $id = $this->objectives->create($description, $priority);
        $this->activityLog->record('system', "Owner created objective #{$id} (admin dashboard).");

        return Response::redirect('/admin/controls');
    }

    public function updateObjective(Request $request, string $id): Response
    {
        $objective = $this->objectives->find((int) $id);
        if ($objective === null) {
            return Response::redirect('/admin/controls');
        }

        $description = trim((string) $request->input('description', $objective['description']));
        $status = (string) $request->input('status', $objective['status']);
        $priority = (int) $request->input('priority', $objective['priority']);

        if ($description === '' || !in_array($status, self::OBJECTIVE_STATUSES, true)) {
            return Response::redirect('/admin/controls');
        }

        $this->objectives->update((int) $id, $description, $status, $priority);
        $this->activityLog->record('system', "Owner updated objective #{$id} (admin dashboard).");

        return Response::redirect('/admin/controls');
    }

    /** Silently ignores a blank or non-numeric field rather than erroring -- this is a plain HTML form, not an API with a contract to enforce. */
    private function setNonNegativeCents(Request $request, string $key, string $label): void
    {
        $raw = $request->input($key);
        if ($raw === null || $raw === '' || !is_numeric($raw) || (float) $raw < 0) {
            return;
        }

        $this->settings->set($key, (string) (float) $raw);
        $this->activityLog->record('system', "Owner set {$label} to {$raw} cents (admin dashboard).");
    }
}
