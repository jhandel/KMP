<?php
declare(strict_types=1);

namespace Reports\Services;

use App\Model\Entity\ActionItem;
use App\Services\ActionItems\ActionItemService;
use Cake\ORM\Locator\LocatorAwareTrait;
use Reports\Model\Entity\Obligation;
use Reports\Model\Table\ObligationsTable;

/**
 * To-dos for scheduled and triggered reports, through the core ActionItems service (design section 10).
 *
 * Each open obligation gets one non-gating to-do for its office at its branch, so the officer and the ER see
 * it. A report after a gathering is shared instead by the staff responsible for what it covers, and goes to the
 * office only when none of them has an account (see ReportTodoAssigneeResolver). Submitting completes it on behalf
 * of the filer, returning the report reopens it, and excusing cancels it. The to-do can't be completed from the
 * To-Dos page: it links to the report instead.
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
        $this->items->materializeFor(
            self::ENTITY_TYPE,
            (int)$obligation->id,
            [$this->definition($obligation)],
            (int)$obligation->branch_id,
        );
    }

    /**
     * Point an open to-do at the obligation's current office and branch after it was re-routed.
     */
    public function refresh(Obligation $obligation): void
    {
        $item = $this->item((int)$obligation->id);
        if ($item === null) {
            return;
        }
        $definition = $this->definition($this->withNames($obligation, true));
        $item->patch([
            'description' => $definition['description'],
            'assignee_config' => $definition['assignee_config'],
            'branch_id' => $definition['branch_id'],
        ], ['guard' => false]);
        $this->fetchTable('ActionItems')->save($item);
    }

    /**
     * Bring back the to-do of an obligation that was cancelled with its gathering: reopen it, or create it when
     * the obligation is open and never had one.
     */
    public function reinstate(Obligation $obligation): void
    {
        $item = $this->item((int)$obligation->id);
        if ($item === null) {
            if ($obligation->status === Obligation::STATUS_OPEN) {
                $this->materialize($obligation);
            }

            return;
        }
        $this->refresh($obligation);
        if ($item->status !== ActionItem::STATUS_OPEN && $obligation->status === Obligation::STATUS_OPEN) {
            $this->items->reopen((int)$item->id, 0, __('The gathering is back on.'), false);
        }
    }

    /**
     * Delete an obligation's to-do, for an obligation that is removed before it ever opened.
     */
    public function remove(int $obligationId): void
    {
        $this->fetchTable('ActionItems')->deleteAll([
            'entity_type' => self::ENTITY_TYPE,
            'entity_id' => $obligationId,
            'source_ref' => self::SOURCE_REF,
        ]);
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
     * Reopen the to-do after a report is returned or an excuse is undone.
     *
     * This runs after the change that asked for it has been saved, so the obligation may have moved on in
     * between: excused, or its returned report removed. The obligation's row is locked and read again, and
     * the to-do is reopened only while the report is still expected. Whatever closes the obligation next
     * waits for the lock and then finds the to-do open, so it can cancel it.
     */
    public function reopen(int $obligationId, int $actorId): void
    {
        $obligations = $this->fetchTable('Reports.Obligations');
        assert($obligations instanceof ObligationsTable);
        $obligations->getConnection()->transactional(function () use ($obligations, $obligationId, $actorId): bool {
            $obligation = $obligations->lock($obligationId);
            if ($obligation === null || $obligation->status !== Obligation::STATUS_OPEN) {
                return true;
            }
            $item = $this->item($obligationId);
            if ($item !== null && $item->status !== ActionItem::STATUS_OPEN) {
                $this->items->reopen((int)$item->id, $actorId, __('Report returned for changes.'), false);
            }

            return true;
        });
    }

    /**
     * Cancel the to-do when an obligation is excused.
     */
    public function cancel(int $obligationId, int $actorId, ?string $note = null): void
    {
        $item = $this->item($obligationId);
        if ($item !== null && $item->status === ActionItem::STATUS_OPEN) {
            $this->items->cancel((int)$item->id, $actorId, $note ?? __('Report excused.'), false);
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
     * The to-do of one obligation. A triggered report's is shared by its responsible staff, falling back to the
     * office's officer and ER; either way it is looked up through the office at the branch.
     *
     * @return array<string, mixed>
     */
    private function definition(Obligation $obligation): array
    {
        $config = [
            'service' => ReportTodoAssigneeResolver::class,
            'method' => 'resolveMemberIds',
            'kind' => ReportTodoAssigneeResolver::KIND_OFFICE,
            'source_id' => (int)$obligation->office_id,
            'source_key' => (string)$obligation->office->name,
        ];
        if ($obligation->isTriggered()) {
            $config['responsible_staff'] = true;
        }

        return [
            // A plain title: the To-Dos page makes one tab per distinct title.
            'title' => (string)$obligation->form->name,
            'description' => __(
                'File the report for {0} for {1}, {2}.',
                (new ObligationLabels())->label($obligation),
                $obligation->office->name,
                $obligation->branch->name,
            ),
            'assignee_type' => ActionItem::ASSIGNEE_TYPE_DYNAMIC,
            'assignee_config' => $config,
            'branch_id' => (int)$obligation->branch_id,
            'is_gating' => false,
            'is_terminal' => false,
            'source_ref' => self::SOURCE_REF,
        ];
    }

    /**
     * The obligation with its form, office and branch loaded.
     */
    private function withNames(Obligation $obligation, bool $reload = false): Obligation
    {
        if (
            !$reload && $obligation->form !== null && $obligation->office !== null && $obligation->branch !== null
        ) {
            return $obligation;
        }

        return $this->fetchTable('Reports.Obligations')
            ->get($obligation->id, contain: ['Forms', 'Offices', 'Branches']);
    }
}
