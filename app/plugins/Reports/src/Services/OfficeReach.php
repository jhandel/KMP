<?php
declare(strict_types=1);

namespace Reports\Services;

use App\KMP\KmpIdentityInterface;
use App\Model\Entity\Permission;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Officers\Policy\OfficerPolicy;

/**
 * Which offices, at which branches, a member reaches from above through their own offices.
 *
 * It applies the rule `OfficesTable::officesMemberCanWork` uses for one branch, for every branch at once:
 * each current office of the member, with the deputy, direct-report or reporting-tree permission that
 * office grants, reaches those offices at the branches the grant covers. Reports use it for uplines.
 */
final class OfficeReach
{
    use LocatorAwareTrait;

    /** Permission => how far it reaches below the member's office. */
    private const REACH = [
        'canWorkWithOfficerDeputies' => 'getDeputyOffices',
        'canWorkWithOfficerDirectReports' => 'getDirectReportOffices',
        'canWorkWithOfficerReportingTree' => 'getReportingTreeOffices',
    ];

    /**
     * @var array<int, list<array{office_ids: list<int>, branch_ids: list<int>|null}>>
     */
    private array $cache = [];

    /**
     * Offices the member reaches from above. Each entry pairs offices with the branches they are reached
     * at (null = every branch). Super users reach everything, which is returned as null.
     *
     * @return list<array{office_ids: list<int>, branch_ids: list<int>|null}>|null
     */
    public function below(KmpIdentityInterface $user, ?DateTime $now = null): ?array
    {
        if ($user->isSuperUser()) {
            return null;
        }
        $memberId = (int)$user->getIdentifier();
        if (isset($this->cache[$memberId]) && $now === null) {
            return $this->cache[$memberId];
        }

        $offices = $this->fetchTable('Officers.Offices');
        $policies = $user->getPolicies()[OfficerPolicy::class] ?? [];
        $entries = [];
        foreach ($this->currentPositions($memberId, $now) as $position) {
            foreach (self::REACH as $method => $finder) {
                $branches = $this->grantedBranches($policies[$method] ?? null, (int)$position['id']);
                if ($branches === false) {
                    continue;
                }
                /** @var list<int> $officeIds */
                $officeIds = array_map('intval', $offices->{$finder}((int)$position['office_id']));
                if ($officeIds !== []) {
                    $entries[] = ['office_ids' => $officeIds, 'branch_ids' => $branches];
                }
            }
        }

        if ($now === null) {
            $this->cache[$memberId] = $entries;
        }

        return $entries;
    }

    /**
     * Whether the member reaches one office at one branch from above.
     */
    public function reaches(KmpIdentityInterface $user, int $officeId, int $branchId): bool
    {
        $entries = $this->below($user);
        if ($entries === null) {
            return true;
        }
        foreach ($entries as $entry) {
            if (
                in_array($officeId, $entry['office_ids'], true)
                && ($entry['branch_ids'] === null || in_array($branchId, $entry['branch_ids'], true))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The member's current offices.
     *
     * @return list<array{id: int, office_id: int, branch_id: int}>
     */
    public function currentPositions(int $memberId, ?DateTime $now = null): array
    {
        /** @var list<array{id: int, office_id: int, branch_id: int}> $rows */
        $rows = $this->fetchTable('Officers.Officers')->find('current', effectiveDate: $now)
            ->select(['Officers.id', 'Officers.office_id', 'Officers.branch_id'])
            ->where(['Officers.member_id' => $memberId])
            ->enableHydration(false)
            ->toArray();

        return $rows;
    }

    /**
     * Branches where a permission granted through this officer assignment applies.
     *
     * Mirrors `BasePolicy::_hasPolicy` with a grant-source check: the grant must come from this
     * assignment (or be a direct grant), and the branch must be in both the grant's and the permission's
     * branches.
     *
     * @param object|null $data Policy method data from the member's policies.
     * @return list<int>|false|null Branch ids, null for every branch, false when not granted.
     */
    private function grantedBranches(?object $data, int $officerId): array|false|null
    {
        if ($data === null) {
            return false;
        }
        $permissionBranches = ($data->scoping_rule ?? null) === Permission::SCOPE_GLOBAL
            ? null
            : array_map('intval', (array)($data->branch_ids ?? []));

        $sources = $data->grant_sources ?? [(object)[
            'entity_type' => $data->entity_type ?? null,
            'entity_id' => $data->entity_id ?? null,
            'branch_ids' => $data->branch_ids ?? null,
        ]];
        foreach ($sources as $source) {
            if (($source->entity_type ?? null) === 'Direct Grant') {
                return $permissionBranches;
            }
            if (
                ($source->entity_type ?? null) === 'Officers.Officers'
                && (int)($source->entity_id ?? 0) === $officerId
            ) {
                $sourceBranches = isset($source->branch_ids) && $source->branch_ids !== null
                    ? array_map('intval', (array)$source->branch_ids)
                    : null;
                if ($sourceBranches === null) {
                    return $permissionBranches;
                }
                if ($permissionBranches === null) {
                    return $sourceBranches;
                }

                return array_values(array_intersect($sourceBranches, $permissionBranches));
            }
        }

        return false;
    }
}
