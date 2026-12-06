<?php
declare(strict_types=1);

namespace Reports\Services;

use App\Model\Entity\ActionItem;
use App\Services\ActionItems\ActionItemService;
use Cake\ORM\Locator\LocatorAwareTrait;
use Reports\Model\Entity\Obligation;

/**
 * To-dos for scheduled reports, through the core ActionItems service (design section 10).
 *
 * Each open obligation gets one non-gating to-do for its office at its branch, so the officer and the ER see
 * it. Submitting completes it on behalf of the filer, returning the report reopens it, and excusing cancels
 * it. The to-do can't be completed from the To-Dos page: it links to the report instead.
 */
final class ReportTodos
{
    use LocatorAwareTrait;

    /** Stored identifier of the to-do owner; never renamed. */
    public const ENTITY_TYPE = 'Reports.Obligations';

    /** The one to-do per obligation. */
    public const SOURCE_REF = 'file-report';

    private ActionItemService $items;

    /**
     * @param \App\Services\ActionItems\ActionItemService|null $items Core to-do service.
     */
    public function __construct(?ActionItemService $items = null)
    {
        $this->items = $items ?? new ActionItemService();
    }

    /**
     * Give an open obligation its to-do, once. Obligations that aren't open get none.
     */
    public function materialize(Obligation $obligation): void
    {
        if ($obligation->status !== Obligation::STATUS_OPEN) {
            return;
        }
        $obligation = $this->withNames($obligation);
        $period = ReportPeriods::label($obligation->period_start, $obligation->period_end);
        $this->items->materializeFor(self::ENTITY_TYPE, (int)$obligation->id, [[
            // A plain title: the To-Dos page makes one tab per distinct title.
            'title' => (string)$obligation->form->name,
            'description' => __(
                'File the report for {0} for {1}, {2}.',
                $period,
                $obligation->office->name,
                $obligation->branch->name,
            ),
            'assignee_type' => ActionItem::ASSIGNEE_TYPE_DYNAMIC,
            'assignee_config' => [
                'service' => ReportTodoAssigneeResolver::class,
                'method' => 'resolveMemberIds',
                'kind' => ReportTodoAssigneeResolver::KIND_OFFICE,
                'source_id' => (int)$obligation->office_id,
                'source_key' => (string)$obligation->office->name,
            ],
            'branch_id' => (int)$obligation->branch_id,
            'is_gating' => false,
            'is_terminal' => false,
            'source_ref' => self::SOURCE_REF,
        ]], (int)$obligation->branch_id);
    }

    /**
     * Complete the to-do for whoever filed (deputies and stand-ins aren't assignees).
     */
    public function complete(int $obligationId, int $actorId): void
    {
        $item = $this->item($obligationId);
        if ($item !== null && $item->status === ActionItem::STATUS_OPEN) {
            $this->items->complete((int)$item->id, $actorId, __('Report submitted.'), false);
        }
    }

    /**
     * Reopen the to-do after a report is returned.
     */
    public function reopen(int $obligationId, int $actorId): void
    {
        $item = $this->item($obligationId);
        if ($item !== null && $item->status !== ActionItem::STATUS_OPEN) {
            $this->items->reopen((int)$item->id, $actorId, __('Report returned for changes.'), false);
        }
    }

    /**
     * Cancel the to-do when an obligation is excused.
     */
    public function cancel(int $obligationId, int $actorId): void
    {
        $item = $this->item($obligationId);
        if ($item !== null && $item->status === ActionItem::STATUS_OPEN) {
            $this->items->cancel((int)$item->id, $actorId, __('Report excused.'), false);
        }
    }

    /**
     * The obligation's to-do, if it has one.
     */
    public function item(int $obligationId): ?ActionItem
    {
        /** @var \App\Model\Entity\ActionItem|null $item */
        $item = $this->fetchTable('ActionItems')->find()
            ->where([
                'ActionItems.entity_type' => self::ENTITY_TYPE,
                'ActionItems.entity_id' => $obligationId,
                'ActionItems.source_ref' => self::SOURCE_REF,
            ])
            ->first();

        return $item;
    }

    /**
     * The obligation with its form, office and branch loaded.
     */
    private function withNames(Obligation $obligation): Obligation
    {
        if ($obligation->form !== null && $obligation->office !== null && $obligation->branch !== null) {
            return $obligation;
        }

        return $this->fetchTable('Reports.Obligations')
            ->get($obligation->id, contain: ['Forms', 'Offices', 'Branches']);
    }
}
