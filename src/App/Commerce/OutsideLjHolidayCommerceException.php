<?php

declare(strict_types=1);

namespace LjHoliday\App\Commerce;

use DomainException;

/**
 * A Checkout Session carries no ljholiday_order_id: another application's object on the same
 * shared Stripe merchant account, not a failure of LJHoliday's own commerce. A caller that
 * receives Stripe events account-wide (StripeWebhookController) must treat this as routine and
 * silently skip it, never as an error -- it is expected to happen regularly whenever another
 * application shares the account, not an incident.
 */
final class OutsideLjHolidayCommerceException extends DomainException
{
}
