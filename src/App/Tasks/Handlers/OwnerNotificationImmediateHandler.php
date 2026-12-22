<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use LjHoliday\App\Business\OwnerNotificationService;
use LjHoliday\App\Tasks\TaskHandler;

/**
 * One owner-notification email for one event that already happened: enqueued by
 * ActivityLog::record() itself whenever requiresOwnerAttention is true, so every existing call
 * site that already marks something critical notifies the owner for free. Not self-
 * perpetuating -- one task per event, unlike the six_hourly/daily reports.
 */
final class OwnerNotificationImmediateHandler implements TaskHandler
{
    public function __construct(private readonly OwnerNotificationService $notifications)
    {
    }

    public function type(): string
    {
        return 'owner_notification.immediate';
    }

    /** @param array<string, mixed> $payload */
    public function handle(array $payload): void
    {
        $summary = (string) ($payload['summary'] ?? 'An event needs your attention.');

        $lines = [$summary, ''];
        if (!empty($payload['category'])) {
            $lines[] = "Category: {$payload['category']}";
        }
        if (!empty($payload['level'])) {
            $lines[] = "Level: {$payload['level']}";
        }
        if (!empty($payload['subject_type']) && !empty($payload['subject_id'])) {
            $lines[] = "Subject: {$payload['subject_type']} #{$payload['subject_id']}";
        }
        if (!empty($payload['detail'])) {
            $lines[] = '';
            $lines[] = 'Detail: ' . json_encode($payload['detail'], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        }

        $this->notifications->send($summary, implode("\n", $lines));
    }
}
