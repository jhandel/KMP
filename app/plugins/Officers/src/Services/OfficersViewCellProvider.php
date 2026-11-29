<?php
declare(strict_types=1);

namespace Officers\Services;

use App\Model\Entity\Branch;
use App\Services\ModuleTabs;

/**
 * Officers content shown on core pages. Composed by {@see \App\Services\ModuleTabs}.
 */
class OfficersViewCellProvider
{
    /**
     * Tabs on a branch page: its officers, for branches that can have them.
     *
     * @param \App\Model\Entity\Branch $branch Branch the page already loaded.
     * @return list<array<string, mixed>>
     */
    public static function branchTabs(Branch $branch): array
    {
        if (!$branch->can_have_officers) {
            return [];
        }

        return [[
            'type' => ModuleTabs::TYPE_TAB,
            'label' => 'Officers',
            'id' => 'branch-officers',
            'order' => 1,
            'tabBtnBadge' => null,
            'cell' => 'Officers.BranchOfficers',
        ]];
    }

    /**
     * Tabs on a member page: the offices the member holds.
     *
     * @return list<array<string, mixed>>
     */
    public static function memberTabs(): array
    {
        return [[
            'type' => ModuleTabs::TYPE_TAB,
            'label' => 'Offices',
            'id' => 'member-officers',
            'order' => 2,
            'tabBtnBadge' => null,
            'cell' => 'Officers.MemberOfficers',
        ]];
    }
}
