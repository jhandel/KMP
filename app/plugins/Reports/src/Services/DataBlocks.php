<?php
declare(strict_types=1);

namespace Reports\Services;

use App\KMP\KmpIdentityInterface;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Submission;

/**
 * Data blocks ready to show: recalculated live while a report is being filled in, and "as filed" once it
 * has been submitted, with the current value beside any saved value that has changed since (design
 * section 7). Personal data shows only to viewers who could see it on the member's own record.
 */
final class DataBlocks
{
    use LocatorAwareTrait;

    private ReportDataSources $sources;

    private ReportPeriods $periods;

    /**
     * @param \Reports\Services\ReportDataSources|null $sources Source catalogue.
     * @param \Reports\Services\ReportPeriods|null $periods Period dates.
     */
    public function __construct(?ReportDataSources $sources = null, ?ReportPeriods $periods = null)
    {
        $this->sources = $sources ?? new ReportDataSources();
        $this->periods = $periods ?? new ReportPeriods();
    }

    /**
     * Data block fields in a schema, by key.
     *
     * @param array<string, mixed> $schema Version schema.
     * @return array<string, array<string, mixed>>
     */
    public static function fieldsOf(array $schema): array
    {
        $blocks = [];
        foreach (FormSchema::fields($schema) as $entry) {
            if (($entry['field']['type'] ?? null) === 'data_block' && is_string($entry['field']['key'] ?? null)) {
                $blocks[$entry['field']['key']] = $entry['field'];
            }
        }

        return $blocks;
    }

    /**
     * The report context a block is resolved in.
     *
     * @return array<string, mixed>
     */
    public function context(Obligation $obligation, ?int $memberId, ?DateTime $now = null): array
    {
        return [
            'office_id' => (int)$obligation->office_id,
            // A report after a gathering covers the branch that ran it, which may sit below the owning office.
            'branch_id' => (int)($obligation->anchor_branch_id ?? $obligation->branch_id),
            'form_id' => (int)$obligation->form_id,
            'obligation_id' => $obligation->id === null ? null : (int)$obligation->id,
            'period_start' => $obligation->period_start,
            'period_end' => $obligation->period_end,
            'due_on' => $obligation->due_at !== null ? $this->periods->localDate($obligation->due_at) : null,
            'member_id' => $memberId,
            'now' => $now ?? DateTime::now(),
            'gathering_id' => $obligation->gathering_id === null ? null : (int)$obligation->gathering_id,
            'submission_id' => null,
        ];
    }

    /**
     * The context of one report: its obligation's, or for a catalog report its own. A catalog report's blocks
     * cover the branch it is about, which may sit below the branch of the office that owns it.
     *
     * @return array<string, mixed>
     */
    public function contextFor(Submission $submission, ?int $memberId, ?DateTime $now = null): array
    {
        $obligation = $submission->obligation
            ?? ($submission->obligation_id !== null
                ? $this->fetchTable('Reports.Obligations')->get($submission->obligation_id)
                : null);
        if ($obligation === null) {
            $obligation = new Obligation([
                'form_id' => $submission->form_id,
                'office_id' => $submission->office_id,
                'branch_id' => $submission->anchor_branch_id ?? $submission->branch_id,
                'period_start' => $submission->period_start,
                'period_end' => $submission->period_end,
            ], ['guard' => false]);
        }
        $context = $this->context($obligation, $memberId, $now);
        if ($submission->gathering_id !== null) {
            $context['gathering_id'] = (int)$submission->gathering_id;
        }
        $context['submission_id'] = $submission->id === null ? null : (int)$submission->id;

        return $context;
    }

    /**
     * Every block of a schema, recalculated now for the filer.
     *
     * @param array<string, mixed> $schema Version schema.
     * @return array<string, array<string, mixed>> Display blocks by field key.
     */
    public function resolveAll(array $schema, Obligation $obligation, KmpIdentityInterface $viewer): array
    {
        $context = $this->context($obligation, (int)$viewer->getIdentifier());
        $blocks = [];
        foreach (self::fieldsOf($schema) as $key => $field) {
            $blocks[$key] = $this->live($field, $context, $viewer);
        }

        return $blocks;
    }

    /**
     * Blocks of a submission: as filed when it has been submitted, otherwise recalculated now.
     *
     * @param array<string, mixed> $schema Version schema.
     * @return array<string, array<string, mixed>> Display blocks by field key.
     */
    public function forSubmission(array $schema, Submission $submission, KmpIdentityInterface $viewer): array
    {
        $fields = self::fieldsOf($schema);
        if ($fields === []) {
            return [];
        }
        $memberId = $submission->submitted_by_member_id ?? (int)$viewer->getIdentifier();
        $context = $this->contextFor($submission, $memberId);
        $filed = $submission->submitted_at !== null;

        $references = [];
        foreach ((array)($submission->submission_references ?? []) as $reference) {
            $references[$reference->field_key][] = $reference;
        }
        $values = [];
        foreach ((array)($submission->submission_values ?? []) as $value) {
            $values[$value->field_key][] = $value;
        }

        $blocks = [];
        foreach ($fields as $key => $field) {
            $blocks[$key] = $filed
                ? $this->asFiled($field, $context, $viewer, $references[$key] ?? [], $values[$key] ?? [])
                : $this->live($field, $context, $viewer);
        }

        return $blocks;
    }

    /**
     * One block recalculated now.
     *
     * @param array<string, mixed> $field Data block field.
     * @param array<string, mixed> $context Report context.
     * @return array<string, mixed>
     */
    public function live(array $field, array $context, KmpIdentityInterface $viewer): array
    {
        $block = $this->frame($field, false);
        if (!$block['available']) {
            return $block;
        }
        $context['viewer'] = $viewer;
        if ($this->withheld($field, $context, null)) {
            return $this->withholdBlock($block);
        }
        $rows = $this->sources->rows($field, $context);
        $block['rows'] = $this->displayRows($field, $rows, $viewer, $block);
        $block['summary'] = $this->labelSummary($field, $this->sources->summarize($field, $rows));

        return $block;
    }

    /**
     * Whether a block shows another report that the viewer may not read.
     *
     * @param array<string, mixed> $field Data block field.
     * @param array<string, mixed> $context Report context, with the viewer.
     * @param list<int>|null $ids The saved report, for a filed block.
     */
    private function withheld(array $field, array $context, ?array $ids): bool
    {
        if (($field['source'] ?? null) !== 'reports.previous_submission') {
            return false;
        }
        $previous = $this->sources->previousReport($context, $ids);

        return $previous !== null && !$this->sources->mayReadReport($context, $previous);
    }

    /**
     * A block with nothing in it but the reason: the viewer can't read the report it shows.
     *
     * @param array<string, mixed> $block
     * @return array<string, mixed>
     */
    private function withholdBlock(array $block): array
    {
        $block['rows'] = [];
        $block['summary'] = [];
        $block['mode'] = 'table';
        $block['empty'] = __('You don\'t have access to the report this would show.');

        return $block;
    }

    /**
     * One block as it was filed: the saved records and values, with names read live and the current
     * value beside any saved value that has changed.
     *
     * @param array<string, mixed> $field Data block field.
     * @param array<string, mixed> $context Report context.
     * @param list<\Reports\Model\Entity\SubmissionReference> $references Saved references.
     * @param list<\Reports\Model\Entity\SubmissionValue> $values Saved values.
     * @return array<string, mixed>
     */
    private function asFiled(
        array $field,
        array $context,
        KmpIdentityInterface $viewer,
        array $references,
        array $values,
    ): array {
        $block = $this->frame($field, true);
        $source = (string)$field['source'];
        $context['viewer'] = $viewer;
        // Values belong to a row by its position. Reports filed before positions were kept match by record.
        $byPosition = [];
        $byRecord = [];
        $summary = [];
        foreach ($values as $value) {
            if ($value->entity_id === null) {
                $summary[$value->name] = $value->value;
            } elseif ($value->position !== null) {
                $byPosition[(int)$value->position][$value->name] = $value->value;
            } else {
                $byRecord[(int)$value->entity_id][$value->name] = $value->value;
            }
        }
        $savedFor = fn($reference): array => $byPosition[(int)$reference->position]
            ?? $byRecord[(int)$reference->entity_id] ?? [];
        usort($references, fn($a, $b) => $a->position <=> $b->position);
        $ids = array_map(fn($r) => (int)$r->entity_id, $references);
        if ($ids !== [] && $this->withheld($field, $context, [$ids[0]])) {
            return $this->withholdBlock($block);
        }

        if ($source === 'officers.vacancies') {
            $current = [];
            foreach ($this->sources->rows($field, $context) as $row) {
                $current[$row['entity_id'] . ':' . $row['values']['branch_id']] = true;
            }
            $rows = [];
            $offices = $this->names('Officers.Offices', $ids);
            $savedRows = array_map($savedFor, $references);
            $branches = $this->names('Branches', array_values(array_unique(array_map(
                fn(array $saved): int => (int)($saved['branch_id'] ?? 0),
                $savedRows,
            ))));
            foreach ($references as $index => $reference) {
                $saved = $savedRows[$index];
                $branchId = (int)($saved['branch_id'] ?? 0);
                $rows[] = [
                    'entity_id' => (int)$reference->entity_id,
                    'cells' => [
                        'office' => $offices[(int)$reference->entity_id] ?? __('Record removed'),
                        'branch' => $branches[$branchId] ?? '',
                    ],
                    'values' => $saved,
                    'now' => isset($current[$reference->entity_id . ':' . $branchId])
                        ? [] : ['office' => __('filled since')],
                ];
            }
        } elseif ($source === 'reports.previous_submission') {
            // Every row is a question of the one report it showed.
            $rows = $ids === [] ? [] : $this->sources->rows($field, $context, [$ids[0]]);
        } elseif ($source === 'core.report_context') {
            $rows = $this->sources->rows($field, $context);
            foreach ($rows as $index => &$row) {
                $saved = $byPosition[$index] ?? $byRecord[$row['entity_id']] ?? [];
                $row = $this->applySaved($field, $row, $saved);
            }
            unset($row);
        } else {
            $liveRows = [];
            foreach ($this->sources->rows($field, $context, $ids) as $row) {
                $liveRows[$row['entity_id']] = $row;
            }
            $rows = [];
            foreach ($references as $reference) {
                $id = (int)$reference->entity_id;
                $saved = $savedFor($reference);
                if (!isset($liveRows[$id])) {
                    $rows[] = [
                        'entity_id' => $id,
                        'cells' => [array_key_first($this->columns($field)) => __('Record removed')],
                        'values' => $saved,
                        'removed' => true,
                    ];
                    continue;
                }
                $rows[] = $this->applySaved($field, $liveRows[$id], $saved);
            }
        }

        $block['rows'] = $this->displayRows($field, $rows, $viewer, $block);
        $block['summary'] = $this->labelSummary($field, $summary);

        return $block;
    }

    /**
     * Put saved values in the row's cells, keeping the live value as "now" where it differs.
     *
     * @param array<string, mixed> $field
     * @param array<string, mixed> $row Live row.
     * @param array<string, mixed> $saved Saved values for the row.
     * @return array<string, mixed>
     */
    private function applySaved(array $field, array $row, array $saved): array
    {
        $now = [];
        foreach (ReportDataSources::SOURCES[$field['source']]['values'] as $name) {
            if (!array_key_exists($name, $saved) || !array_key_exists($name, $row['cells'])) {
                continue;
            }
            $filed = self::text($saved[$name]);
            if ($filed !== self::text($row['values'][$name] ?? null)) {
                $now[$name] = $row['cells'][$name];
                $row['cells'][$name] = $filed;
            }
        }
        $row['values'] = $saved + $row['values'];
        $row['now'] = $now;

        return $row;
    }

    /**
     * Cells a viewer may see, in display order.
     *
     * @param array<string, mixed> $field
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $block Updated with `pii_hidden`.
     * @return list<array<string, mixed>>
     */
    private function displayRows(array $field, array $rows, KmpIdentityInterface $viewer, array &$block): array
    {
        $pii = ReportDataSources::SOURCES[$field['source']]['pii'] ?? [];
        $display = [];
        foreach ($rows as $row) {
            $cells = [];
            $mayView = $pii === [] || $this->sources->canSeePii($viewer, $row['member_id'] ?? $row['entity_id']);
            foreach (array_keys($block['columns']) as $column) {
                if (!$mayView && in_array($column, $pii, true)) {
                    $cells[$column] = __('Hidden');
                    $block['pii_hidden'] = true;
                    continue;
                }
                $cells[$column] = (string)($row['cells'][$column] ?? '');
            }
            $now = array_intersect_key((array)($row['now'] ?? []), $cells);
            if (!$mayView) {
                $now = array_diff_key($now, array_flip($pii));
            }
            $display[] = ['cells' => $cells, 'now' => $now, 'removed' => !empty($row['removed'])];
        }

        return $display;
    }

    /**
     * The block's frame: label, columns and mode, with availability.
     *
     * @param array<string, mixed> $field
     * @return array<string, mixed>
     */
    private function frame(array $field, bool $asFiled): array
    {
        $source = (string)($field['source'] ?? '');
        $known = ReportDataSources::has($source);
        $display = (array)($field['display'] ?? []);

        return [
            'key' => (string)$field['key'],
            'label' => (string)($field['label'] ?? (ReportDataSources::SOURCES[$source]['label'] ?? $source)),
            'help' => (string)($field['help'] ?? ''),
            'source' => $source,
            'available' => $known && $this->sources->available($source),
            'mode' => in_array($display['mode'] ?? null, ['table', 'summary', 'table_and_summary'], true)
                ? $display['mode'] : 'table',
            'empty' => (string)($display['empty_text'] ?? __('Nothing to show.')),
            'columns' => $known ? $this->columns($field) : [],
            'rows' => [],
            'summary' => [],
            'as_filed' => $asFiled,
            'pii_hidden' => false,
        ];
    }

    /**
     * Columns chosen for the block, or all of the source's columns.
     *
     * @param array<string, mixed> $field
     * @return array<string, string>
     */
    private function columns(array $field): array
    {
        $all = ReportDataSources::SOURCES[$field['source']]['columns'];
        $columns = [];
        foreach ((array)($field['display']['columns'] ?? []) as $column) {
            if (is_string($column) && isset($all[$column])) {
                $columns[$column] = $all[$column];
            }
        }
        $columns = $columns ?: $all;

        return array_map(fn($label) => __($label), $columns);
    }

    /**
     * Summary values with labels.
     *
     * @param array<string, mixed> $field
     * @param array<string, mixed> $summary
     * @return list<array{label: string, value: mixed}>
     */
    private function labelSummary(array $field, array $summary): array
    {
        $labels = ReportDataSources::SOURCES[$field['source']]['summary'] ?? [];
        $out = [];
        foreach ($summary as $name => $value) {
            if (isset($labels[$name])) {
                $out[] = ['label' => __($labels[$name]), 'value' => $value];
            }
        }

        return $out;
    }

    /**
     * Names by id for a table.
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    private function names(string $table, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->fetchTable($table)->find()
            ->select(['id', 'name'])
            ->where(['id IN' => $ids])
            ->enableHydration(false)
            ->all()
            ->combine('id', 'name')
            ->toArray();
    }

    /**
     * A saved value as display text.
     */
    private static function text(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'Yes' : 'No',
            is_array($value) => implode(', ', array_map('strval', $value)),
            default => ReportDataSources::day((string)$value),
        };
    }
}
