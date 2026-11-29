<?php
declare(strict_types=1);

namespace Waivers\Services;

use App\Model\Entity\Gathering;
use App\Model\Entity\GatheringActivity;
use App\Model\Entity\Member;
use App\Services\ModuleTabs;
use Cake\ORM\TableRegistry;

/**
 * Waivers content shown on core pages. Composed by {@see \App\Services\ModuleTabs}.
 */
class WaiversViewCellProvider
{
    /**
     * Tabs on a gathering activity page: the waivers the activity requires.
     *
     * @param \App\Model\Entity\GatheringActivity $activity Activity the page already loaded.
     * @param \App\Model\Entity\Member $viewer Signed-in member.
     * @return list<array<string, mixed>>
     */
    public static function gatheringActivityTabs(GatheringActivity $activity, Member $viewer): array
    {
        // The permission probe has always been keyed by the activity id; kept as is so this
        // refactor does not change who sees the tab.
        if (!self::canViewGatheringWaivers($viewer, (int)$activity->id)) {
            return [];
        }

        return [[
            'type' => ModuleTabs::TYPE_TAB,
            'label' => 'Required Waivers',
            'id' => 'gathering-activity-waivers',
            'order' => 1,
            'tabBtnBadge' => null,
            'cell' => 'Waivers.GatheringActivityWaivers',
        ]];
    }

    /**
     * Tabs on a gathering page: its waivers.
     *
     * @param \App\Model\Entity\Gathering $gathering Gathering the page already loaded.
     * @param \App\Model\Entity\Member $viewer Signed-in member.
     * @return list<array<string, mixed>>
     */
    public static function gatheringTabs(Gathering $gathering, Member $viewer): array
    {
        if (!self::canViewGatheringWaivers($viewer, (int)$gathering->id)) {
            return [];
        }

        return [[
            'type' => ModuleTabs::TYPE_TAB,
            'label' => 'Waivers',
            'id' => 'gathering-waivers',
            'order' => 10,
            'tabBtnBadge' => null,
            'cell' => 'Waivers.GatheringWaivers',
        ]];
    }

    /**
     * Mobile menu items: waiver upload, for members allowed to upload.
     *
     * @param \App\Model\Entity\Member $viewer Signed-in member.
     * @return list<array<string, mixed>>
     */
    public static function mobileMenuItems(Member $viewer): array
    {
        $probe = TableRegistry::getTableLocator()->get('Waivers.GatheringWaivers')->newEmptyEntity();
        if (!$viewer->checkCan('uploadWaivers', $probe)) {
            return [];
        }

        return [[
            'type' => ModuleTabs::TYPE_MOBILE_MENU,
            'label' => 'Submit Waiver',
            'icon' => 'file-upload',
            'url' => ['controller' => 'GatheringWaivers', 'action' => 'mobileSelectGathering', 'plugin' => 'Waivers'],
            'order' => 30,
            'color' => 'waivers',
            'badge' => null,
        ]];
    }

    /**
     * Whether the viewer may see waivers for the gathering id.
     */
    private static function canViewGatheringWaivers(Member $viewer, int $gatheringId): bool
    {
        $probe = TableRegistry::getTableLocator()->get('Waivers.GatheringWaivers')->newEmptyEntity();
        $probe->gathering_id = $gatheringId;

        return (bool)$viewer->checkCan('ViewGatheringWaivers', $probe);
    }
}
