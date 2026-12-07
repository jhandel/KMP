<?php
declare(strict_types=1);

namespace App\Services\Search;

/**
 * Limits how much of a search runs, for the search box suggestions.
 *
 * Providers run in display order; once either limit is reached no further provider starts,
 * and the outcome is marked truncated so the viewer is pointed to the full results page. The
 * provider already running finishes. A single slow query is bounded by the statement timeout.
 */
final class SearchBudget
{
    /**
     * @param int $maxResults Start no further provider once this many results are shown.
     * @param float $maxMilliseconds Start no further provider once providers have run this long.
     */
    public function __construct(
        public readonly int $maxResults,
        public readonly float $maxMilliseconds,
    ) {
    }

    /** The budget the search box uses. */
    public static function suggestions(): self
    {
        return new self(20, 150.0);
    }
}
