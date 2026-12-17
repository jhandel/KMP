<?php
declare(strict_types=1);

namespace Reports\Services;

use Cake\ORM\Locator\LocatorAwareTrait;
use Reports\KMP\GridColumns\SubmissionsGridColumns;
use Reports\Model\Entity\Submission;

/**
 * Rows for the answers CSV of one form (design section 10). Each question is a column, labelled from the
 * newest version that has it. A question marked sensitive in any version is left out entirely, so the
 * export never carries sensitive answers whichever version a report was filed on. Answers that were removed
 * (a section, or the whole report) are left empty; the report's own row always stays.
 *
 * A column belongs to one question by its key, and every heading in the file is different: the report's own
 * columns (Period, Office, Branch...) keep their names, and a question whose label is already used gets its
 * key added, then a number if that is used too.
 */
final class SubmissionAnswerExport
{
    use LocatorAwareTrait;

    /**
     * @param list<\Reports\Model\Entity\Submission> $submissions Reports of one form, with office, branch,
     *   filer and obligation.
     * @return list<array<string, string>>
     */
    public function rows(array $submissions): array
    {
        if ($submissions === []) {
            return [];
        }
        // A later version can protect an earlier answer even before anyone files that version.
        $versionIds = array_fill_keys(array_map(fn(Submission $s) => (int)$s->form_version_id, $submissions), true);
        $schemas = [];
        $sensitive = [];
        $answers = new SubmissionAnswers();
        $versions = $this->fetchTable('Reports.FormVersions')->find()
            ->select(['id', 'schema'])
            ->where(['form_id' => $submissions[0]->form_id, 'published_at IS NOT' => null])
            ->orderBy(['version' => 'DESC'])
            ->all();
        foreach ($versions as $version) {
            foreach ($answers->sensitiveKeys((array)$version->schema) as $key) {
                $sensitive[$key] = true;
            }
            if (isset($versionIds[(int)$version->id])) {
                $schemas[(int)$version->id] = (array)$version->schema;
            }
        }
        $periods = new ReportPeriods();
        $removed = (new RetentionService())->removedFor(array_map(fn(Submission $s) => (int)$s->id, $submissions));

        $rows = [];
        foreach ($submissions as $submission) {
            $schema = $schemas[(int)$submission->form_version_id] ?? [];
            $gone = $removed[(int)$submission->id] ?? [];
            $values = $gone === true ? [] : array_diff_key(
                $answers->forExport($schema, (array)$submission->answers),
                array_flip(RetentionService::keysIn($schema, $gone)),
            );
            $fixed = [
                __('Period') => ReportPeriods::label($submission->period_start, $submission->period_end),
                __('Office') => (string)($submission->office->name ?? ''),
                __('Branch') => (string)($submission->branch->name ?? ''),
                __('Filed by') => (string)($submission->submitted_by->sca_name ?? ''),
                __('Filed') => $submission->submitted_at === null
                    ? '' : $periods->localDate($submission->submitted_at)->format('Y-m-d'),
                __('On time') => SubmissionsGridColumns::isLate($submission) ? __('Filed late') : __('On time'),
                __('Status') => SubmissionsGridColumns::statusLabel((string)$submission->status, $gone === true),
            ];
            $rows[] = ['fixed' => $fixed, 'values' => $values];
        }
        $headings = self::headings($this->answerColumns($schemas, $sensitive), array_keys($rows[0]['fixed']));

        return array_map(function (array $row) use ($headings): array {
            $line = $row['fixed'];
            foreach ($headings as $key => $heading) {
                $line[$heading] = self::cell($row['values'][$key] ?? null);
            }

            return $line;
        }, $rows);
    }

    /**
     * Question key => column label, newest version first, without sensitive questions.
     *
     * @param array<int, array<string, mixed>> $schemas Schemas by version id, newest first.
     * @param array<string, true> $sensitive Keys protected in any published version.
     * @return array<string, string>
     */
    private function answerColumns(array $schemas, array $sensitive): array
    {
        $columns = [];
        foreach ($schemas as $schema) {
            foreach (FormSchema::fields($schema) as $entry) {
                $field = $entry['field'];
                $key = $field['key'] ?? null;
                if (
                    !is_string($key) || isset($sensitive[$key]) || isset($columns[$key])
                    || !FormSchema::isInput((string)($field['type'] ?? ''))
                ) {
                    continue;
                }
                $columns[$key] = trim((string)($field['label'] ?? '')) ?: $key;
            }
        }

        return $columns;
    }

    /**
     * A heading for each question that no other column of the file uses. Headings are compared without
     * regard to case, as spreadsheets do. A label already in use gets the question's key in brackets, and
     * a number after that when even that is in use (a question can be labelled "Notes (notes)").
     *
     * @param array<string, string> $columns Question key => label.
     * @param list<string> $taken Headings of the report's own columns.
     * @return array<string, string> Question key => heading.
     */
    public static function headings(array $columns, array $taken): array
    {
        $used = [];
        foreach ($taken as $heading) {
            $used[mb_strtolower($heading)] = true;
        }
        $headings = [];
        foreach ($columns as $key => $label) {
            $key = (string)$key;
            $heading = $label;
            if (isset($used[mb_strtolower($heading)])) {
                $heading = $label . ' (' . $key . ')';
            }
            $n = 2;
            while (isset($used[mb_strtolower($heading)])) {
                $heading = $label . ' (' . $key . ') ' . $n++;
            }
            $used[mb_strtolower($heading)] = true;
            $headings[$key] = $heading;
        }

        return $headings;
    }

    /**
     * One answer as plain text.
     */
    public static function cell(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? __('Yes') : __('No'),
            is_scalar($value) => (string)$value,
            is_array($value) && array_is_list($value) && array_filter($value, 'is_scalar') === $value
                => implode('; ', array_map('strval', $value)),
            default => (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        };
    }
}
