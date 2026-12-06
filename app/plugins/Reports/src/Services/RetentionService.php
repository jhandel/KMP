<?php
declare(strict_types=1);

namespace Reports\Services;

use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\ORM\Query\SelectQuery;
use Reports\Model\Entity\Form;
use Reports\Model\Entity\Submission;

/**
 * Retention of submitted report data (design section 11). A form keeps its reports for a number of months
 * from submission, and any section can have a shorter period. When a period ends the data is removed and
 * the removal recorded in `reports_submission_removals`; a bare record of the report always stays, so
 * compliance history still shows it was filed. Nothing is removed until a form has a period.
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
                    $removed += (int)$this->removeWhole($submission, self::REASON_RETENTION, null, null, $now);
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
     * @return bool False when the report is a draft, has no such section, or it was already removed.
     */
    public function removeSection(
        Submission $submission,
        string $sectionKey,
        string $reason,
        ?int $actorId = null,
        ?string $note = null,
        ?DateTime $now = null,
    ): bool {
        if ($submission->submitted_at === null || $this->isRemoved((int)$submission->id, $sectionKey)) {
            return false;
        }
        $schema = (array)$this->fetchTable('Reports.FormVersions')->get($submission->form_version_id)->schema;
        $keys = [];
        $blockKeys = [];
        $found = false;
        foreach ((array)($schema['sections'] ?? []) as $section) {
            if (is_array($section) && ($section['key'] ?? null) === $sectionKey) {
                $found = true;
            }
        }
        foreach (FormSchema::fields($schema) as $entry) {
            $key = $entry['field']['key'] ?? null;
            if ($entry['section_key'] !== $sectionKey || !is_string($key)) {
                continue;
            }
            $keys[] = $key;
            if (($entry['field']['type'] ?? null) === FormSchema::DATA_BLOCK) {
                $blockKeys[] = $key;
            }
        }
        if (!$found) {
            return false;
        }

        $submissions = $this->fetchTable('Reports.Submissions');
        $submissions->getConnection()->transactional(function () use (
            $submissions,
            $submission,
            $sectionKey,
            $keys,
            $blockKeys,
            $reason,
            $actorId,
            $note,
            $now,
        ): void {
            $drop = array_flip($keys);
            $submission->patch(['answers' => array_diff_key((array)$submission->answers, $drop)], ['guard' => false]);
            $submissions->saveOrFail($submission);
            $revisions = $this->fetchTable('Reports.SubmissionRevisions');
            $withAnswers = $revisions->find()
                ->where(['submission_id' => $submission->id, 'answers IS NOT' => null])
                ->all();
            foreach ($withAnswers as $revision) {
                $revision->patch(['answers' => array_diff_key((array)$revision->answers, $drop)], ['guard' => false]);
                $revisions->saveOrFail($revision);
            }
            if ($blockKeys !== []) {
                foreach (['Reports.SubmissionReferences', 'Reports.SubmissionValues'] as $table) {
                    $this->fetchTable($table)->deleteAll([
                        'submission_id' => $submission->id,
                        'field_key IN' => $blockKeys,
                    ]);
                }
            }
            $this->record((int)$submission->id, $sectionKey, $reason, $actorId, $note, $now);
        });

        return true;
    }

    /**
     * Remove everything a submitted report holds except the bare record: answers, revisions, saved values,
     * references and view log.
     *
     * @return bool False when the report is a draft or was already removed.
     */
    public function removeWhole(
        Submission $submission,
        string $reason,
        ?int $actorId = null,
        ?string $note = null,
        ?DateTime $now = null,
    ): bool {
        if ($submission->submitted_at === null || $this->isRemoved((int)$submission->id, null)) {
            return false;
        }
        $submissions = $this->fetchTable('Reports.Submissions');
        $submissions->getConnection()->transactional(function () use (
            $submissions,
            $submission,
            $reason,
            $actorId,
            $note,
            $now,
        ): void {
            $submission->patch(['answers' => []], ['guard' => false]);
            $submissions->saveOrFail($submission);
            $tables = [
                'Reports.SubmissionRevisions',
                'Reports.SubmissionReferences',
                'Reports.SubmissionValues',
                'Reports.ViewLog',
            ];
            foreach ($tables as $table) {
                $this->fetchTable($table)->deleteAll(['submission_id' => $submission->id]);
            }
            $this->record((int)$submission->id, null, $reason, $actorId, $note, $now);
        });

        return true;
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
