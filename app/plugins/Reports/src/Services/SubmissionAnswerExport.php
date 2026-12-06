<?php
declare(strict_types=1);

namespace Reports\Services;

use Cake\ORM\Locator\LocatorAwareTrait;
use Reports\KMP\GridColumns\SubmissionsGridColumns;
use Reports\Model\Entity\Submission;

/**
 * Rows for the answers CSV of one form (design section 10). Each question is a column, labelled from the
 * newest version that has it. A question marked sensitive in any version is left out entirely, so the
 * export never carries sensitive answers whichever version a report was filed on.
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
        $versionIds = array_values(array_unique(array_map(
            fn(Submission $s) => (int)$s->form_version_id,
            $submissions,
        )));
        $schemas = [];
        if ($versionIds !== []) {
            $versions = $this->fetchTable('Reports.FormVersions')->find()
                ->select(['id', 'schema'])
                ->where(['FormVersions.id IN' => $versionIds])
                ->orderBy(['FormVersions.id' => 'DESC'])
                ->all();
            foreach ($versions as $version) {
                $schemas[(int)$version->id] = (array)$version->schema;
            }
        }
        $columns = $this->answerColumns($schemas);
        $answers = new SubmissionAnswers();
        $periods = new ReportPeriods();

        $rows = [];
        foreach ($submissions as $submission) {
            $schema = $schemas[(int)$submission->form_version_id] ?? [];
            $values = $answers->forExport($schema, (array)$submission->answers);
            $row = [
                __('Period') => ReportPeriods::label($submission->period_start, $submission->period_end),
                __('Office') => (string)($submission->office->name ?? ''),
                __('Branch') => (string)($submission->branch->name ?? ''),
                __('Filed by') => (string)($submission->submitted_by->sca_name ?? ''),
                __('Filed') => $submission->submitted_at === null
                    ? '' : $periods->localDate($submission->submitted_at)->format('Y-m-d'),
                __('On time') => SubmissionsGridColumns::isLate($submission) ? __('Filed late') : __('On time'),
                __('Status') => $submission->status === Submission::STATUS_RETURNED
                    ? __('Returned for changes') : __('Submitted'),
            ];
            foreach ($columns as $key => $label) {
                $row[$label] = self::cell($values[$key] ?? null);
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Question key => column label, newest version first, without sensitive questions.
     *
     * @param array<int, array<string, mixed>> $schemas Schemas by version id, newest first.
     * @return array<string, string>
     */
    private function answerColumns(array $schemas): array
    {
        $sensitive = [];
        $columns = [];
        $answers = new SubmissionAnswers();
        foreach ($schemas as $schema) {
            foreach ($answers->sensitiveKeys($schema) as $key) {
                $sensitive[$key] = true;
            }
        }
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
        // Two questions can share a label; keep both columns apart.
        $seen = [];
        foreach ($columns as $key => $label) {
            if (isset($seen[$label])) {
                $columns[$key] = $label . ' (' . $key . ')';
            }
            $seen[$label] = true;
        }

        return $columns;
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
