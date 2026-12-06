<?php
declare(strict_types=1);

namespace Reports\Services;

use App\KMP\KmpIdentityInterface;
use App\Model\Entity\Permission;
use Cake\ORM\Locator\LocatorAwareTrait;
use Reports\Model\Entity\Submission;
use Reports\Policy\SubmissionPolicy;

/**
 * Which offices at which branches a member oversees (design section 11): the offices they reach from
 * above through `OfficeReach`, plus every office at the branches where they hold "Can View All Submitted
 * Reports". Report lists and the compliance view both filter on it, so their rows agree.
 */
final class OversightScope
{
    use LocatorAwareTrait;

    private OfficeReach $reach;

    /**
     * Seats each member works in, loaded on first use.
     *
     * @var array<int, list<array{office_id: int, branch_id: int}>>
     */
    private array $held = [];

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

    /**
     * Offices the member holds now (as officer or ER), at their branches. Whoever holds the owning office reads
     * the reports sent to it; deputies read them only when they may file them.
     *
     * @return list<array{office_id: int, branch_id: int}>
     */
    public function heldSeats(KmpIdentityInterface $user): array
    {
        $memberId = (int)$user->getIdentifier();
        if (isset($this->held[$memberId])) {
            return $this->held[$memberId];
        }
        $seats = [];
        foreach ($this->reach->currentPositions($memberId) as $position) {
            $officeId = (int)$position['office_id'];
            $branchId = (int)$position['branch_id'];
            $seats[$officeId . ':' . $branchId] = ['office_id' => $officeId, 'branch_id' => $branchId];
        }

        return $this->held[$memberId] = array_values($seats);
    }

    /**
     * Whether the member holds an office at a branch now.
     */
    public function holds(KmpIdentityInterface $user, int $officeId, int $branchId): bool
    {
        foreach ($this->heldSeats($user) as $seat) {
            if ($seat['office_id'] === $officeId && $seat['branch_id'] === $branchId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Conditions matching submitted reports of the member's own offices, and reports about gatherings they
     * steward on forms that let stewards read them. Empty when there are none.
     *
     * @return list<array<string, mixed>>
     */
    public function ownConditions(KmpIdentityInterface $user, string $alias): array
    {
        $conditions = [];
        foreach ($this->heldSeats($user) as $seat) {
            $conditions[] = [$alias . '.office_id' => $seat['office_id'], $alias . '.branch_id' => $seat['branch_id']];
        }
        $memberId = (int)$user->getIdentifier();
        $stewarded = $this->fetchTable('GatheringStaff')->find()
            ->select(['GatheringStaff.gathering_id'])
            ->where(['GatheringStaff.member_id' => $memberId, 'GatheringStaff.is_steward' => true]);
        $stewardForms = $this->fetchTable('Reports.Forms')->find()
            ->select(['Forms.id'])
            ->where(['Forms.steward_can_view' => true]);
        $conditions[] = [
            $alias . '.gathering_id IN' => $stewarded,
            $alias . '.form_id IN' => $stewardForms,
        ];

        return $conditions;
    }

    /**
     * Whether the member stewards the report's gathering and its form lets stewards read it.
     */
    public function isStewardReader(KmpIdentityInterface $user, Submission $submission): bool
    {
        if ($submission->gathering_id === null) {
            return false;
        }
        $form = $submission->form ?? $this->fetchTable('Reports.Forms')->get($submission->form_id);
        if (!$form->steward_can_view) {
            return false;
        }

        return $this->fetchTable('GatheringStaff')->exists([
            'GatheringStaff.member_id' => (int)$user->getIdentifier(),
            'GatheringStaff.gathering_id' => (int)$submission->gathering_id,
            'GatheringStaff.is_steward' => true,
        ]);
    }
}
