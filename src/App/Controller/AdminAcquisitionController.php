<?php

declare(strict_types=1);

namespace LjHoliday\App\Controller;

use DomainException;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\CampaignRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\SocialAccountRepository;
use LjHoliday\Framework\Http\Request;
use LjHoliday\Framework\Http\Response;

/**
 * The Acquisition page's own actions, separate from AdminControlsController: the two
 * acquisition-specific activation toggles, and the owner's suspend/resume authority over one
 * social account or one campaign specifically -- never the global suspend switch, which
 * already lives in the shared header. Every action is recorded in the same ActivityLog
 * bin/console suspend/resume already writes to, marked as coming from the dashboard.
 */
final class AdminAcquisitionController
{
    public function __construct(
        private readonly OperationalSettings $settings,
        private readonly ActivityLog $activityLog,
        private readonly SocialAccountRepository $socialAccounts,
        private readonly CampaignRepository $campaigns,
    ) {
    }

    public function setListeningEnabled(Request $request): Response
    {
        $enabled = (string) $request->input('enabled', 'false') === 'true';
        $this->settings->set('social_listening_enabled', $enabled ? 'true' : 'false');
        $this->activityLog->record('system', 'Owner set social_listening_enabled to ' . ($enabled ? 'true' : 'false') . ' (admin dashboard).');

        return Response::redirect('/admin/acquisition');
    }

    public function setPublicationEnabled(Request $request): Response
    {
        $enabled = (string) $request->input('enabled', 'false') === 'true';
        $this->settings->set('social_publication_enabled', $enabled ? 'true' : 'false');
        $this->activityLog->record('system', 'Owner set social_publication_enabled to ' . ($enabled ? 'true' : 'false') . ' (admin dashboard).');

        return Response::redirect('/admin/acquisition');
    }

    public function disableAccount(Request $request, string $id): Response
    {
        $account = $this->socialAccounts->find((int) $id);
        if ($account === null) {
            return Response::redirect('/admin/acquisition');
        }

        $this->socialAccounts->disable((int) $id);
        $this->activityLog->record('system', "Owner disabled social account #{$id} (admin dashboard).");

        return Response::redirect('/admin/acquisition');
    }

    public function resumeAccount(Request $request, string $id): Response
    {
        try {
            $this->socialAccounts->resume((int) $id);
        } catch (DomainException) {
            // Not currently disabled (already resumed from another tab, or never disabled) --
            // the current state wins silently, same as a campaign's own invalid transition.
            return Response::redirect('/admin/acquisition');
        }
        $this->activityLog->record('system', "Owner resumed social account #{$id} (admin dashboard).");

        return Response::redirect('/admin/acquisition');
    }

    public function pauseCampaign(Request $request, string $id): Response
    {
        try {
            $this->campaigns->pause((int) $id);
        } catch (DomainException) {
            // Already paused/terminated, or a double submission from two open tabs -- a plain
            // HTML form, not an API with a contract to enforce; the current state wins silently.
            return Response::redirect('/admin/acquisition');
        }
        $this->activityLog->record('system', "Owner paused campaign #{$id} (admin dashboard).");

        return Response::redirect('/admin/acquisition');
    }

    public function terminateCampaign(Request $request, string $id): Response
    {
        try {
            $this->campaigns->terminate((int) $id);
        } catch (DomainException) {
            return Response::redirect('/admin/acquisition');
        }
        $this->activityLog->record('system', "Owner terminated campaign #{$id} (admin dashboard).");

        return Response::redirect('/admin/acquisition');
    }
}
