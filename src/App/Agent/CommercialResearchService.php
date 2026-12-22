<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

/**
 * Public web discovery for opportunity and demand evaluation: runs a real search, persists
 * every result as attributable evidence, and returns how many were found. The "demand signal"
 * this gives the reasoning step is deliberately only the evidence itself (what was actually
 * found, and how much of it) -- scoring what it means is a business judgment left to the
 * reasoning step, not manufactured here.
 */
final class CommercialResearchService
{
    public function __construct(
        private readonly SearchProvider $search,
        private readonly ResearchEvidenceRepository $evidence,
    ) {
    }

    public function research(string $query, ?int $objectiveId, int $limit = 5): int
    {
        $results = $this->search->search($query, $limit);

        foreach ($results as $result) {
            $this->evidence->record(
                $objectiveId,
                $query,
                $this->search->name(),
                $result['url'],
                $result['title'],
                $result['snippet'],
            );
        }

        return count($results);
    }
}
