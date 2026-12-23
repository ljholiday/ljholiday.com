<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

/**
 * The closed vocabulary a product's own commercial presentation can ever use -- a headline, a
 * description and a bounded list of highlights. Nothing here names a product, a price or a
 * strategy: every real product the agent ever creates carries this same structure, so this
 * schema is never written to accommodate one specific product.
 *
 * Deliberately no field for a customer quote or testimonial, for the same reason
 * SitePresentationSchema excludes that section type entirely: the capability to fabricate one
 * does not exist here, rather than being left to prompt language alone.
 */
final class ProductPresentationSchema
{
    public const MAX_HEADLINE_CHARS = 120;
    public const MAX_DESCRIPTION_CHARS = 1500;
    public const MAX_HIGHLIGHTS = 6;
    public const MAX_HIGHLIGHT_CHARS = 160;
}
