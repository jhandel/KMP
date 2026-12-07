<?php
declare(strict_types=1);

namespace Reports\Services;

use App\Model\Entity\ActionItem;
use App\Services\ActionItems\ActionItemAssigneeResolver;
use App\Services\ActionItems\ActionItemDelegationProviderInterface;
use Cake\ORM\Locator\LocatorAwareTrait;
use Reports\Model\Entity\Obligation;

/**
 * Lets the To-Dos page find reports after gatherings for the staff responsible for them (design section 10).
 * Their to-do is stored against the owning office, so the office lookup alone would miss a visiting marshal.
 * The candidate check is one lookup on the responsibility table; `ReportTodoAssigneeResolver` then confirms who
 * is responsible, so this provider grants nothing by itself.
 */
final class ReportTodoDelegationProvider implements ActionItemDelegationProviderInterface
{
    use LocatorAwareTrait;

    /**
     * @inheritDoc
     */
    public function isMemberEligible(ActionItem $item, int $memberId, ActionItemAssigneeResolver $resolver): bool
    {
        return false;
    }

    /**
     * @inheritDoc
     */
    public function getEligibleMemberIds(ActionItem $item, ActionItemAssigneeResolver $resolver): array
    {
        return [];
    }

    /**
     * Open report to-dos on gatherings where the member is responsible staff.
     *
     * @inheritDoc
     */
    public function candidateConditions(int $memberId): array
    {
        if ($memberId <= 0) {
            return [];
        }

        return [[
            'ActionItems.entity_type' => ReportTodos::ENTITY_TYPE,
            'ActionItems.entity_id IN' => $this->fetchTable('Reports.Obligations')->find()
                ->select(['Obligations.id'])
                ->where([
                    'Obligations.status' => Obligation::STATUS_OPEN,
                    'Obligations.gathering_id IN' => (new ResponsibleStaff())->gatheringIdsQuery($memberId),
                ]),
        ]];
    }
}
