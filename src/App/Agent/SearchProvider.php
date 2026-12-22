<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

/**
 * One public web search, for commercial research. Provider-independent: CommercialResearchService
 * and everything built on it depends only on this shape, never on a specific search vendor.
 */
interface SearchProvider
{
    /**
     * @return list<array{title: string, url: string, snippet: string}>
     */
    public function search(string $query, int $limit = 5): array;

    /** A short, stable identifier for evidence attribution, e.g. "brave", "scripted". */
    public function name(): string;
}
