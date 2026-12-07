<?php
declare(strict_types=1);

namespace App\Services\Search;

use App\Model\Entity\Member;
use App\Services\NavigationRegistry;
use Authorization\Exception\Exception as AuthorizationException;

/**
 * Pages from the navigation menu, so a search for "rosters" finds the page itself.
 *
 * Uses the same items and the same per-item access check as the menu, so it never lists a
 * page the menu would hide.
 */
final class NavigationSearchProvider implements SearchProviderInterface
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'pages';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Pages');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'compass';
    }

    /**
     * @inheritDoc
     */
    public function module(): ?string
    {
        return null;
    }

    /**
     * @inheritDoc
     */
    public function isAvailableTo(Member $viewer): bool
    {
        return true;
    }

    /**
     * @inheritDoc
     */
    public function inSuggestions(): bool
    {
        return true;
    }

    /**
     * @inheritDoc
     */
    public function search(string $term, Member $viewer, int $limit): array
    {
        $needle = mb_strtolower($term);
        $hits = [];
        $seen = [];
        foreach (NavigationRegistry::getNavigationItems($viewer) as $item) {
            if (count($hits) >= $limit) {
                break;
            }
            $label = (string)($item['label'] ?? '');
            $url = $item['url'] ?? null;
            if (($item['type'] ?? null) !== 'link' || !is_array($url) || $label === '') {
                continue;
            }
            if (!str_contains(mb_strtolower($label), $needle)) {
                continue;
            }
            $url['plugin'] ??= false;
            $path = array_map(strval(...), (array)($item['mergePath'] ?? []));
            $identity = json_encode([$path, $label, $url]);
            if (isset($seen[$identity]) || !$this->mayOpen($item, $url, $viewer)) {
                continue;
            }
            $seen[$identity] = true;
            $hits[] = new SearchHit($label, $path === [] ? null : implode(' › ', $path), $url);
        }

        return $hits;
    }

    /**
     * Apply the menu's own access rule to one item.
     *
     * @param array<string, mixed> $item Navigation item.
     * @param array<array-key, mixed> $url Item URL with its plugin key set.
     */
    private function mayOpen(array $item, array $url, Member $viewer): bool
    {
        if (!empty($item['skipAuthorization'])) {
            return true;
        }
        try {
            return $viewer->canAccessUrl($url);
        } catch (AuthorizationException) {
            return false;
        }
    }
}
