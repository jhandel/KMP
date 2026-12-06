<?php
declare(strict_types=1);

namespace Reports\Services;

use App\KMP\KmpIdentityInterface;
use App\Model\Entity\Permission;
use Reports\Policy\SubmissionPolicy;

/**
 * Which offices at which branches a member oversees (design section 11): the offices they reach from
 * above through `OfficeReach`, plus every office at the branches where they hold "Can View All Submitted
 * Reports". Report lists and the compliance view both filter on it, so their rows agree.
 */
final class OversightScope
{
    private OfficeReach $reach;

    /**
     * @param \Reports\Services\OfficeReach|null $reach Upline reach.
     */
    public function __construct(?OfficeReach $reach = null)
    {
        $this->reach = $reach ?? new OfficeReach();
    }

    /**
     * Conditions matching rows the member oversees, for a table with `office_id` and `branch_id`
     * columns. Null means every row; an empty list means none.
     *
     * @param string $alias Table alias, e.g. `Submissions` or `Obligations`.
     * @return list<array<string, mixed>>|null
     */
    public function conditions(KmpIdentityInterface $user, string $alias): ?array
    {
        $reach = $this->reach->below($user);
        if ($reach === null) {
            return null;
        }
        $allBranches = $this->viewAllBranches($user);
        if ($allBranches === null) {
            return [['1 = 1']];
        }
        $visible = [];
        foreach ($reach as $entry) {
            $condition = [$alias . '.office_id IN' => $entry['office_ids']];
            if ($entry['branch_ids'] !== null) {
                if ($entry['branch_ids'] === []) {
                    continue;
                }
                $condition[$alias . '.branch_id IN'] = $entry['branch_ids'];
            }
            $visible[] = $condition;
        }
        if ($allBranches !== []) {
            $visible[] = [$alias . '.branch_id IN' => $allBranches];
        }

        return $visible;
    }

    /**
     * Whether the member oversees anything at all (to show oversight pages and links).
     */
    public function oversees(KmpIdentityInterface $user): bool
    {
        return $this->conditions($user, 'X') !== [];
    }

    /**
     * Branches where the member holds "Can View All Submitted Reports" (null for every branch).
     *
     * The permission is mapped to `SubmissionPolicy`, so it is looked up there.
     *
     * @return list<int>|null
     */
    public function viewAllBranches(KmpIdentityInterface $user): ?array
    {
        if ($user->isSuperUser()) {
            return null;
        }
        $data = $user->getPolicies()[SubmissionPolicy::class]['canViewAllSubmitted'] ?? null;
        if ($data === null) {
            return [];
        }
        if (($data->scoping_rule ?? null) === Permission::SCOPE_GLOBAL) {
            return null;
        }

        return array_map('intval', (array)($data->branch_ids ?? []));
    }
}
