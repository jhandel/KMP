<?php
declare(strict_types=1);

namespace App\Services;

use App\Model\Entity\Member;
use App\Model\Table\ActionItemsTable;
use App\Model\Table\WorkflowApprovalsTable;
use Cake\ORM\TableRegistry;
use Exception;

/**
 * Core mobile menu items. Composed by {@see \App\Services\ModuleTabs}.
 */
class CoreViewCellProvider
{
    /**
     * Mobile menu items every signed-in member can reach.
     *
     * @param \App\Model\Entity\Member $viewer Signed-in member.
     * @return list<array<string, mixed>>
     */
    public static function mobileMenuItems(Member $viewer): array
    {
        $cells = [];

        if (self::canListGatherings($viewer)) {
            $cells[] = [
                'type' => ModuleTabs::TYPE_MOBILE_MENU,
                'label' => 'Calendar',
                'icon' => 'calendar-event',
                'url' => ['controller' => 'Gatherings', 'action' => 'mobileCalendar', 'plugin' => null],
                'order' => 35,
                'color' => 'events',
                'badge' => null,
            ];
        }

        $cells[] = [
            'type' => ModuleTabs::TYPE_MOBILE_MENU,
            'label' => 'My RSVPs',
            'icon' => 'calendar-check',
            'url' => ['controller' => 'GatheringAttendances', 'action' => 'myRsvps', 'plugin' => null],
            'order' => 36,
            'color' => 'rsvps',
            'badge' => null,
        ];

        $approvalCount = self::countPendingApprovals((int)$viewer->id);
        if ($approvalCount > 0) {
            $cells[] = [
                'type' => ModuleTabs::TYPE_MOBILE_MENU,
                'label' => 'My Approvals',
                'icon' => 'checkbox',
                'url' => ['controller' => 'Approvals', 'action' => 'mobileApprovals', 'plugin' => null],
                'order' => 32,
                'color' => 'approvals',
                'badge' => $approvalCount,
            ];
        }

        $todoCount = self::countOpenTodos((int)$viewer->id);
        if ($todoCount > 0) {
            $cells[] = [
                'type' => ModuleTabs::TYPE_MOBILE_MENU,
                'label' => 'My To-Dos',
                'icon' => 'checks',
                'url' => ['controller' => 'ActionItems', 'action' => 'mobileMyTasks', 'plugin' => null],
                'order' => 33,
                'color' => 'todos',
                'badge' => $todoCount,
            ];
        }

        return $cells;
    }

    /**
     * Whether the calendar is available; shown when the check itself cannot run.
     */
    private static function canListGatherings(Member $viewer): bool
    {
        try {
            $gathering = TableRegistry::getTableLocator()->get('Gatherings')->newEmptyEntity();

            return (bool)$viewer->checkCan('index', $gathering);
        } catch (Exception $e) {
            return true;
        }
    }

    /**
     * @param int $memberId Current member ID
     * @return int Pending approval count
     */
    private static function countPendingApprovals(int $memberId): int
    {
        try {
            return WorkflowApprovalsTable::getPendingApprovalCountForMember($memberId);
        } catch (Exception $e) {
            return 0;
        }
    }

    /**
     * @param int $memberId Current member ID
     * @return int Open to-do count
     */
    private static function countOpenTodos(int $memberId): int
    {
        try {
            return ActionItemsTable::getOpenTaskCountForMember($memberId);
        } catch (Exception $e) {
            return 0;
        }
    }
}
