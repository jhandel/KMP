<?php
declare(strict_types=1);

namespace Reports\Services;

use App\KMP\KmpIdentityInterface;
use App\Model\Entity\ActionItem;
use App\Services\ActionItems\ActionItemCompletionForm;
use App\Services\ActionItems\ActionItemCompletionFormProviderInterface;
use App\Services\ServiceResult;
use Cake\ORM\Locator\LocatorAwareTrait;
use Reports\Model\Entity\Obligation;

/**
 * Report to-dos complete only by filing the report: the To-Dos pop-up explains that and refuses completion
 * until the obligation is submitted or excused.
 */
final class ReportTodoCompletionProvider implements ActionItemCompletionFormProviderInterface
{
    use LocatorAwareTrait;

    /**
     * @inheritDoc
     */
    public function canHandle(ActionItem $item): bool
    {
        return $item->entity_type === ReportTodos::ENTITY_TYPE;
    }

    /**
     * @inheritDoc
     */
    public function buildForm(ActionItem $item, KmpIdentityInterface $user): ?ActionItemCompletionForm
    {
        $done = $this->validateCompletion($item);

        return new ActionItemCompletionForm(
            provider: 'Reports.FileReport',
            title: __('File {0}', $item->title),
            description: __('This to-do completes when the report is submitted.'),
            fields: [],
            payload: $done->success ? [] : [
                'blockedReason' => __('Open the report from the To-Dos list and submit it. '
                    . 'The to-do completes when the report is submitted.'),
            ],
        );
    }

    /**
     * @inheritDoc
     */
    public function applySubmission(
        ActionItem $item,
        array $data,
        int $actorId,
        KmpIdentityInterface $user,
    ): ServiceResult {
        return new ServiceResult(true);
    }

    /**
     * @inheritDoc
     */
    public function validateCompletion(ActionItem $item): ServiceResult
    {
        $status = $this->fetchTable('Reports.Obligations')->find()
            ->select(['status'])
            ->where(['id' => (int)$item->entity_id])
            ->enableHydration(false)
            ->first()['status'] ?? null;
        if (in_array($status, [Obligation::STATUS_SUBMITTED, Obligation::STATUS_EXCUSED], true)) {
            return new ServiceResult(true);
        }

        return new ServiceResult(false, __('The report has not been submitted yet.'));
    }
}
