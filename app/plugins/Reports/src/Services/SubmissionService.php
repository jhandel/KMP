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
use Reports\Model\Table\ObligationsTable;
use Reports\Model\Table\SubmissionsTable;
use Throwable;

/**
 * The only writer of submissions: drafts, submit, return, resubmit and review (design section 4).
 * One submission exists per obligation; a returned report is resubmitted, not replaced, and every
 * submit, return, resubmit and review adds a revision.
 *
 * Every change runs with the report's obligation and its own row locked and read again (`locked`), so two
 * requests about the same report take turns and the second sees what the first saved. A request the saved
 * report no longer allows gets a `SubmissionConflictException` and saves nothing: a report already
 * submitted, an obligation excused, cancelled or not open yet, a report whose contents were removed, or a
 * save made from a page older than the saved answers (`stateToken`).
 *
 * Data removed by retention stays removed (`RetentionService::removed`): a removed section is never asked,
 * stored, snapshotted or put in a revision again, and a report removed whole can't be changed at all.
 * Sensitive answers the member filing can't see (`maySeeSensitive`) are kept as they are.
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

    private RetentionService $retention;

    private ReportSharing $sharing;

    private ?FilingRules $rules = null;

    /**
     * Problems of single table cells found by the last save or submit: field key, row, column key, messages.
     *
     * @var array<string, array<int, array<string, list<string>>>>
     */
    private array $cellErrors = [];

    /**
     * Fingerprints of the reports this service locked or saved, by report id.
     *
     * @var array<int, string>
     */
    private array $tokens = [];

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
        $this->retention = new RetentionService();
        $this->sharing = new ReportSharing();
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
     * A catalog draft moved to the form's newest published version; answers carry over by key. A report
     * submitted in the meantime keeps its version.
     */
    public function refreshCatalogDraft(Submission $submission): Submission
    {
        if ($submission->status !== Submission::STATUS_DRAFT || !$submission->isCatalog()) {
            return $submission;
        }
        $form = $this->fetchTable('Reports.Forms')->get($submission->form_id);
        if ($form->current_version_id !== null && $submission->form_version_id !== $form->current_version_id) {
            $this->moveDraftToVersion($submission, (int)$form->current_version_id);
        }

        return $submission;
    }

    /**
     * Move a catalog draft to another of its filer's offices, when they no longer hold the one it was started
     * as (the office and branch of an office-anchored report).
     *
     * @param array{office_id: int, branch_id: int} $seat The office and branch to file as.
     * @throws \Reports\Services\SubmissionConflictException When the report is no longer a catalog draft.
     */
    public function changeSeat(Submission $submission, array $seat, string $token): void
    {
        $this->locked($submission, function () use ($submission, $seat, $token): void {
            $this->assertWritable($submission, null, $token, DateTime::now());
            if ($submission->status !== Submission::STATUS_DRAFT || !$submission->isCatalog()) {
                throw new SubmissionConflictException(
                    __('This report was already submitted, so the office it was filed as can\'t change.'),
                );
            }
            $submission->patch([
                'office_id' => (int)$seat['office_id'],
                'branch_id' => (int)$seat['branch_id'],
                'anchor_branch_id' => (int)$seat['branch_id'],
            ], ['guard' => false]);
            $this->submissions()->saveOrFail($submission);
        });
    }

    /**
     * The obligation's submission, created as an empty draft against the form's current version when
     * there is none. A draft moves to the newest published version; answers carry over by key. The
     * obligation's row is locked while this runs, so two people opening the report together get one draft.
     */
    public function forObligation(Obligation $obligation): Submission
    {
        $table = $this->submissions();
        $form = $this->fetchTable('Reports.Forms')->get($obligation->form_id);
        if ($form->current_version_id === null) {
            throw new InvalidArgumentException('The form has no published version.');
        }

        return $table->getConnection()->transactional(function () use ($table, $obligation, $form): Submission {
            $obligation = $this->obligations()->lock((int)$obligation->id) ?? $obligation;
            /** @var \Reports\Model\Entity\Submission|null $submission */
            $submission = $table->find()
                ->where(['Submissions.obligation_id' => $obligation->id])
                ->orderBy(['Submissions.id' => 'ASC'])
                ->first();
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
                $this->moveDraftToVersion($submission, (int)$form->current_version_id);
            }

            return $submission;
        });
    }

    /**
     * Point a draft at another version, unless it stopped being a draft since it was read.
     */
    private function moveDraftToVersion(Submission $submission, int $versionId): void
    {
        $moved = $this->submissions()->updateAll(
            ['form_version_id' => $versionId],
            ['id' => $submission->id, 'status' => Submission::STATUS_DRAFT],
        );
        if ($moved > 0) {
            $submission->set('form_version_id', $versionId);
            $submission->setDirty('form_version_id', false);
            $submission->unset('form_version');
        }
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
     * @param \App\KMP\KmpIdentityInterface|null $user The member saving; sensitive answers they can't see are kept
     *   as they are. Null only for work done by the system.
     * @param string|null $token The `stateToken` of the report the answers were typed against, when known.
     * @param list<int>|null $tell Members to tell when it is submitted (`ReportSharing::resolve`); null leaves
     *   the saved list as it is.
     * @return array<string, list<string>> Problems by field key.
     * @throws \Reports\Services\SubmissionConflictException When the saved report no longer allows it.
     */
    public function saveDraft(
        Submission $submission,
        array $posted,
        ?KmpIdentityInterface $user = null,
        ?string $token = null,
        ?DateTime $now = null,
        ?array $tell = null,
    ): array {
        $now ??= DateTime::now();

        return $this->locked($submission, function (?Obligation $obligation) use (
            $submission,
            $posted,
            $user,
            $token,
            $now,
            $tell,
        ): array {
            $this->assertWritable($submission, $obligation, $token, $now);
            if ($tell !== null) {
                $this->sharing->replace($submission, $tell, (int)($user?->getIdentifier() ?? 0));
            }
            $result = $this->check($submission, $posted, false, $user);
            $submission->answers = $result['answers'];
            if ($submission->isCatalog()) {
                $form = $this->fetchTable('Reports.Forms')->get($submission->form_id);
                $this->applyAnchor($form, $submission, $result['answers']);
            }
            $this->submissions()->saveOrFail($submission);
            $this->tokens[(int)$submission->id] = $this->fingerprint(
                $this->submissions()->get((int)$submission->id),
            );

            return $result['errors'];
        });
    }

    /**
     * Submit, or resubmit after a return. Nothing is saved when an answer is missing or invalid.
     *
     * @param array<string, mixed> $posted Posted answers.
     * @param string $capacity The capacity the member files in.
     * @param string|null $token The `stateToken` of the report the answers were typed against, when known.
     * @param list<int>|null $tell Members to tell (`ReportSharing::resolve`); null leaves the saved list as
     *   it is. Saved only when the report is submitted.
     * @return array<string, list<string>> Problems by field key; empty when submitted.
     * @throws \Reports\Services\SubmissionConflictException When the saved report no longer allows it.
     */
    public function submit(
        Submission $submission,
        array $posted,
        KmpIdentityInterface $user,
        string $capacity,
        ?DateTime $now = null,
        ?string $token = null,
        ?array $tell = null,
    ): array {
        $now ??= DateTime::now();
        $memberId = (int)$user->getIdentifier();
        $errors = $this->locked($submission, function (?Obligation $obligation) use (
            $submission,
            $posted,
            $user,
            $memberId,
            $capacity,
            $now,
            $token,
            $tell,
        ): array {
            $this->assertWritable($submission, $obligation, $token, $now);
            $result = $this->check($submission, $posted, true, $user);
            if ($result['errors'] !== []) {
                $submission->answers = $result['answers'];

                return $result['errors'];
            }
            if ($submission->isCatalog()) {
                $routeErrors = $this->seatErrors($submission, $user, $now)
                    ?: $this->routeCatalog($submission, $result['answers'], $now);
                if ($routeErrors !== []) {
                    $submission->answers = $result['answers'];

                    return $routeErrors;
                }
            }
            $resubmitting = $submission->status === Submission::STATUS_RETURNED;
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
            $this->submissions()->saveOrFail($submission);
            if ($tell !== null) {
                $this->sharing->replace($submission, $tell, $memberId);
            }
            $this->snapshot?->save($submission, $user);
            $this->revise($submission, $resubmitting ? 'resubmitted' : 'submitted', $memberId, null, true);
            if ($obligation !== null) {
                $this->obligations()->updateAll(
                    ['status' => Obligation::STATUS_SUBMITTED, 'submission_id' => $submission->id],
                    ['id' => $obligation->id],
                );
            }

            return [];
        });
        if ($errors !== []) {
            return $errors;
        }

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
     *
     * @throws \InvalidArgumentException When there is no comment.
     * @throws \Reports\Services\SubmissionConflictException When the report is no longer waiting for review.
     */
    public function returnToFiler(Submission $submission, KmpIdentityInterface $user, string $comment): void
    {
        $comment = trim($comment);
        if ($comment === '') {
            throw new InvalidArgumentException('Say what needs changing.');
        }
        $this->locked($submission, function (?Obligation $obligation) use ($submission, $user, $comment): void {
            $this->assertAwaitingReview($submission);
            $submission->patch([
                'status' => Submission::STATUS_RETURNED,
                'reviewed_by_member_id' => null,
                'reviewed_at' => null,
            ], ['guard' => false]);
            $this->submissions()->saveOrFail($submission);
            $this->revise($submission, 'returned', (int)$user->getIdentifier(), $comment, false);
            if ($obligation !== null) {
                $this->obligations()->updateAll(
                    ['status' => Obligation::STATUS_OPEN],
                    ['id' => $obligation->id, 'status' => Obligation::STATUS_SUBMITTED],
                );
            }
        });

        $this->afterCommit('returned', function () use ($submission, $user): void {
            if ($submission->obligation_id === null) {
                $this->notifier?->returned($submission, null, $user->getAsMember());

                return;
            }
            $this->todos?->reopen((int)$submission->obligation_id, (int)$user->getIdentifier());
            $this->notifier?->returned($submission, $this->obligationOf($submission), $user->getAsMember());
        });
    }

    /**
     * Take a submitted report back so it can be changed and sent again, for someone who files it (Reopen on
     * its to-do). It then reads as returned: its obligation is open again and the people it was sent to
     * can't read it until it is resubmitted. Nobody is emailed and no to-do is touched: the caller is the
     * to-do being reopened.
     *
     * @throws \Reports\Services\SubmissionConflictException When the report is not submitted any more, or
     *   its contents were removed.
     */
    public function takeBack(Submission $submission, int $actorId): void
    {
        $this->locked($submission, function (?Obligation $obligation) use ($submission, $actorId): void {
            if ($submission->status !== Submission::STATUS_SUBMITTED) {
                throw new SubmissionConflictException(
                    __('This report is not submitted any more, so there is nothing to reopen.'),
                );
            }
            if ($this->retention->removed((int)$submission->id)['whole']) {
                throw new SubmissionConflictException(
                    __('This report\'s contents were removed, so it can\'t be reopened.'),
                );
            }
            $submission->patch([
                'status' => Submission::STATUS_RETURNED,
                'reviewed_by_member_id' => null,
                'reviewed_at' => null,
            ], ['guard' => false]);
            $this->submissions()->saveOrFail($submission);
            $this->revise($submission, 'reopened', $actorId, null, false);
            if ($obligation !== null) {
                $this->obligations()->updateAll(
                    ['status' => Obligation::STATUS_OPEN],
                    ['id' => $obligation->id, 'status' => Obligation::STATUS_SUBMITTED],
                );
            }
        });
    }

    /**
     * Acknowledge a submitted report. Not an approval step.
     *
     * @throws \Reports\Services\SubmissionConflictException When the report is no longer waiting for review,
     *   or someone already marked it reviewed.
     */
    public function markReviewed(Submission $submission, KmpIdentityInterface $user, ?DateTime $now = null): void
    {
        $this->locked($submission, function () use ($submission, $user, $now): void {
            $this->assertAwaitingReview($submission);
            if ($submission->reviewed_at !== null) {
                throw new SubmissionConflictException(__('This report was already marked reviewed.'));
            }
            $submission->patch([
                'reviewed_by_member_id' => (int)$user->getIdentifier(),
                'reviewed_at' => $now ?? DateTime::now(),
            ], ['guard' => false]);
            $this->submissions()->saveOrFail($submission);
            $this->revise($submission, 'reviewed', (int)$user->getIdentifier(), null, false);
        });
    }

    /**
     * Tell one more member about a submitted report: they are emailed that it was filed and can read it.
     *
     * @return string `ReportSharing::ADDED`, `ALREADY` or `FULL`.
     * @throws \Reports\Services\SubmissionConflictException When the report is not submitted any more.
     */
    public function share(Submission $submission, int $memberId, KmpIdentityInterface $user): string
    {
        $outcome = $this->locked($submission, function () use ($submission, $memberId, $user): string {
            $this->assertShareable($submission);

            return $this->sharing->add($submission, $memberId, (int)$user->getIdentifier());
        });
        if ($outcome === ReportSharing::ADDED) {
            $this->afterCommit('shared', function () use ($submission, $memberId): void {
                $this->notifier?->shared(
                    $submission,
                    $submission->obligation_id === null ? null : $this->obligationOf($submission),
                    $memberId,
                );
            });
        }

        return $outcome;
    }

    /**
     * Stop sharing a report with a member someone chose to tell.
     *
     * @return bool Whether they were on the list.
     */
    public function unshare(Submission $submission, int $memberId): bool
    {
        return $this->locked($submission, fn(): bool => $this->sharing->remove($submission, $memberId));
    }

    /**
     * The schema of the submission's version.
     *
     * @return array<string, mixed>
     */
    public function schemaOf(Submission $submission): array
    {
        $version = $submission->form_version;
        if ($version === null || (int)$version->id !== (int)$submission->form_version_id) {
            $version = $this->fetchTable('Reports.FormVersions')->get($submission->form_version_id);
        }

        return (array)$version->schema;
    }

    /**
     * A fingerprint of the saved answers, recipients and filing context. The filing page posts it back
     * with the answers, and a save or submit typed against an older report is refused instead of silently
     * replacing what someone else saved.
     */
    public function stateToken(Submission $submission): string
    {
        return $this->tokens[(int)$submission->id] ?? $this->fingerprint($submission);
    }

    /**
     * Whether the member may see and change the report's sensitive answers while filing. Until a report is
     * first submitted its draft is shared by the people who can file it; after that the report page's rule
     * applies (`SubmissionPolicy::canViewSensitive`).
     */
    public function maySeeSensitive(KmpIdentityInterface $user, Submission $submission): bool
    {
        return $submission->submitted_at === null || $user->checkCan('viewSensitive', $submission);
    }

    /**
     * Keys of the sensitive questions whose saved answers the member filing can't see. The filing page shows
     * them as saved and withheld, and saving keeps them.
     *
     * @return list<string>
     */
    public function withheldKeys(Submission $submission, KmpIdentityInterface $user): array
    {
        if ($this->maySeeSensitive($user, $submission)) {
            return [];
        }
        $sensitive = (new SubmissionAnswers())->sensitiveKeys($this->schemaOf($submission));

        return array_values(array_intersect($sensitive, array_keys((array)$submission->answers)));
    }

    /**
     * Keys of the questions the member filing can't change because whether they are asked depends on an
     * answer withheld from them, directly or through another such question. The browser can't apply their
     * show rules without the withheld answer, so the filing page shows no input for them and saving keeps
     * what is stored.
     *
     * @param list<string> $withheld Keys from `withheldKeys()`.
     * @return list<string>
     */
    public function dependentKeys(Submission $submission, array $withheld): array
    {
        if ($withheld === []) {
            return [];
        }
        $sections = array_values(array_filter((array)($this->schemaOf($submission)['sections'] ?? []), 'is_array'));
        $locked = array_fill_keys($withheld, true);
        $dependent = [];
        do {
            $grew = false;
            foreach ($sections as $section) {
                $sectionKeys = self::ruleKeys($section['show_if'] ?? null);
                foreach (array_values(array_filter((array)($section['fields'] ?? []), 'is_array')) as $field) {
                    $key = (string)($field['key'] ?? '');
                    $type = (string)($field['type'] ?? '');
                    if ($key === '' || isset($locked[$key]) || !FormSchema::isInput($type) || $type === 'data_block') {
                        continue;
                    }
                    $needs = array_merge($sectionKeys, self::ruleKeys($field['show_if'] ?? null));
                    if (array_intersect_key(array_flip($needs), $locked) !== []) {
                        $locked[$key] = true;
                        $dependent[] = $key;
                        $grew = true;
                    }
                }
            }
        } while ($grew);

        return $dependent;
    }

    /**
     * Keys of the questions a show rule reads.
     *
     * @return list<string>
     */
    private static function ruleKeys(mixed $rule): array
    {
        if (!is_array($rule)) {
            return [];
        }
        $keys = isset($rule['field']) ? [(string)$rule['field']] : [];
        foreach (['all', 'any'] as $group) {
            foreach ((array)($rule[$group] ?? []) as $member) {
                $keys = array_merge($keys, self::ruleKeys($member));
            }
        }

        return $keys;
    }

    /**
     * Keys of the sections whose data was removed from the report. The filing page leaves them out.
     *
     * @return list<string>
     */
    public function removedSections(Submission $submission): array
    {
        return $this->retention->removed((int)$submission->id)['sections'];
    }

    /**
     * Posted answers as a save would store them, without saving: removed sections left out, and sensitive
     * answers the member can't see taken from the saved report.
     *
     * @param array<string, mixed> $posted Posted answers.
     * @return array<string, mixed>
     */
    public function answersFor(Submission $submission, array $posted, KmpIdentityInterface $user): array
    {
        return $this->check($submission, $posted, false, $user)['answers'];
    }

    /**
     * Problems of single table cells found by the last save or submit, so the form can mark the cell:
     * field key, then row (as shown again), then column key.
     *
     * @return array<string, array<int, array<string, list<string>>>>
     */
    public function cellErrors(): array
    {
        return $this->cellErrors;
    }

    /**
     * Run a change to one report with its obligation's row and its own row locked and read again. The
     * entity passed in is brought up to date with the saved row before the work runs, so the work checks
     * and changes what is saved now, not what the request read earlier.
     *
     * @param callable(\Reports\Model\Entity\Obligation|null): mixed $work Gets the locked obligation.
     * @throws \Reports\Services\SubmissionConflictException When the report no longer exists.
     */
    private function locked(Submission $submission, callable $work): mixed
    {
        $table = $this->submissions();

        return $table->getConnection()->transactional(function () use ($table, $submission, $work): mixed {
            $obligation = $submission->obligation_id === null
                ? null
                : $this->obligations()->lock((int)$submission->obligation_id);
            $saved = $table->lock((int)$submission->id);
            if ($saved === null) {
                throw new SubmissionConflictException(__('This report no longer exists.'));
            }
            foreach ($table->getSchema()->columns() as $column) {
                $submission->set($column, $saved->get($column));
            }
            $submission->clean();
            $this->tokens[(int)$submission->id] = $this->fingerprint($saved);

            return $work($obligation);
        });
    }

    /**
     * Refuse a save or submit the saved report no longer allows.
     */
    private function assertWritable(
        Submission $submission,
        ?Obligation $obligation,
        ?string $token,
        DateTime $now,
    ): void {
        if ($this->retention->removed((int)$submission->id)['whole']) {
            throw new SubmissionConflictException(
                __('This report\'s contents were removed, so it can\'t be changed or sent again.'),
            );
        }
        if (!$submission->isEditable()) {
            throw new SubmissionConflictException(
                __('This report was already submitted, so your changes were not saved.'),
            );
        }
        if ($obligation !== null && !$obligation->acceptsFiling()) {
            throw new SubmissionConflictException(match ($obligation->status) {
                Obligation::STATUS_EXCUSED => __('This report was excused, so nothing was saved.'),
                Obligation::STATUS_CANCELLED => __('This report is no longer expected, so nothing was saved.'),
                default => __('This report is closed, so nothing was saved.'),
            }, SubmissionConflictException::CLOSED);
        }
        if ($obligation !== null && !$obligation->hasOpened($now)) {
            throw new SubmissionConflictException(__(
                'This report can\'t be filed until {0}.',
                (new ReportPeriods())->localDate($obligation->opens_at)->format('j M Y'),
            ), SubmissionConflictException::CLOSED);
        }
        if ($token !== null && !hash_equals($this->stateToken($submission), $token)) {
            throw new SubmissionConflictException(
                __('Someone else changed this report after you opened it, so your changes were not saved.'),
                SubmissionConflictException::CHANGED,
            );
        }
    }

    /**
     * Refuse a return or review of a report that is no longer submitted, or whose contents were removed.
     */
    private function assertAwaitingReview(Submission $submission): void
    {
        if ($submission->status !== Submission::STATUS_SUBMITTED) {
            throw new SubmissionConflictException(
                __('This report is no longer waiting for review: it was returned or changed in the meantime.'),
            );
        }
        if ($this->retention->removed((int)$submission->id)['whole']) {
            throw new SubmissionConflictException(
                __('This report\'s contents were removed, so it can\'t be returned or reviewed.'),
            );
        }
    }

    /**
     * Refuse to tell another member about a report that is not submitted, or whose contents were removed.
     */
    private function assertShareable(Submission $submission): void
    {
        if ($submission->status !== Submission::STATUS_SUBMITTED) {
            throw new SubmissionConflictException(
                __('This report is not submitted any more, so nobody new was told about it.'),
            );
        }
        if ($this->retention->removed((int)$submission->id)['whole']) {
            throw new SubmissionConflictException(
                __('This report\'s contents were removed, so there is nothing to share.'),
            );
        }
    }

    /**
     * Check posted answers against the saved report: removed sections are left out, and sensitive answers the
     * member can't see are kept.
     *
     * @param array<string, mixed> $posted Posted answers.
     * @return array{answers: array<string, mixed>, errors: array<string, list<string>>,
     *     cells: array<string, array<int, array<string, list<string>>>>}
     */
    private function check(Submission $submission, array $posted, bool $submitting, ?KmpIdentityInterface $user): array
    {
        $schema = $this->schemaOf($submission);
        $kept = [];
        if ($user !== null) {
            // Answers withheld from this filer, and the questions that depend on them, stay as stored.
            $stored = (array)$submission->answers;
            $withheld = $this->withheldKeys($submission, $user);
            foreach (array_merge($withheld, $this->dependentKeys($submission, $withheld)) as $key) {
                $kept[$key] = $stored[$key] ?? null;
            }
        }
        $result = $this->validator->check($schema, $posted, $submitting, [
            'removed_sections' => $this->retention->removed((int)$submission->id)['sections'],
            'kept' => $kept,
            'branch_id' => $submission->anchor_branch_id ?? $submission->branch_id,
        ]);
        $this->cellErrors = $result['cells'];

        return $result;
    }

    /**
     * A catalog draft filed as one of the filer's offices needs them to hold that office at that branch
     * still. A returned report keeps the capacity it was filed in.
     *
     * @return array<string, list<string>> A problem for the whole report, or nothing.
     */
    private function seatErrors(Submission $submission, KmpIdentityInterface $user, DateTime $now): array
    {
        if ($submission->status !== Submission::STATUS_DRAFT || $submission->office_id === null) {
            return [];
        }
        $form = $this->fetchTable('Reports.Forms')->get($submission->form_id);
        $anchor = (array)($form->anchor ?? []);
        if (($anchor['type'] ?? null) !== 'office') {
            return [];
        }
        $seat = ['office_id' => (int)$submission->office_id, 'branch_id' => (int)$submission->branch_id];
        if (($this->rules ??= new FilingRules())->seatCapacity($user, $form, $seat, $now) !== null) {
            return [];
        }

        return ['_report' => [
            __('You no longer hold the office this report was started as. Choose the office you are filing '
                . 'as, then submit it.'),
        ]];
    }

    /**
     * The report as a fingerprint of what is saved.
     */
    private function fingerprint(Submission $submission): string
    {
        return StateToken::of(
            (int)$submission->id,
            (string)$submission->status,
            (int)$submission->form_version_id,
            $submission->office_id,
            $submission->branch_id,
            $submission->anchor_branch_id,
            $submission->gathering_id,
            $submission->period_start?->toDateString(),
            $submission->period_end?->toDateString(),
            $this->sharing->memberIds((int)$submission->id),
            (array)$submission->answers,
        );
    }

    /**
     * The submissions table.
     */
    private function submissions(): SubmissionsTable
    {
        $table = $this->fetchTable('Reports.Submissions');
        assert($table instanceof SubmissionsTable);

        return $table;
    }

    /**
     * The obligations table.
     */
    private function obligations(): ObligationsTable
    {
        $table = $this->fetchTable('Reports.Obligations');
        assert($table instanceof ObligationsTable);

        return $table;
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
