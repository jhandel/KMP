<?php
declare(strict_types=1);

namespace Reports\Services;

use App\KMP\KmpIdentityInterface;
use App\Model\Entity\ActionItem;
use App\Services\ActionItems\ActionItemCompletionForm;
use App\Services\ActionItems\ActionItemCompletionFormProviderInterface;
use App\Services\ActionItems\ActionItemLifecycleProviderInterface;
use App\Services\ServiceResult;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\Routing\Router;
use Reports\Model\Entity\Obligation;

/**
 * Report to-dos follow the report. Complete on the To-Dos pages opens the report's filing page for a member
 * who can file it, and completion by hand is refused until the obligation is submitted or excused. Reopen on
 * the to-do of a submitted report takes the report back for changes (`SubmissionService::takeBack`), so the
 * to-do is never open while its report counts as filed.
 */
final class ReportTodoCompletionProvider implements
    ActionItemCompletionFormProviderInterface,
    ActionItemLifecycleProviderInterface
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
        $obligation = $this->obligation($item);
        $done = $this->isDone($obligation);
        // The same rule as the filing page (`ObligationPolicy::canFile`).
        $canFile = !$done && $obligation !== null && $user->checkCan('file', $obligation);

        return new ActionItemCompletionForm(
            provider: 'Reports.FileReport',
            title: __('File {0}', $item->title),
            description: __('This to-do completes when the report is submitted.'),
            fields: [],
            payload: $done ? [] : [
                'blockedReason' => $canFile
                    ? __('File the report to complete this to-do. It completes when the report is submitted.')
                    : __('You can\'t file this report right now. The to-do completes when the report is '
                        . 'submitted.'),
            ],
            // The module's fixed public path (as in `ReportLinks`), so it builds without a route table.
            completeUrl: $canFile ? Router::url('/reports/submissions/file/' . $obligation->id) : null,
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
        if ($this->isDone($this->obligation($item))) {
            return new ServiceResult(true);
        }

        return new ServiceResult(false, __('The report has not been submitted yet.'));
    }

    /**
     * A to-do reopened while its report is submitted takes the report back, for a member who can file it.
     * Reopening is refused when the report can't be filed again (excused, no longer expected, contents
     * removed). Every other change needs nothing here: `SubmissionService` and the generator move the
     * obligation first and the to-do after it.
     *
     * @inheritDoc
     */
    public function afterTransition(ActionItem $item, int $actorId, string $fromStatus, array $data = []): ServiceResult
    {
        if (!$item->isOpen()) {
            return new ServiceResult(true);
        }
        $obligation = $this->obligation($item);
        if ($obligation === null) {
            return new ServiceResult(false, __('This report is no longer expected, so its to-do can\'t be reopened.'));
        }
        if ($obligation->acceptsFiling()) {
            return new ServiceResult(true);
        }
        if ($obligation->status !== Obligation::STATUS_SUBMITTED) {
            return new ServiceResult(false, $obligation->status === Obligation::STATUS_EXCUSED
                ? __('This report was excused, so its to-do can\'t be reopened.')
                : __('This report is no longer expected, so its to-do can\'t be reopened.'));
        }
        /** @var \Reports\Model\Entity\Submission|null $submission */
        $submission = $this->fetchTable('Reports.Submissions')->find()
            ->where(['Submissions.obligation_id' => $obligation->id])
            ->first();
        if ($submission === null) {
            return new ServiceResult(false, __('This report can\'t be found, so its to-do can\'t be reopened.'));
        }
        /** @var \App\Model\Entity\Member $member */
        $member = $this->fetchTable('Members')->get($actorId);
        if ((new ReportEligibilityService())->capacityFor($member, $obligation) === null) {
            return new ServiceResult(false, __(
                'Only someone who can file this report can reopen it. An officer above returns it from the '
                . 'report\'s page.',
            ));
        }
        try {
            (new SubmissionService())->takeBack($submission, $actorId);
        } catch (SubmissionConflictException $e) {
            return new ServiceResult(false, $e->getMessage());
        }

        return new ServiceResult(true);
    }

    /**
     * @inheritDoc
     */
    public function transitionConfirmation(ActionItem $item, string $operation): string
    {
        if ($operation !== 'reopen') {
            return __('Mark "{0}" complete?', $item->title);
        }
        if ($this->obligation($item)?->status !== Obligation::STATUS_SUBMITTED) {
            return __('Reopen "{0}"?', $item->title);
        }

        return __(
            'Reopen "{0}" to change the report? It counts as not filed until you submit it again, and the '
            . 'people it was sent to can\'t read it until then.',
            $item->title,
        );
    }

    /**
     * The obligation a report to-do belongs to.
     */
    private function obligation(ActionItem $item): ?Obligation
    {
        /** @var \Reports\Model\Entity\Obligation|null $obligation */
        $obligation = $this->fetchTable('Reports.Obligations')->find()
            ->where(['Obligations.id' => (int)$item->entity_id])
            ->first();

        return $obligation;
    }

    /**
     * Whether nothing is left to file: the report is in, or it was excused.
     */
    private function isDone(?Obligation $obligation): bool
    {
        return $obligation !== null
            && in_array($obligation->status, [Obligation::STATUS_SUBMITTED, Obligation::STATUS_EXCUSED], true);
    }
}
