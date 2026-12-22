<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use RuntimeException;

/**
 * A provider call that never produced an HTTP response at all: a timeout, a dropped
 * connection, a network failure before any status line arrived. Unlike AiProviderException,
 * there is no known cost here, not even zero -- the request may or may not have reached the
 * provider and been billed. The proposal this caused must stay reserved at its full
 * worst-case cost until a human reconciles it against the provider's own billing record.
 */
final class AiProviderUncertainException extends RuntimeException
{
}
