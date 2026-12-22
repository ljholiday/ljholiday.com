<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use RuntimeException;

/** A provider call that failed after a real request was sent, carrying whatever cost it actually incurred, if any. */
final class AiProviderException extends RuntimeException
{
    public function __construct(string $message, public readonly float $incurredCostCents = 0.0)
    {
        parent::__construct($message);
    }
}
