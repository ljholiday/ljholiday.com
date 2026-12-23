<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use DomainException;

/** Validates a product presentation spec against ProductPresentationSchema's closed grammar before it is ever stored. */
final class ProductPresentationValidator
{
    /** @param array<string, mixed> $spec @return array{kind: string, headline: string, description: string, highlights: list<string>} */
    public function validate(array $spec): array
    {
        $headline = trim((string) ($spec['headline'] ?? ''));
        $description = trim((string) ($spec['description'] ?? ''));
        if ($headline === '' || mb_strlen($headline) > ProductPresentationSchema::MAX_HEADLINE_CHARS) {
            throw new DomainException('A product presentation needs a non-empty headline within ' . ProductPresentationSchema::MAX_HEADLINE_CHARS . ' characters.');
        }
        if ($description === '' || mb_strlen($description) > ProductPresentationSchema::MAX_DESCRIPTION_CHARS) {
            throw new DomainException('A product presentation needs a non-empty description within ' . ProductPresentationSchema::MAX_DESCRIPTION_CHARS . ' characters.');
        }

        $rawHighlights = $spec['highlights'] ?? [];
        if (!is_array($rawHighlights) || count($rawHighlights) > ProductPresentationSchema::MAX_HIGHLIGHTS) {
            throw new DomainException('A product presentation may have at most ' . ProductPresentationSchema::MAX_HIGHLIGHTS . ' highlights.');
        }

        $highlights = [];
        foreach ($rawHighlights as $highlight) {
            $highlight = trim((string) $highlight);
            if ($highlight === '' || mb_strlen($highlight) > ProductPresentationSchema::MAX_HIGHLIGHT_CHARS) {
                throw new DomainException('Each highlight must be non-empty and within ' . ProductPresentationSchema::MAX_HIGHLIGHT_CHARS . ' characters.');
            }
            $highlights[] = $highlight;
        }

        return ['kind' => 'product_presentation', 'headline' => $headline, 'description' => $description, 'highlights' => $highlights];
    }
}
