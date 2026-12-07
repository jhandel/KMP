<?php
declare(strict_types=1);

namespace App\Services;

use Activities\Services\ActivitiesViewCellProvider;
use App\Model\Entity\Branch;
use App\Model\Entity\Gathering;
use App\Model\Entity\GatheringActivity;
use App\Model\Entity\Member;
use App\Model\Entity\Permission;
use Awards\Services\AwardsViewCellProvider;
use Cake\Datasource\EntityInterface;
use Officers\Services\OfficersViewCellProvider;
use Reports\Services\ReportsViewCellProvider;
use Waivers\Services\WaiversViewCellProvider;

/**
 * Composes the module content a core page shows: tabs on record pages, JSON card sections,
 * and the mobile menu.
 *
 * Each host page asks for its own content and hands over the record it already loaded, so
 * nothing is matched against route strings and no module reloads the host record. A module
 * that is switched off for the kingdom contributes nothing.
 *
 * The result is keyed by type, each a list ordered by the cell's `order`.
 */
final class ModuleTabs
{
    public const TYPE_TAB = 'tab';
    public const TYPE_DETAIL = 'detail';
    public const TYPE_JSON = 'json';
    public const TYPE_MOBILE_MENU = 'mobile_menu';

    /**
     * Tabs on a member's page.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function forMember(Member $member, ?Member $viewer): array
    {
        return self::compose($member, [
            'Activities' => fn(): array => ActivitiesViewCellProvider::memberTabs(),
            'Officers' => fn(): array => OfficersViewCellProvider::memberTabs(),
            'Awards' => fn(): array => $viewer === null ? [] : AwardsViewCellProvider::memberTabs($member, $viewer),
        ]);
    }

    /**
     * Sections of a member's JSON card.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function forMemberCard(Member $member): array
    {
        return self::compose($member, [
            'Activities' => fn(): array => ActivitiesViewCellProvider::memberCardCells(),
        ]);
    }

    /**
     * Tabs on a branch page.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function forBranch(Branch $branch): array
    {
        return self::compose($branch, [
            'Officers' => fn(): array => OfficersViewCellProvider::branchTabs($branch),
        ]);
    }

    /**
     * Tabs on a permission page.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function forPermission(Permission $permission): array
    {
        return self::compose($permission, [
            'Activities' => fn(): array => ActivitiesViewCellProvider::permissionTabs(),
        ]);
    }

    /**
     * Tabs on a gathering page.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function forGathering(Gathering $gathering, ?Member $viewer): array
    {
        if ($viewer === null) {
            return [];
        }

        return self::compose($gathering, [
            'Awards' => fn(): array => AwardsViewCellProvider::gatheringTabs($gathering, $viewer),
            'Waivers' => fn(): array => WaiversViewCellProvider::gatheringTabs($gathering, $viewer),
            'Reports' => fn(): array => ReportsViewCellProvider::gatheringTabs($gathering, $viewer),
        ]);
    }

    /**
     * Tabs on a gathering activity page.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function forGatheringActivity(GatheringActivity $activity, ?Member $viewer): array
    {
        if ($viewer === null) {
            return [];
        }

        return self::compose($activity, [
            'Waivers' => fn(): array => WaiversViewCellProvider::gatheringActivityTabs($activity, $viewer),
            'Awards' => fn(): array => AwardsViewCellProvider::gatheringActivityTabs($activity, $viewer),
        ]);
    }

    /**
     * Items for the mobile app menu.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function mobileMenu(?Member $viewer): array
    {
        if ($viewer === null) {
            return [];
        }

        return self::compose(null, [
            'Activities' => fn(): array => ActivitiesViewCellProvider::mobileMenuItems(),
            'Waivers' => fn(): array => WaiversViewCellProvider::mobileMenuItems($viewer),
            'core' => fn(): array => CoreViewCellProvider::mobileMenuItems($viewer),
        ]);
    }

    /**
     * Collect cells from each source that is switched on, attach the host record, and order them.
     *
     * @param \Cake\Datasource\EntityInterface|null $host Record the host page already loaded.
     * @param array<string, callable():list<array<string, mixed>>> $sources Cells by module name.
     * @return array<string, list<array<string, mixed>>>
     */
    private static function compose(?EntityInterface $host, array $sources): array
    {
        $byType = [];
        foreach ($sources as $source => $cells) {
            if (!ModuleAvailability::enabled($source)) {
                continue;
            }
            foreach ($cells() as $cell) {
                $cell['entity'] = $host;
                $byType[$cell['type']][] = $cell;
            }
        }
        foreach ($byType as $type => $cells) {
            usort($cells, fn(array $a, array $b): int => ($a['order'] ?? 999) <=> ($b['order'] ?? 999));
            $byType[$type] = $cells;
        }

        return $byType;
    }
}
