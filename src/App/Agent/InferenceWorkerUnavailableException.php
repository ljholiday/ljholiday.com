<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use RuntimeException;

/**
 * Thrown by InferenceRegistryProvider when no worker claimed this call's job within the
 * registry's own claim timeout, or claimed it but never finished within its result timeout --
 * the laptop is offline, or the one worker it has is busy. This is the one exception
 * AgentService::actWithFallback() treats as "move to the next tier in the chain," never as a
 * recorded reasoning failure for the area that made the call: opportunistic, best-effort
 * in-house capacity being unavailable right now is an ordinary, expected condition, not an
 * error.
 */
final class InferenceWorkerUnavailableException extends RuntimeException
{
}
