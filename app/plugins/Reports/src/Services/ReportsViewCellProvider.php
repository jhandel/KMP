<?php
declare(strict_types=1);

namespace Reports\Services;

use App\Model\Entity\Gathering;
use App\Model\Entity\Member;
use App\Services\ModuleTabs;

/**
 * Reports content on core record pages. The host page declares it through `ModuleTabs`.
 */
final class ReportsViewCellProvider
{
    /**
     * The Reports tab on a gathering page, shown only when the viewer may see at least one of its reports.
     *
     * @return list<array<string, mixed>>
     */
    public static function gatheringTabs(Gathering $gathering, Member $viewer): array
    {
        $rows = (new GatheringReports())->forViewer((int)$gathering->id, $viewer);
        if ($rows === []) {
            return [];
        }

        return [[
            'type' => ModuleTabs::TYPE_TAB,
            'label' => 'Reports',
            'id' => 'gathering-reports',
            'order' => 9,
            'tabBtnBadge' => null,
            'cell' => 'Reports.GatheringReports',
        ]];
    }
}
