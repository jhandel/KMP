<?php
declare(strict_types=1);

namespace App\Services\Search;

/**
 * The result of one search: groups in display order, whether a budget cut it short, and how
 * long each provider took.
 */
final class SearchOutcome
{
    /**
     * @param list<\App\Services\Search\SearchGroup> $groups Groups with results or failures.
     * @param bool $truncated True when the budget skipped providers the viewer could use.
     * @param array<string, float> $timings Milliseconds per provider key that ran.
     * @param list<string> $resultsPageOnly Labels of kinds the viewer could use that the search box
     *   leaves to the full results page.
     */
    public function __construct(
        public readonly array $groups = [],
        public readonly bool $truncated = false,
        public readonly array $timings = [],
        public readonly array $resultsPageOnly = [],
    ) {
    }

    /** Total milliseconds spent in providers. */
    public function elapsedMilliseconds(): float
    {
        return array_sum($this->timings);
    }
}
