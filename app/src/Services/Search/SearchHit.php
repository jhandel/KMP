<?php
declare(strict_types=1);

namespace App\Services\Search;

/** One global search result the viewer is allowed to see. */
final class SearchHit
{
    /**
     * @param string $title Main text, already limited to fields the viewer may read.
     * @param string|null $subtitle Secondary text, already limited the same way.
     * @param array<array-key, mixed>|string|null $url Destination, or null when the viewer cannot open the record.
     */
    public function __construct(
        public readonly string $title,
        public readonly ?string $subtitle = null,
        public readonly array|string|null $url = null,
    ) {
    }
}
