<?php
declare(strict_types=1);

namespace Activities\Services;

use App\Services\ModuleTabs;

/**
 * Activities content shown on core pages. Composed by {@see \App\Services\ModuleTabs}.
 */
class ActivitiesViewCellProvider
{
    /**
     * Tabs on a permission page: the activities that grant the permission.
     *
     * @return list<array<string, mixed>>
     */
    public static function permissionTabs(): array
    {
        return [[
            'type' => ModuleTabs::TYPE_TAB,
            'label' => 'Activities',
            'id' => 'permission-activities',
            'order' => 2,
            'tabBtnBadge' => null,
            'cell' => 'Activities.PermissionActivities',
        ]];
    }

    /**
     * Tabs on a member page: the member's authorizations.
     *
     * @return list<array<string, mixed>>
     */
    public static function memberTabs(): array
    {
        return [[
            'type' => ModuleTabs::TYPE_TAB,
            'label' => 'Authorizations',
            'id' => 'member-authorizations',
            'order' => 1,
            'tabBtnBadge' => null,
            'cell' => 'Activities.MemberAuthorizations',
        ]];
    }

    /**
     * Sections of a member's JSON card: authorization details.
     *
     * @return list<array<string, mixed>>
     */
    public static function memberCardCells(): array
    {
        return [[
            'type' => ModuleTabs::TYPE_JSON,
            'id' => 'memberAuthorizations',
            'order' => 1,
            'cell' => 'Activities.MemberAuthorizationDetailsJSON',
        ]];
    }

    /**
     * Mobile menu items for a signed-in member.
     *
     * @return list<array<string, mixed>>
     */
    public static function mobileMenuItems(): array
    {
        return [[
            'type' => ModuleTabs::TYPE_MOBILE_MENU,
            'label' => 'Request Auths',
            'icon' => 'file-check',
            'url' => [
                'controller' => 'Authorizations',
                'action' => 'mobileRequestAuthorization',
                'plugin' => 'Activities',
            ],
            'order' => 10,
            'color' => 'request',
            'badge' => null,
        ]];
    }
}
