<?php
declare(strict_types=1);

namespace Reports\Policy;

use App\KMP\KmpIdentityInterface;
use App\Model\Entity\Permission;
use App\Policy\BasePolicy;
use Cake\ORM\Query\SelectQuery;
use Reports\Model\Entity\Submission;
use Reports\Services\OfficeReach;

/**
 * Lists of reports. Uses the same readers as {@see SubmissionPolicy}.
 */
class SubmissionsTablePolicy extends BasePolicy
{
    /**
     * Limit a submissions query to reports the member may read (except reports they can file but did not
     * start, which the Reports page lists separately).
     *
     * @param \Cake\ORM\Query\SelectQuery $query Submissions query.
     */
    public function scopeIndex(KmpIdentityInterface $user, $query): SelectQuery
    {
        $memberId = (int)$user->getIdentifier();
        $reach = (new OfficeReach())->below($user);
        if ($reach === null) {
            return $query;
        }
        $visible = [];
        foreach ($reach as $entry) {
            $condition = ['Submissions.office_id IN' => $entry['office_ids']];
            if ($entry['branch_ids'] !== null) {
                if ($entry['branch_ids'] === []) {
                    continue;
                }
                $condition['Submissions.branch_id IN'] = $entry['branch_ids'];
            }
            $visible[] = $condition;
        }
        $allBranches = $this->viewAllBranches($user);
        if ($allBranches === null) {
            $visible[] = ['1 = 1'];
        } elseif ($allBranches !== []) {
            $visible[] = ['Submissions.branch_id IN' => $allBranches];
        }

        $or = [['Submissions.submitted_by_member_id' => $memberId]];
        if ($visible !== []) {
            $or[] = ['Submissions.status !=' => Submission::STATUS_DRAFT, 'OR' => $visible];
        }

        return $query->where(['OR' => $or]);
    }

    /**
     * Branches where the member holds "Can View All Submitted Reports" (null for every branch).
     *
     * The permission is mapped to `SubmissionPolicy`, so it is looked up there.
     *
     * @return list<int>|null
     */
    private function viewAllBranches(KmpIdentityInterface $user): ?array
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
