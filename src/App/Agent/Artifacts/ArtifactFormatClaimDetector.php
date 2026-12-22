<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent\Artifacts;

/**
 * A fixed, literal keyword check for what format a product's own text claims to be -- the same
 * bounded, no-judgment-call discipline AgentActionExecutor::CONTACT_INVITATION_PHRASES already
 * applies to "does this source invite contact". It is deliberately not a general claims-
 * understanding system: it only ever recognizes a claim for a format this registry actually has
 * a generator for (by construction, every entry below maps to a real registered key), so it can
 * confirm a detected claim is honored, but it can never itself tell you an opportunity promises
 * something unbuildable -- that is what manufacturing_capabilities in the reasoning prompt, and
 * a human reviewing bin/console artifact:reevaluate-opportunities, are for.
 *
 * Text naming no recognized format at all (an email course, a guide, most plain-language
 * descriptions) detects nothing, and is treated as compatible with whatever format is actually
 * used -- this check exists to catch one specific, real failure mode (sell "spreadsheet",
 * deliver text), not to arbitrate every possible phrasing.
 */
final class ArtifactFormatClaimDetector
{
    /** @var array<string, list<string>> registered format key => the literal, lowercased phrases that claim it */
    private const KEYWORDS_BY_FORMAT = [
        'spreadsheet.xlsx' => ['spreadsheet', 'workbook', 'excel', '.xlsx', 'xlsx file'],
    ];

    /** The registered format key a piece of text claims, or null if it names none of them. */
    public static function detect(string $text): ?string
    {
        $lowered = strtolower($text);
        foreach (self::KEYWORDS_BY_FORMAT as $formatKey => $keywords) {
            foreach ($keywords as $keyword) {
                if (str_contains($lowered, $keyword)) {
                    return $formatKey;
                }
            }
        }

        return null;
    }
}
