<?php
declare(strict_types=1);

namespace App\Policy;

use App\KMP\KmpIdentityInterface;

/**
 * Any signed-in member may use global search.
 *
 * Opening the search grants nothing by itself: each search provider applies the policy of
 * the records it returns.
 */
class SearchControllerPolicy extends BasePolicy
{
    /** Allow the full results page. */
    public function canIndex(KmpIdentityInterface $user, mixed $resource, ...$optionalArgs): bool
    {
        return $user->getIdentifier() !== null;
    }

    /** Allow the search box suggestions. */
    public function canSuggest(KmpIdentityInterface $user, mixed $resource, ...$optionalArgs): bool
    {
        return $this->canIndex($user, $resource, ...$optionalArgs);
    }

    /** Allow the list of kinds the viewer may search. Each kind is still checked when searched. */
    public function canKinds(KmpIdentityInterface $user, mixed $resource, ...$optionalArgs): bool
    {
        return $this->canIndex($user, $resource, ...$optionalArgs);
    }
}
