<?php
declare(strict_types=1);

namespace Awards\Services;

use App\Model\Entity\Gathering;
use App\Model\Entity\GatheringActivity;
use App\Model\Entity\Member;
use App\Services\ModuleTabs;

/**
 * Awards content shown on core pages. Composed by {@see \App\Services\ModuleTabs}.
 */
class AwardsViewCellProvider
{
    /**
     * Tabs on a member page: recommendations the member submitted and, for other members,
     * recommendations they received.
     *
     * @param \App\Model\Entity\Member $member Member the page already loaded.
     * @param \App\Model\Entity\Member $viewer Signed-in member.
     * @return list<array<string, mixed>>
     */
    public static function memberTabs(Member $member, Member $viewer): array
    {
        $ownPage = (int)$viewer->id === (int)$member->id;
        $cells = [];

        if ($ownPage || $viewer->can('ViewSubmittedByMember', 'Awards.Recommendations')) {
            $cells[] = [
                'type' => ModuleTabs::TYPE_TAB,
                'label' => 'Submitted Award Recs.',
                'id' => 'member-submitted-recs',
                'order' => 3,
                'tabBtnBadge' => null,
                'cell' => 'Awards.MemberSubmittedRecs',
            ];
        }

        // Nobody sees the recommendations written about themselves.
        if (!$ownPage && $viewer->can('ViewSubmittedForMember', 'Awards.Recommendations')) {
            $cells[] = [
                'type' => ModuleTabs::TYPE_TAB,
                'label' => 'Received Award Recs.',
                'id' => 'recs-for-member',
                'order' => 4,
                'tabBtnBadge' => null,
                'cell' => 'Awards.RecsForMember',
            ];
        }

        return $cells;
    }

    /**
     * Tabs on a gathering activity page: awards that can be given during the activity.
     *
     * @param \App\Model\Entity\GatheringActivity $activity Activity the page already loaded.
     * @param \App\Model\Entity\Member $viewer Signed-in member.
     * @return list<array<string, mixed>>
     */
    public static function gatheringActivityTabs(GatheringActivity $activity, Member $viewer): array
    {
        if (!$viewer->can('view', $activity)) {
            return [];
        }

        return [[
            'type' => ModuleTabs::TYPE_TAB,
            'label' => 'Awards',
            'id' => 'activity-awards',
            'order' => 10,
            'tabBtnBadge' => null,
            'cell' => 'Awards.ActivityAwards',
        ]];
    }

    /**
     * Tabs on a gathering page: the bestowals scheduled for it.
     *
     * @param \App\Model\Entity\Gathering $gathering Gathering the page already loaded.
     * @param \App\Model\Entity\Member $viewer Signed-in member.
     * @return list<array<string, mixed>>
     */
    public static function gatheringTabs(Gathering $gathering, Member $viewer): array
    {
        if (!$viewer->can('ViewGatheringBestowals', 'Awards.Bestowals', $gathering)) {
            return [];
        }

        return [[
            'type' => ModuleTabs::TYPE_TAB,
            'label' => 'Award Bestowals',
            'id' => 'gathering-bestowals',
            'order' => 8,
            'tabBtnBadge' => null,
            'cell' => 'Awards.GatheringBestowals',
        ]];
    }
}
