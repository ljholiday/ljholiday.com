<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent\Artifacts;

/** A generator's real output: the exact bytes to store and serve, nothing else. */
final class GeneratedArtifact
{
    public function __construct(public readonly string $bytes)
    {
    }
}
