<?php

declare(strict_types=1);

namespace LjHoliday\App\Business;

use LjHoliday\App\Communications\Mailer;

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
        private readonly string $ownerEmail,
        private readonly string $fromAddress,
    ) {
    }

    /** False, without error, when no owner address is configured yet -- there is simply nothing to send to. */
    public function send(string $subject, string $body): bool
    {
        if ($this->ownerEmail === '' || !filter_var($this->ownerEmail, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $messageId = bin2hex(random_bytes(16)) . '@ljholiday.com';

        return $this->mailer->send($this->fromAddress, $this->ownerEmail, "LJHoliday: {$subject}", $body, $messageId, null);
    }
}
