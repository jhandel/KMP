<?php
declare(strict_types=1);

namespace Reports\Services;

use App\KMP\KmpIdentityInterface;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Cake\ORM\Locator\LocatorAwareTrait;
use DateTimeZone;
use InvalidArgumentException;
use Reports\Model\Entity\Form;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Submission;
use Throwable;

/**
 * The only writer of submissions: drafts, submit, return, resubmit and review (design section 4).
 * One submission exists per obligation; a returned report is resubmitted, not replaced, and every
 * submit, return, resubmit and review adds a revision.
 *
 * A catalog report (design section 12) has no obligation. Its filer owns the draft from the start, the
 * branch it is about follows its anchor, and its owning office is worked out when it is submitted. Its period
 * is its gathering's dates, or the day it was filed.
 */
final class SubmissionService
{
    use LocatorAwareTrait;

    private AnswerValidator $validator;

    private ?DataBlockSnapshot $snapshot;

    private ?ReportTodos $todos;

    private ?ReportNotifier $notifier;

    private ReportRouting $routing;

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
        $this->routing = new ReportRouting();
    }

    /**
     * Start a catalog report as a draft belonging to its filer.
     *
     * @param array{gathering_id?: int|null, anchor_branch_id?: int|null, seat?: array{office_id: int, branch_id: int}|null} $anchor
     *   What the filer chose before starting: a gathering, a branch, or one of their offices.
     */
    public function startCatalog(Form $form, KmpIdentityInterface $user, array $anchor = []): Submission
    {
        if ($form->current_version_id === null) {
            throw new InvalidArgumentException('The form has no published version.');
        }
        $seat = $anchor['seat'] ?? null;
        $table = $this->fetchTable('Reports.Submissions');
        $submission = $table->newEmptyEntity();
        $submission->patch([
            'form_id' => $form->id,
            'form_version_id' => $form->current_version_id,
            'obligation_id' => null,
            'office_id' => $seat['office_id'] ?? null,
            'branch_id' => $seat['branch_id'] ?? null,
            'anchor_branch_id' => $seat['branch_id'] ?? $anchor['anchor_branch_id'] ?? null,
            'gathering_id' => $anchor['gathering_id'] ?? null,
            'submitted_by_member_id' => (int)$user->getIdentifier(),
            'status' => Submission::STATUS_DRAFT,
            'answers' => [],
        ], ['guard' => false]);
        $this->applyAnchor($form, $submission, []);
        $table->saveOrFail($submission);

        return $submission;
    }

    /**
     * A catalog draft moved to the form's newest published version; answers carry over by key.
     */
    public function refreshCatalogDraft(Submission $submission): Submission
    {
        if ($submission->status !== Submission::STATUS_DRAFT || !$submission->isCatalog()) {
            return $submission;
        }
        $form = $this->fetchTable('Reports.Forms')->get($submission->form_id);
        if ($form->current_version_id !== null && $submission->form_version_id !== $form->current_version_id) {
            $submission->form_version_id = $form->current_version_id;
            $submission->unset('form_version');
            $this->fetchTable('Reports.Submissions')->saveOrFail($submission);
        }

        return $submission;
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
                'gathering_id' => $obligation->gathering_id,
                'anchor_branch_id' => $obligation->anchor_branch_id,
                'status' => Submission::STATUS_DRAFT,
                'answers' => $this->gatheringAnswers($form->current_version_id, $obligation->gathering_id),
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
     * Gathering questions answered with the gathering a report after a gathering is about, so the filer doesn't
     * pick it again. Empty for other reports.
     *
     * @return array<string, string>
     */
    private function gatheringAnswers(int $versionId, ?int $gatheringId): array
    {
        if ($gatheringId === null) {
            return [];
        }
        $schema = (array)$this->fetchTable('Reports.FormVersions')->get($versionId)->schema;
        $answers = [];
        foreach (FormSchema::typesByKey($schema) as $key => $type) {
            if ($type === 'gathering') {
                $answers[$key] = (string)$gatheringId;
            }
        }

        return $answers;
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
        if ($submission->isCatalog()) {
            $form = $this->fetchTable('Reports.Forms')->get($submission->form_id);
            $this->applyAnchor($form, $submission, $result['answers']);
        }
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
        if ($submission->isCatalog()) {
            $routeErrors = $this->routeCatalog($submission, $result['answers'], $now);
            if ($routeErrors !== []) {
                $submission->answers = $result['answers'];

                return $routeErrors;
            }
        }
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
                $this->notifier?->submitted($submission, null, $user->getAsMember());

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
                $this->notifier?->returned($submission, null, $user->getAsMember(), $comment);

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
     * Work out where a catalog report belongs before it is submitted: what it is about, the office that owns
     * it, and its period. Returns problems keyed by the question to change; nothing is routed when there are any.
     *
     * @param array<string, mixed> $answers Checked answers.
     * @return array<string, list<string>>
     */
    private function routeCatalog(Submission $submission, array $answers, DateTime $now): array
    {
        $form = $this->fetchTable('Reports.Forms')->get($submission->form_id);
        $this->applyAnchor($form, $submission, $answers);
        $anchor = (array)($form->anchor ?? []);
        $route = (array)($form->route_to ?? []);
        $anchorField = (string)(!empty($anchor['field']) ? $anchor['field'] : ($anchor['branch_field'] ?? ''));
        if ($submission->anchor_branch_id === null) {
            return [$anchorField !== '' ? $anchorField : '_report' => [
                __('Say which gathering or branch the report is about, so it can be sent to the right office.'),
            ]];
        }
        $seat = ($anchor['type'] ?? null) === 'office' && $submission->office_id !== null
            ? ['office_id' => (int)$submission->office_id, 'branch_id' => (int)$submission->branch_id]
            : null;
        $owner = $this->routing->owner($form, (int)$submission->anchor_branch_id, $answers, $seat);
        if ($owner === null) {
            $field = in_array($route['by'] ?? null, ['answer', 'picked_office'], true)
                ? (string)($route['field'] ?? '') : '';

            return [$field !== '' ? $field : '_report' => [
                __('This report can\'t be sent: no office receives it for these answers. Check the answer, or '
                    . 'ask the officer who runs this form.'),
            ]];
        }
        $submission->patch([
            'office_id' => $owner['office_id'],
            'branch_id' => $owner['branch_id'],
        ], ['guard' => false]);
        if ($submission->gathering_id === null) {
            $today = (new ReportPeriods())->localDate($now);
            $submission->patch(['period_start' => $today, 'period_end' => $today], ['guard' => false]);
        }

        return [];
    }

    /**
     * Set what a catalog report is about from its anchor: the gathering, the branch, and the gathering's dates
     * as its period.
     *
     * @param array<string, mixed> $answers Answers so far.
     */
    private function applyAnchor(Form $form, Submission $submission, array $answers): void
    {
        $anchor = (array)($form->anchor ?? []);
        if (($anchor['type'] ?? null) === 'gathering') {
            $gatheringId = $this->routing->gatheringId($form, $submission, $answers);
            $submission->set('gathering_id', $gatheringId);
            $period = $gatheringId === null ? null : $this->gatheringPeriod($gatheringId);
            $submission->patch([
                'period_start' => $period[0] ?? null,
                'period_end' => $period[1] ?? null,
            ], ['guard' => false]);
        }
        $submission->set('anchor_branch_id', $this->routing->anchorBranchId($form, $submission, $answers));
    }

    /**
     * A gathering's first and last days, in its own time zone.
     *
     * @return array{0: \Cake\I18n\Date, 1: \Cake\I18n\Date}|null
     */
    private function gatheringPeriod(int $gatheringId): ?array
    {
        $gathering = $this->fetchTable('Gatherings')->find()
            ->select(['start_date', 'end_date', 'timezone'])
            ->where(['id' => $gatheringId])
            ->first();
        if ($gathering === null || $gathering->start_date === null) {
            return null;
        }
        $zone = (new ReportPeriods())->timezone();
        $named = (string)$gathering->timezone;
        if ($named !== '' && in_array($named, DateTimeZone::listIdentifiers(), true)) {
            $zone = new DateTimeZone($named);
        }
        $start = new Date($gathering->start_date->setTimezone($zone)->format('Y-m-d'));
        $end = $gathering->end_date !== null
            ? new Date($gathering->end_date->setTimezone($zone)->format('Y-m-d'))
            : $start;

        return [$start, $end < $start ? $start : $end];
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
