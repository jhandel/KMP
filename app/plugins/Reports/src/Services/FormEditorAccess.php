<?php
declare(strict_types=1);

namespace Reports\Services;

use Cake\ORM\Locator\LocatorAwareTrait;

/**
 * Which departments' report forms a member may edit without a Global `Manage Report Forms` grant.
 *
 * A department head is a member who holds a current office in that department at a top-level
 * branch (the kingdom), for example the Kingdom Earl Marshal for martial forms (design decision 5).
 */
class FormEditorAccess
{
    use LocatorAwareTrait;

    /**
     * @var array<int, list<int>>
     */
    private array $cache = [];

    /**
     * Departments the member currently heads.
     *
     * @return list<int>
     */
    public function headedDepartmentIds(int $memberId): array
    {
        if (isset($this->cache[$memberId])) {
            return $this->cache[$memberId];
        }

        $rows = $this->fetchTable('Officers.Officers')->find('current')
            ->select(['department_id' => 'Offices.department_id'])
            ->innerJoinWith('Offices')
            ->innerJoinWith('Branches', fn($q) => $q->where(['Branches.parent_id IS' => null]))
            ->where(['Officers.member_id' => $memberId, 'Offices.department_id IS NOT' => null])
            ->distinct(['Offices.department_id'])
            ->disableHydration()
            ->all();

        return $this->cache[$memberId] = array_values(array_unique(array_map(
            fn(array $row): int => (int)$row['department_id'],
            $rows->toList(),
        )));
    }
}
