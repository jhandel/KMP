<?php
declare(strict_types=1);

namespace App\Services\Search;

/** The results one provider returned for a search, as shown under one heading. */
final class SearchGroup
{
    /**
     * @param string $key Stable provider key, used in URLs and element IDs.
     * @param string $label Heading shown to the viewer.
     * @param string $icon KMP icon ID.
     * @param list<\App\Services\Search\SearchHit> $hits Results, best match first.
     * @param bool $hasMore Whether the provider had more results than were asked for.
     * @param bool $failed Whether the provider could not be searched.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $icon,
        public readonly array $hits = [],
        public readonly bool $hasMore = false,
        public readonly bool $failed = false,
    ) {
    }
}
