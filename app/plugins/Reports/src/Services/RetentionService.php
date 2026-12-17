<?php
declare(strict_types=1);

namespace Reports\Services;

use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\ORM\Query\SelectQuery;
use Reports\Model\Entity\Form;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Submission;
use Reports\Model\Table\ObligationsTable;
use Reports\Model\Table\SubmissionsTable;

/**
 * Retention of submitted report data (design section 11). A form keeps its reports for a number of months
 * from submission, and any section can have a shorter period. When a period ends the data is removed and
 * the removal recorded in `reports_submission_removals`; a bare record of the report always stays, so
 * compliance history still shows it was filed. Nothing is removed until a form has a period.
 *
 * One case is an exception: a report removed whole while it is returned to its filer can never be sent again,
 * so its obligation would stay overdue for good. It moves to `Obligation::STATUS_REPORT_REMOVED` instead and
 * its to-do is cancelled (`returnedReportRemoved()` is the test for it).
 *
 * Retention is stored on the form as `{"report": months|null, "sections": {"<section key>": months}}`.
 */
final class RetentionService
{
    use LocatorAwareTrait;

    public const REASON_RETENTION = 'retention';
    public const REASON_MANUAL = 'manual';

    /** Longest period a form can set, in months (100 years). */
    public const MAX_MONTHS = 1200;

    /**
     * A retention policy from posted text: whole-report months and months per section. Empty means "keep".
     *
     * @param array<string, mixed> $data Posted `report` and `sections` (section key => months).
     * @param array<string, string> $sections Section key => title of the sections that can have a period.
     * @return array{0: array{report: int|null, sections: array<string, int>}|null, 1: array<string, string>}
     *   The policy (null when nothing is set) and errors by input name.
     */
    public static function fromInput(array $data, array $sections): array
    {
        $errors = [];
        $months = function (mixed $value, string $name) use (&$errors): ?int {
            $text = trim((string)$value);
            if ($text === '') {
                return null;
            }
            if (!ctype_digit($text) || (int)$text < 1 || (int)$text > self::MAX_MONTHS) {
                $errors[$name] = __(
                    'Enter a whole number of months from 1 to {0}, or leave it empty.',
                    self::MAX_MONTHS,
                );

                return null;
            }

            return (int)$text;
        };
        $report = $months($data['report'] ?? null, 'report');
        $bySection = [];
        foreach ((array)($data['sections'] ?? []) as $key => $value) {
            if (!is_string($key) || !isset($sections[$key])) {
                continue;
            }
            $value = $months($value, "sections.$key");
            if ($value === null) {
                continue;
            }
            if ($report !== null && $value >= $report) {
                $errors["sections.$key"] = __('A section\'s period must be shorter than the whole report\'s.');
                continue;
            }
            $bySection[$key] = $value;
        }
        ksort($bySection);
        $policy = $report === null && $bySection === [] ? null : ['report' => $report, 'sections' => $bySection];

        return [$policy, $errors];
    }

    /**
     * How many reports of a form would lose data now under a policy: the whole report, each section, and
     * the number of distinct reports in all.
     *
     * @param array{report?: int|null, sections?: array<string, int>}|null $policy Retention policy.
     * @return array{report: int, sections: array<string, int>, total: int}
     */
    public function affected(Form $form, ?array $policy, ?DateTime $now = null): array
    {
        $now ??= DateTime::now();
        $result = ['report' => 0, 'sections' => [], 'total' => 0];
        if ($policy === null) {
            return $result;
        }
        $ids = [];
        if (!empty($policy['report'])) {
            $whole = $this->dueForReport((int)$form->id, (int)$policy['report'], $now)
                ->select(['Submissions.id'])->all()->extract('id')->toList();
            $result['report'] = count($whole);
            $ids = array_fill_keys($whole, true);
        }
        foreach ((array)($policy['sections'] ?? []) as $key => $months) {
            $due = $this->dueForSection((int)$form->id, (string)$key, (int)$months, $now)
                ->select(['Submissions.id'])->all()->extract('id')->toList();
            $result['sections'][$key] = count($due);
            $ids += array_fill_keys($due, true);
        }
        $result['total'] = count($ids);

        return $result;
    }

    /**
     * Apply every form's policy. Run by the hourly generator; a removal already made is never repeated.
     *
     * @return int Number of removals made.
     */
    public function applyDue(?DateTime $now = null): int
    {
        $now ??= DateTime::now();
        $removed = 0;
        $forms = $this->fetchTable('Reports.Forms')->find()
            ->select(['id', 'retention'])
            ->where(['Forms.retention IS NOT' => null])
            ->all();
        foreach ($forms as $form) {
            $policy = (array)$form->retention;
            if (!empty($policy['report'])) {
                foreach ($this->dueForReport((int)$form->id, (int)$policy['report'], $now)->all() as $submission) {
                    $removed += (int)$this->removeWhole(
                        $submission,
                        self::REASON_RETENTION,
                        now: $now,
                        scheduledMonths: (int)$policy['report'],
                    );
                }
            }
            foreach ((array)($policy['sections'] ?? []) as $key => $months) {
                $due = $this->dueForSection((int)$form->id, (string)$key, (int)$months, $now)->all();
                foreach ($due as $submission) {
                    $removed += (int)$this->removeSection(
                        $submission,
                        (string)$key,
                        self::REASON_RETENTION,
                        null,
                        null,
                        $now,
                        scheduledMonths: (int)$months,
                    );
                }
            }
        }

        return $removed;
    }

    /**
     * Remove one section's answers from a submitted report and its revision history, with the saved values
     * and references of the section's data blocks.
     *
     * Scheduled removals recheck the submission date and policy after locking the report.
     *
     * @return bool False when the report is a draft, has no such section, or it was already removed.
     */
    public function removeSection(
        Submission $submission,
        string $sectionKey,
        string $reason,
        ?int $actorId = null,
        ?string $note = null,
        ?DateTime $now = null,
        ?int $scheduledMonths = null,
    ): bool {
        $submissions = $this->fetchTable('Reports.Submissions');
        assert($submissions instanceof SubmissionsTable);

        return (bool)$submissions->getConnection()->transactional(function () use (
            $submissions,
            $submission,
            $sectionKey,
            $reason,
            $actorId,
            $note,
            $now,
            $scheduledMonths,
        ): bool {
            $fresh = $submissions->lock((int)$submission->id);
            if ($fresh === null || $fresh->submitted_at === null || $this->isRemoved((int)$fresh->id, $sectionKey)) {
                return false;
            }
            if (!$this->stillDue($fresh, $sectionKey, $scheduledMonths, $now)) {
                return false;
            }
            $schema = (array)$this->fetchTable('Reports.FormVersions')->get($fresh->form_version_id)->schema;
            if (!in_array($sectionKey, self::sectionKeys($schema), true)) {
                return false;
            }
            $keys = self::keysIn($schema, [$sectionKey]);
            $drop = array_flip($keys);
            $fresh->patch(['answers' => array_diff_key((array)$fresh->answers, $drop)], ['guard' => false]);
            $submissions->saveOrFail($fresh);
            $revisions = $this->fetchTable('Reports.SubmissionRevisions');
            $withAnswers = $revisions->find()
                ->where(['submission_id' => $fresh->id, 'answers IS NOT' => null])
                ->all();
            foreach ($withAnswers as $revision) {
                $revision->patch(['answers' => array_diff_key((array)$revision->answers, $drop)], ['guard' => false]);
                $revisions->saveOrFail($revision);
            }
            if ($keys !== []) {
                foreach (['Reports.SubmissionReferences', 'Reports.SubmissionValues'] as $table) {
                    $this->fetchTable($table)->deleteAll([
                        'submission_id' => $fresh->id,
                        'field_key IN' => $keys,
                    ]);
                }
            }
            $this->record((int)$fresh->id, $sectionKey, $reason, $actorId, $note, $now);
            $submission->set('answers', $fresh->answers);
            $submission->setDirty('answers', false);

            return true;
        });
    }

    /**
     * Remove everything a submitted report holds except the bare record: answers, revisions, saved values,
     * references and view log. Afterwards the report can't be returned, changed or sent again
     * (`SubmissionService`), so nothing is ever put back.
     *
     * The obligation's row is locked first and then the report's, the order every writer uses. A report that
     * is returned to its filer at that moment leaves an obligation nobody can file for any more: it moves to
     * `Obligation::STATUS_REPORT_REMOVED` and its to-do is cancelled.
     *
     * @return bool False when the report is a draft or was already removed.
     */
    public function removeWhole(
        Submission $submission,
        string $reason,
        ?int $actorId = null,
        ?string $note = null,
        ?DateTime $now = null,
        ?ReportTodos $todos = null,
        ?int $scheduledMonths = null,
    ): bool {
        $submissions = $this->fetchTable('Reports.Submissions');
        assert($submissions instanceof SubmissionsTable);
        $obligations = $this->fetchTable('Reports.Obligations');
        assert($obligations instanceof ObligationsTable);
        $closed = null;

        $removed = (bool)$submissions->getConnection()->transactional(function () use (
            $submissions,
            $obligations,
            $submission,
            $reason,
            $actorId,
            $note,
            $now,
            $scheduledMonths,
            &$closed,
        ): bool {
            $obligation = $submission->obligation_id === null
                ? null
                : $obligations->lock((int)$submission->obligation_id);
            $fresh = $submissions->lock((int)$submission->id);
            if ($fresh === null || $fresh->submitted_at === null || $this->isRemoved((int)$fresh->id, null)) {
                return false;
            }
            if (!$this->stillDue($fresh, null, $scheduledMonths, $now)) {
                return false;
            }
            if (
                $fresh->status === Submission::STATUS_RETURNED
                && $obligation !== null
                && (int)$fresh->obligation_id === (int)$obligation->id
                && $obligation->acceptsFiling()
            ) {
                $obligations->updateAll(
                    ['status' => Obligation::STATUS_REPORT_REMOVED],
                    ['id' => $obligation->id],
                );
                $closed = (int)$obligation->id;
            }
            $fresh->patch(['answers' => []], ['guard' => false]);
            $submissions->saveOrFail($fresh);
            $tables = [
                'Reports.SubmissionRevisions',
                'Reports.SubmissionReferences',
                'Reports.SubmissionValues',
                'Reports.ViewLog',
            ];
            foreach ($tables as $table) {
                $this->fetchTable($table)->deleteAll(['submission_id' => $fresh->id]);
            }
            $this->record((int)$fresh->id, null, $reason, $actorId, $note, $now);
            $submission->set('answers', []);
            $submission->setDirty('answers', false);

            return true;
        });
        if ($closed !== null) {
            ($todos ?? new ReportTodos())->cancel($closed, $actorId ?? 0, __('Report removed.'));
        }

        return $removed;
    }

    /**
     * Whether an obligation's report was returned to its filer and then removed whole, so it can never be
     * sent again. Whoever expects such an obligation again (undoing an excuse, a gathering that is back on)
     * sets `Obligation::STATUS_REPORT_REMOVED` instead of opening it.
     */
    public function returnedReportRemoved(int $obligationId): bool
    {
        return $this->fetchTable('Reports.Submissions')->exists([
            'Submissions.obligation_id' => $obligationId,
            'Submissions.status' => Submission::STATUS_RETURNED,
            'Submissions.id IN' => $this->removedIds(null),
        ]);
    }

    /**
     * Ids of the reports that were removed whole, for leaving them out of lists of reports someone can
     * still work on and for marking them in lists of reports.
     */
    public function wholeRemovedIds(): SelectQuery
    {
        return $this->removedIds(null);
    }

    /**
     * What has been removed from a report. Every writer of answers, revisions and saved block values asks
     * this after locking the report, so a removal is never undone.
     *
     * @return array{whole: bool, sections: list<string>} Whether the whole report was removed, and the keys of
     *     removed sections.
     */
    public function removed(int $submissionId): array
    {
        $found = $this->removedFor([$submissionId])[$submissionId] ?? [];

        return ['whole' => $found === true, 'sections' => $found === true ? [] : $found];
    }

    /**
     * What has been removed from several reports: section keys by report id, or `true` when the whole
     * report was removed. Reports with no removal are left out.
     *
     * @param list<int> $submissionIds
     * @return array<int, list<string>|true>
     */
    public function removedFor(array $submissionIds): array
    {
        if ($submissionIds === []) {
            return [];
        }
        $rows = $this->fetchTable('Reports.SubmissionRemovals')->find()
            ->select(['submission_id', 'section_key'])
            ->where(['submission_id IN' => $submissionIds])
            ->orderBy(['id' => 'ASC'])
            ->enableHydration(false)
            ->all();
        $removed = [];
        foreach ($rows as $row) {
            $id = (int)$row['submission_id'];
            if ($row['section_key'] === null) {
                $removed[$id] = true;
            } elseif (($removed[$id] ?? []) !== true && !in_array($row['section_key'], $removed[$id] ?? [], true)) {
                $removed[$id][] = (string)$row['section_key'];
            }
        }

        return $removed;
    }

    /**
     * Keys of every question and data block in the given sections of a schema.
     *
     * @param array<string, mixed> $schema Version schema.
     * @param list<string> $sectionKeys
     * @return list<string>
     */
    public static function keysIn(array $schema, array $sectionKeys): array
    {
        $keys = [];
        foreach (FormSchema::fields($schema) as $entry) {
            $key = $entry['field']['key'] ?? null;
            if (is_string($key) && in_array($entry['section_key'], $sectionKeys, true)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * Keys of a schema's sections.
     *
     * @param array<string, mixed> $schema Version schema.
     * @return list<string>
     */
    private static function sectionKeys(array $schema): array
    {
        $keys = [];
        foreach ((array)($schema['sections'] ?? []) as $section) {
            if (is_array($section) && is_string($section['key'] ?? null)) {
                $keys[] = $section['key'];
            }
        }

        return $keys;
    }

    /**
     * Removals made from a report, oldest first: whole report under `null`, sections by key.
     *
     * @return array<string, array{removed_at: \Cake\I18n\DateTime, reason: string}>
     *   Keyed by section key, or `''` for the whole report.
     */
    public function removals(int $submissionId): array
    {
        $rows = $this->fetchTable('Reports.SubmissionRemovals')->find()
            ->where(['submission_id' => $submissionId])
            ->orderBy(['removed_at' => 'ASC', 'id' => 'ASC'])
            ->all();
        $out = [];
        foreach ($rows as $row) {
            $out[(string)$row->section_key] ??= ['removed_at' => $row->removed_at, 'reason' => (string)$row->reason];
        }

        return $out;
    }

    /**
     * A scheduled candidate may have been resubmitted, or its policy changed, while waiting for the lock.
     * Explicit removals have no scheduled cutoff.
     */
    private function stillDue(Submission $report, ?string $section, ?int $months, ?DateTime $now): bool
    {
        if ($months === null) {
            return true;
        }
        if ($report->submitted_at > ($now ?? DateTime::now())->subMonths($months)) {
            return false;
        }
        $form = $this->fetchTable('Reports.Forms')->find()
            ->select(['retention'])
            ->where(['id' => $report->form_id])
            ->epilog('FOR SHARE')
            ->firstOrFail();
        $policy = (array)$form->retention;
        $current = $section === null ? ($policy['report'] ?? null) : ($policy['sections'][$section] ?? null);

        return (int)$current === $months;
    }

    /**
     * Submitted reports of a form older than a period whose whole content is still there.
     */
    private function dueForReport(int $formId, int $months, DateTime $now): SelectQuery
    {
        return $this->submittedBefore($formId, $now->subMonths($months))
            ->where(['Submissions.id NOT IN' => $this->removedIds(null)]);
    }

    /**
     * Submitted reports of a form older than a period whose version has the section and still holds it.
     */
    private function dueForSection(int $formId, string $sectionKey, int $months, DateTime $now): SelectQuery
    {
        $contains = (string)json_encode(['sections' => [['key' => $sectionKey]]]);

        return $this->submittedBefore($formId, $now->subMonths($months))
            ->innerJoinWith('FormVersions')
            ->where(['Submissions.id NOT IN' => $this->removedIds(null)])
            ->where(['Submissions.id NOT IN' => $this->removedIds($sectionKey)])
            ->where(['FormVersions.schema @> CAST(:retention_section AS jsonb)'])
            ->bind(':retention_section', $contains, 'string');
    }

    /**
     * Submitted reports of a form submitted on or before a cutoff.
     */
    private function submittedBefore(int $formId, DateTime $cutoff): SelectQuery
    {
        return $this->fetchTable('Reports.Submissions')->find()
            ->where([
                'Submissions.form_id' => $formId,
                'Submissions.submitted_at IS NOT' => null,
                'Submissions.submitted_at <=' => $cutoff,
            ])
            ->orderBy(['Submissions.id' => 'ASC']);
    }

    /**
     * Ids of reports with a removal of a section, or of the whole report when the key is null.
     */
    private function removedIds(?string $sectionKey): SelectQuery
    {
        return $this->fetchTable('Reports.SubmissionRemovals')->find()
            ->select(['submission_id'])
            ->where($sectionKey === null ? ['section_key IS' => null] : ['section_key' => $sectionKey]);
    }

    /**
     * Whether a section (or, with null, the whole report) was already removed.
     */
    private function isRemoved(int $submissionId, ?string $sectionKey): bool
    {
        $conditions = ['submission_id' => $submissionId, 'section_key IS' => null];
        if ($sectionKey !== null) {
            $conditions = ['submission_id' => $submissionId, 'OR' => [
                'section_key IS' => null,
                'section_key' => $sectionKey,
            ]];
        }

        return $this->fetchTable('Reports.SubmissionRemovals')->exists($conditions);
    }

    /**
     * Record one removal.
     */
    private function record(
        int $submissionId,
        ?string $sectionKey,
        string $reason,
        ?int $actorId,
        ?string $note,
        ?DateTime $now,
    ): void {
        $removals = $this->fetchTable('Reports.SubmissionRemovals');
        $removal = $removals->newEmptyEntity();
        $removal->patch([
            'submission_id' => $submissionId,
            'section_key' => $sectionKey,
            'reason' => $reason,
            'note' => $note === null || trim($note) === '' ? null : trim($note),
            'actor_member_id' => $actorId,
            'removed_at' => $now ?? DateTime::now(),
        ], ['guard' => false]);
        $removals->saveOrFail($removal);
    }
}
