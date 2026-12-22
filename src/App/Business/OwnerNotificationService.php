<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

use LjHoliday\App\Communications\Mailer;
use Throwable;

/**
 * The one place LJHoliday emails its own owner, independent of customer correspondence
 * (OutboundMessageService, gated by OUTBOUND_MAIL_ENABLED and autonomous-correspondence
 * authorization): owner notifications are operational visibility, not autonomous business
 * activity, so this sends directly through Mailer regardless of that flag or suspension.
 */
final class OwnerNotificationService
{
    public function __construct(
        private readonly Mailer $mailer,
        private readonly ActivityLog $activity,
        private readonly string $ownerEmail,
        private readonly string $fromAddress,
    ) {
    }

    /**
     * False, without error, when no owner address is configured yet -- there is simply
     * nothing to send to -- or when the transport itself fails. A transport failure is
     * recorded (so it is visible in the activity log and dashboard) but never with
     * requiresOwnerAttention: true -- this is the one send path every such notification
     * already goes through, so letting its own failure re-enter that same mechanism would
     * recurse for as long as the transport stays broken, instead of simply degrading once.
     */
    public function send(string $subject, string $body): bool
    {
        if ($this->ownerEmail === '' || !filter_var($this->ownerEmail, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $messageId = bin2hex(random_bytes(16)) . '@ljholiday.com';

        try {
            $sent = $this->mailer->send($this->fromAddress, $this->ownerEmail, "LJHoliday: {$subject}", $body, $messageId, null);
        } catch (Throwable $error) {
            $this->activity->record(
                category: 'system',
                summary: "Owner notification \"{$subject}\" could not be sent: {$error->getMessage()}",
                level: 'error',
            );

            return false;
        }

        if (!$sent) {
            $this->activity->record(
                category: 'system',
                summary: "Owner notification \"{$subject}\" was not accepted by the mail transport.",
                level: 'warning',
            );
        }

        return $sent;
    }
}
