<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks;

/** A unit of scheduled work. Handlers must be idempotent: a task may be retried after a crash. */
interface TaskHandler
{
    /** The task_type value this handler answers for. */
    public function type(): string;

    /** @param array<string, mixed> $payload */
    public function handle(array $payload): void;
}
