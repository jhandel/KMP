<?php
declare(strict_types=1);

namespace App\Services\Search;

use App\Model\Entity\Member;

/**
 * One kind of record in global search.
 *
 * A provider owns the authorization of its own results: it returns only records the viewer
 * could already find on that record type's list page, and matches private fields only where
 * the viewer may read them. See `app/docs/global-search.md`.
 */
interface SearchProviderInterface
{
    /** Stable key used in URLs and element IDs, such as `members`. */
    public function key(): string;

    /** Heading shown above this provider's results. */
    public function label(): string;

    /** KMP icon ID shown beside the heading. */
    public function icon(): string;

    /** Module that must be on for the kingdom, or null for core records. */
    public function module(): ?string;

    /**
     * Whether the viewer may use this kind's list page at all. Must not query the database:
     * the dropdown budget asks every provider before deciding what to skip.
     */
    public function isAvailableTo(Member $viewer): bool;

    /**
     * Whether this kind appears in the search box. A kind that answers false is searched only on
     * the full results page, and the search box says it was left out.
     */
    public function inSuggestions(): bool;

    /**
     * Find records matching the term that the viewer may see.
     *
     * @param string $term Trimmed search text of at least the minimum length.
     * @param \App\Model\Entity\Member $viewer Member the results are for.
     * @param int $limit Largest number of results to return.
     * @return list<\App\Services\Search\SearchHit> Best match first.
     */
    public function search(string $term, Member $viewer, int $limit): array;
}
