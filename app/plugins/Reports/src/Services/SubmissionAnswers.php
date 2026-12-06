<?php
declare(strict_types=1);

namespace Reports\Services;

use Cake\ORM\Locator\LocatorAwareTrait;

/**
 * Answers of a submission as readers get them. Sensitive answers are withheld unless the reader may see
 * them, and never go into search text or exports (design section 11).
 */
final class SubmissionAnswers
{
    use LocatorAwareTrait;

    /** Picker type => table that names its records. */
    private const PICKER_TABLES = [
        'member' => ['Members', 'sca_name'],
        'branch' => ['Branches', 'name'],
        'office' => ['Officers.Offices', 'name'],
        'gathering' => ['Gatherings', 'name'],
        'activity' => ['Activities.Activities', 'name'],
    ];

    /**
     * Sections and questions as a reader sees them, skipping questions a show rule hid. Each item is a
     * heading, display text, data block or answered question; withheld sensitive answers are marked.
     *
     * @param array<string, mixed> $schema Version schema.
     * @param array<string, mixed> $answers Answers by key.
     * @param list<string> $removed Keys of sections whose data was removed; listed with no items.
     * @return list<array{title: string, key: string, items: list<array<string, mixed>>, removed: bool}>
     */
    public function forReading(array $schema, array $answers, bool $showSensitive, array $removed = []): array
    {
        $names = $this->pickerNames($schema, $answers);
        $valueOf = fn(string $key): mixed => $answers[$key] ?? null;
        $sections = [];
        foreach (array_values(array_filter((array)($schema['sections'] ?? []), 'is_array')) as $section) {
            $sectionKey = (string)($section['key'] ?? '');
            if (in_array($sectionKey, $removed, true)) {
                $sections[] = [
                    'title' => (string)($section['title'] ?? ''),
                    'key' => $sectionKey,
                    'items' => [],
                    'removed' => true,
                ];
                continue;
            }
            if (isset($section['show_if']) && !AnswerValidator::evaluate($section['show_if'], $valueOf)) {
                continue;
            }
            $items = [];
            foreach (array_values(array_filter((array)($section['fields'] ?? []), 'is_array')) as $field) {
                if (isset($field['show_if']) && !AnswerValidator::evaluate($field['show_if'], $valueOf)) {
                    continue;
                }
                $key = (string)($field['key'] ?? '');
                $type = (string)($field['type'] ?? '');
                if (in_array($type, FormSchema::DISPLAY_TYPES, true) || $type === FormSchema::DATA_BLOCK) {
                    $items[] = ['kind' => $type, 'field' => $field];
                    continue;
                }
                $item = [
                    'kind' => 'answer',
                    'field' => $field,
                    'label' => (string)($field['label'] ?? $field['statement'] ?? $key),
                    'withheld' => false,
                    'value' => null,
                ];
                if (!empty($field['sensitive']) && !$showSensitive) {
                    $item['withheld'] = array_key_exists($key, $answers);
                } else {
                    $item['value'] = $this->format($field, $answers[$key] ?? null, $names);
                }
                $items[] = $item;
            }
            $sections[] = [
                'title' => (string)($section['title'] ?? ''),
                'key' => $sectionKey,
                'items' => $items,
                'removed' => false,
            ];
        }

        return $sections;
    }

    /**
     * An answer as display text: a string, a list of strings, or table rows (column label => text).
     *
     * @param array<string, mixed> $field
     * @param array<string, array<int, string>> $names Picker names by type and id.
     * @return list<string>|array{columns: list<string>, rows: list<list<string>>}|string|null
     */
    private function format(array $field, mixed $value, array $names): string|array|null
    {
        if ($value === null) {
            return null;
        }
        $type = (string)$field['type'];

        return match (true) {
            $type === 'yes_no', $type === 'attestation' => $value === true ? __('Yes') : __('No'),
            $type === 'checklist' => array_map('strval', (array)$value),
            isset(self::PICKER_TABLES[$type]) => $names[$type][(int)$value] ?? __('Record removed'),
            $type === 'table' => $this->formatTable($field, (array)$value, $names),
            default => (string)$value,
        };
    }

    /**
     * @param array<string, mixed> $field
     * @param array<mixed> $rows
     * @param array<string, array<int, string>> $names
     * @return array{columns: list<string>, rows: list<list<string>>}
     */
    private function formatTable(array $field, array $rows, array $names): array
    {
        $columns = array_values(array_filter((array)($field['columns'] ?? []), 'is_array'));
        $out = ['columns' => array_map(fn($c) => (string)($c['label'] ?? $c['key'] ?? ''), $columns), 'rows' => []];
        foreach ($rows as $row) {
            $cells = [];
            foreach ($columns as $column) {
                $cellField = ['type' => $column['type'] ?? 'text'] + $column;
                $cell = $this->format($cellField, $row[$column['key'] ?? ''] ?? null, $names);
                $cells[] = is_array($cell) ? implode(', ', array_map('strval', $cell)) : (string)$cell;
            }
            $out['rows'][] = $cells;
        }

        return $out;
    }

    /**
     * Names of the records picker answers point to, read live.
     *
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $answers
     * @return array<string, array<int, string>>
     */
    private function pickerNames(array $schema, array $answers): array
    {
        $ids = [];
        foreach (FormSchema::fields($schema) as $entry) {
            $field = $entry['field'];
            $key = (string)($field['key'] ?? '');
            $type = (string)($field['type'] ?? '');
            if (isset(self::PICKER_TABLES[$type]) && is_int($answers[$key] ?? null)) {
                $ids[$type][] = $answers[$key];
            }
            if ($type === 'table') {
                foreach ((array)($field['columns'] ?? []) as $column) {
                    if (($column['type'] ?? null) !== 'member') {
                        continue;
                    }
                    foreach ((array)($answers[$key] ?? []) as $row) {
                        if (is_int($row[$column['key'] ?? ''] ?? null)) {
                            $ids['member'][] = $row[$column['key']];
                        }
                    }
                }
            }
        }
        $names = [];
        foreach ($ids as $type => $list) {
            [$table, $column] = self::PICKER_TABLES[$type];
            $names[$type] = $this->fetchTable($table)->find()
                ->select(['id', $column])
                ->where(['id IN' => array_values(array_unique($list))])
                ->enableHydration(false)
                ->all()
                ->combine('id', $column)
                ->toArray();
        }

        return $names;
    }

    /**
     * Keys of the schema's sensitive questions.
     *
     * @param array<string, mixed> $schema Version schema.
     * @return list<string>
     */
    public function sensitiveKeys(array $schema): array
    {
        $keys = [];
        foreach (FormSchema::fields($schema) as $entry) {
            if (!empty($entry['field']['sensitive']) && is_string($entry['field']['key'] ?? null)) {
                $keys[] = $entry['field']['key'];
            }
        }

        return $keys;
    }

    /**
     * Whether any sensitive question has an answer.
     *
     * @param array<string, mixed> $schema Version schema.
     * @param array<string, mixed> $answers Answers by key.
     */
    public function hasSensitiveAnswers(array $schema, array $answers): bool
    {
        return array_intersect_key($answers, array_flip($this->sensitiveKeys($schema))) !== [];
    }

    /**
     * Answers a reader may see.
     *
     * @param array<string, mixed> $schema Version schema.
     * @param array<string, mixed> $answers Answers by key.
     * @return array<string, mixed>
     */
    public function visible(array $schema, array $answers, bool $showSensitive): array
    {
        return $showSensitive ? $answers : $this->withoutSensitive($schema, $answers);
    }

    /**
     * Answers safe for search text and exports: sensitive answers are always removed.
     *
     * @param array<string, mixed> $schema Version schema.
     * @param array<string, mixed> $answers Answers by key.
     * @return array<string, mixed>
     */
    public function forExport(array $schema, array $answers): array
    {
        return $this->withoutSensitive($schema, $answers);
    }

    /**
     * Plain search text of a report's answers, without sensitive answers.
     *
     * @param array<string, mixed> $schema Version schema.
     * @param array<string, mixed> $answers Answers by key.
     */
    public function searchText(array $schema, array $answers): string
    {
        $parts = [];
        $safe = $this->withoutSensitive($schema, $answers);
        array_walk_recursive($safe, function (mixed $value) use (&$parts): void {
            if (is_string($value) && trim($value) !== '') {
                $parts[] = trim($value);
            }
        });

        return implode("\n", $parts);
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $answers
     * @return array<string, mixed>
     */
    private function withoutSensitive(array $schema, array $answers): array
    {
        return array_diff_key($answers, array_flip($this->sensitiveKeys($schema)));
    }
}
