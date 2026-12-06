<?php
declare(strict_types=1);

namespace Reports\Services;

use App\KMP\KmpIdentityInterface;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Cake\ORM\Locator\LocatorAwareTrait;
use InvalidArgumentException;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Submission;
use Throwable;

/**
 * The only writer of submissions: drafts, submit, return, resubmit and review (design section 4).
 * One submission exists per obligation; a returned report is resubmitted, not replaced, and every
 * submit, return, resubmit and review adds a revision.
 */
final class SubmissionService
{
    use LocatorAwareTrait;

    private AnswerValidator $validator;

    private ?DataBlockSnapshot $snapshot;

    private ?ReportTodos $todos;

    private ?ReportNotifier $notifier;

    /**
     * @param \Reports\Services\AnswerValidator|null $validator Answer checks.
     * @param \Reports\Services\DataBlockSnapshot|null $snapshot Saves data block references and values on submit.
     * @param \Reports\Services\ReportTodos|null $todos Completes and reopens the obligation's to-do.
     * @param \Reports\Services\ReportNotifier|null $notifier Sends the submitted and returned emails.
     */
    public function __construct(
        ?AnswerValidator $validator = null,
        ?DataBlockSnapshot $snapshot = null,
        ?ReportTodos $todos = null,
        ?ReportNotifier $notifier = null,
    ) {
        $this->validator = $validator ?? new AnswerValidator();
        $this->snapshot = $snapshot;
        $this->todos = $todos;
        $this->notifier = $notifier;
    }

    /**
     * The obligation's submission, created as an empty draft against the form's current version when
     * there is none. A draft moves to the newest published version; answers carry over by key.
     */
    public function forObligation(Obligation $obligation): Submission
    {
        $table = $this->fetchTable('Reports.Submissions');
        $form = $this->fetchTable('Reports.Forms')->get($obligation->form_id);
        if ($form->current_version_id === null) {
            throw new InvalidArgumentException('The form has no published version.');
        }

        /** @var \Reports\Model\Entity\Submission|null $submission */
        $submission = $table->find()->where(['Submissions.obligation_id' => $obligation->id])->first();
        if ($submission === null) {
            $submission = $table->newEmptyEntity();
            $submission->patch([
                'form_id' => $obligation->form_id,
                'form_version_id' => $form->current_version_id,
                'obligation_id' => $obligation->id,
                'office_id' => $obligation->office_id,
                'branch_id' => $obligation->branch_id,
                'status' => Submission::STATUS_DRAFT,
                'answers' => [],
                'period_start' => $obligation->period_start,
                'period_end' => $obligation->period_end,
            ], ['guard' => false]);
            $table->saveOrFail($submission);
        } elseif (
            $submission->status === Submission::STATUS_DRAFT
            && $submission->form_version_id !== $form->current_version_id
        ) {
            $submission->form_version_id = $form->current_version_id;
            $table->saveOrFail($submission);
        }

        return $submission;
    }

    /**
     * Save answers without submitting. Answers that can't be stored are dropped and reported.
     *
     * @param array<string, mixed> $posted Posted answers.
     * @return array<string, list<string>> Problems by field key.
     */
    public function saveDraft(Submission $submission, array $posted): array
    {
        $this->assertEditable($submission);
        $result = $this->validator->check($this->schemaOf($submission), $posted, false);
        $submission->answers = $result['answers'];
        $this->fetchTable('Reports.Submissions')->saveOrFail($submission);

        return $result['errors'];
    }

    /**
     * Submit, or resubmit after a return. Nothing is saved when an answer is missing or invalid.
     *
     * @param array<string, mixed> $posted Posted answers.
     * @param string $capacity The capacity the member files in.
     * @return array<string, list<string>> Problems by field key; empty when submitted.
     */
    public function submit(
        Submission $submission,
        array $posted,
        KmpIdentityInterface $user,
        string $capacity,
        ?DateTime $now = null,
    ): array {
        $this->assertEditable($submission);
        $result = $this->validator->check($this->schemaOf($submission), $posted, true);
        if ($result['errors'] !== []) {
            $submission->answers = $result['answers'];

            return $result['errors'];
        }

        $now ??= DateTime::now();
        $resubmitting = $submission->status === Submission::STATUS_RETURNED;
        $memberId = (int)$user->getIdentifier();
        $table = $this->fetchTable('Reports.Submissions');
        $table->getConnection()->transactional(function () use (
            $table,
            $submission,
            $result,
            $memberId,
            $capacity,
            $now,
            $resubmitting,
        ): void {
            $submission->patch([
                'answers' => $result['answers'],
                'status' => Submission::STATUS_SUBMITTED,
                'submitted_at' => $now,
                'submitted_by_member_id' => $memberId,
                'submitted_capacity' => $capacity,
                'officer_id' => $this->officerIdFor($memberId, $submission),
                'reviewed_by_member_id' => null,
                'reviewed_at' => null,
            ], ['guard' => false]);
            $table->saveOrFail($submission);
            $this->snapshot?->save($submission);
            $this->revise($submission, $resubmitting ? 'resubmitted' : 'submitted', $memberId, null, true);
            if ($submission->obligation_id !== null) {
                $this->fetchTable('Reports.Obligations')->updateAll(
                    ['status' => Obligation::STATUS_SUBMITTED, 'submission_id' => $submission->id],
                    ['id' => $submission->obligation_id],
                );
            }
        });

        $this->afterCommit('submitted', function () use ($submission, $memberId, $user): void {
            if ($submission->obligation_id === null) {
                return;
            }
            $this->todos?->complete((int)$submission->obligation_id, $memberId);
            $this->notifier?->submitted($submission, $this->obligationOf($submission), $user->getAsMember());
        });

        return [];
    }

    /**
     * Return a submitted report to its filer with a comment. Its obligation reopens.
     */
    public function returnToFiler(Submission $submission, KmpIdentityInterface $user, string $comment): void
    {
        if ($submission->status !== Submission::STATUS_SUBMITTED) {
            throw new InvalidArgumentException('Only a submitted report can be returned.');
        }
        $comment = trim($comment);
        if ($comment === '') {
            throw new InvalidArgumentException('Say what needs changing.');
        }
        $table = $this->fetchTable('Reports.Submissions');
        $table->getConnection()->transactional(function () use ($table, $submission, $user, $comment): void {
            $submission->patch([
                'status' => Submission::STATUS_RETURNED,
                'reviewed_by_member_id' => null,
                'reviewed_at' => null,
            ], ['guard' => false]);
            $table->saveOrFail($submission);
            $this->revise($submission, 'returned', (int)$user->getIdentifier(), $comment, false);
            if ($submission->obligation_id !== null) {
                $this->fetchTable('Reports.Obligations')->updateAll(
                    ['status' => Obligation::STATUS_OPEN],
                    ['id' => $submission->obligation_id],
                );
            }
        });

        $this->afterCommit('returned', function () use ($submission, $user, $comment): void {
            if ($submission->obligation_id === null) {
                return;
            }
            $this->todos?->reopen((int)$submission->obligation_id, (int)$user->getIdentifier());
            $this->notifier?->returned($submission, $this->obligationOf($submission), $user->getAsMember(), $comment);
        });
    }

    /**
     * Acknowledge a submitted report. Not an approval step.
     */
    public function markReviewed(Submission $submission, KmpIdentityInterface $user, ?DateTime $now = null): void
    {
        if ($submission->status !== Submission::STATUS_SUBMITTED) {
            throw new InvalidArgumentException('Only a submitted report can be marked reviewed.');
        }
        $table = $this->fetchTable('Reports.Submissions');
        $table->getConnection()->transactional(function () use ($table, $submission, $user, $now): void {
            $submission->patch([
                'reviewed_by_member_id' => (int)$user->getIdentifier(),
                'reviewed_at' => $now ?? DateTime::now(),
            ], ['guard' => false]);
            $table->saveOrFail($submission);
            $this->revise($submission, 'reviewed', (int)$user->getIdentifier(), null, false);
        });
    }

    /**
     * The schema of the submission's version.
     *
     * @return array<string, mixed>
     */
    public function schemaOf(Submission $submission): array
    {
        $version = $submission->form_version
            ?? $this->fetchTable('Reports.FormVersions')->get($submission->form_version_id);

        return (array)$version->schema;
    }

    /**
     * To-do and email follow-ups, after the change is saved. A failure here is logged and never undoes it.
     */
    private function afterCommit(string $event, callable $work): void
    {
        if ($this->todos === null && $this->notifier === null) {
            return;
        }
        try {
            $work();
        } catch (Throwable $e) {
            Log::error(sprintf('Reports: follow-up after report %s failed: %s', $event, $e->getMessage()));
        }
    }

    /**
     * The submission's obligation with what emails need.
     */
    private function obligationOf(Submission $submission): Obligation
    {
        return $this->fetchTable('Reports.Obligations')->get(
            $submission->obligation_id,
            contain: ['Forms', 'Offices', 'Branches', 'Schedules'],
        );
    }

    /**
     * Refuse changes once a report is submitted.
     */
    private function assertEditable(Submission $submission): void
    {
        if (!$submission->isEditable()) {
            throw new InvalidArgumentException('This report has been submitted and can\'t be changed.');
        }
    }

    /**
     * The filer's assignment to the report's office at its branch, if they hold or held it.
     */
    private function officerIdFor(int $memberId, Submission $submission): ?int
    {
        $row = $this->fetchTable('Officers.Officers')->find()
            ->select(['Officers.id'])
            ->where([
                'Officers.member_id' => $memberId,
                'Officers.office_id' => $submission->office_id,
                'Officers.branch_id' => $submission->branch_id,
            ])
            ->orderBy(['Officers.start_on' => 'DESC'])
            ->enableHydration(false)
            ->first();

        return $row === null ? null : (int)$row['id'];
    }

    /**
     * Add the next revision.
     */
    private function revise(
        Submission $submission,
        string $action,
        int $actorId,
        ?string $comment,
        bool $withAnswers,
    ): void {
        $revisions = $this->fetchTable('Reports.SubmissionRevisions');
        $last = $revisions->find()
            ->where(['submission_id' => $submission->id])
            ->select(['revision' => $revisions->find()->func()->max('revision')])
            ->enableHydration(false)
            ->first();
        $revision = $revisions->newEmptyEntity();
        $revision->patch([
            'submission_id' => $submission->id,
            'revision' => (int)($last['revision'] ?? 0) + 1,
            'action' => $action,
            'answers' => $withAnswers ? $submission->answers : null,
            'comment' => $comment,
            'actor_member_id' => $actorId,
        ], ['guard' => false]);
        $revisions->saveOrFail($revision);
    }
}
