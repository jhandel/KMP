<?php
declare(strict_types=1);

namespace Reports\Services;

/**
 * Checks a report form schema before it is saved as a draft or published.
 *
 * Each problem names a path the designer can link to, for example `sections.0.fields.2.options`,
 * plus the section or field key when there is one. Show/hide conditions may only refer to fields
 * that come earlier in the form, which also rules out loops.
 */
class FormSchemaValidator
{
    private const CONDITION_OPERATORS = ['equals', 'in', 'includes', 'not_empty'];

    private const MAX_CONDITION_DEPTH = 3;

    /**
     * @var list<array{path: string, key: string|null, message: string}>
     */
    private array $errors = [];

    /**
     * @var array<string, array<string, mixed>> Fields seen so far, by key.
     */
    private array $earlier = [];

    /**
     * @var array<string, true> Keys seen so far.
     */
    private array $keys = [];

    /**
     * @var array<string, true> Every key in the schema, for clearer rule messages.
     */
    private array $allKeys = [];

    private int $fieldCount = 0;

    /**
     * Problems with the schema's structure. An empty list means it can be saved as a draft.
     *
     * @param mixed $schema Decoded schema.
     * @return list<array{path: string, key: string|null, message: string}>
     */
    public function validate(mixed $schema): array
    {
        $this->errors = [];
        $this->earlier = [];
        $this->keys = [];
        $this->allKeys = [];
        $this->fieldCount = 0;

        if (!is_array($schema) || !array_key_exists('sections', $schema) || !is_array($schema['sections'])) {
            $this->error('sections', null, 'The form must have a list of sections.');

            return $this->errors;
        }
        if (!array_is_list($schema['sections'])) {
            $this->error('sections', null, 'Sections must be a list.');

            return $this->errors;
        }
        if (count($schema['sections']) > FormSchema::MAX_SECTIONS) {
            $this->error('sections', null, sprintf('A form can have at most %d sections.', FormSchema::MAX_SECTIONS));
        }
        foreach ($schema['sections'] as $section) {
            $this->allKeys += $this->keysIn($section);
        }
        foreach ($schema['sections'] as $s => $section) {
            $this->section("sections.$s", $section);
        }

        return $this->errors;
    }

    /**
     * Problems that block publishing: the structural checks plus the rules that protect answers
     * already filed against earlier versions.
     *
     * @param mixed $schema Decoded schema of the draft.
     * @param array<string, string> $publishedTypes Field types by key from every published version.
     * @return list<array{path: string, key: string|null, message: string}>
     */
    public function validateForPublish(mixed $schema, array $publishedTypes = []): array
    {
        $errors = $this->validate($schema);
        if ($errors !== [] || !is_array($schema)) {
            return $errors;
        }

        if (!array_filter(FormSchema::fields($schema), fn($e) => FormSchema::isInput((string)$e['field']['type']))) {
            $errors[] = [
                'path' => 'sections',
                'key' => null,
                'message' => 'Add at least one question before publishing.',
            ];
        }
        foreach (FormSchema::fields($schema) as $entry) {
            $key = (string)$entry['field']['key'];
            $type = (string)$entry['field']['type'];
            if (isset($publishedTypes[$key]) && $publishedTypes[$key] !== $type) {
                $errors[] = [
                    'path' => "sections.{$entry['section']}.fields.{$entry['index']}.type",
                    'key' => $key,
                    'message' => sprintf(
                        '"%s" was published as %s and can\'t change type, because filed answers use its key. '
                        . 'Add a new field instead.',
                        $key,
                        FormSchema::TYPE_LABELS[$publishedTypes[$key]] ?? $publishedTypes[$key],
                    ),
                ];
            }
        }

        return $errors;
    }

    /**
     * @param mixed $section Decoded section.
     */
    private function section(string $path, mixed $section): void
    {
        if (!is_array($section)) {
            $this->error($path, null, 'Each section must be an object.');

            return;
        }
        $key = $this->key($path, $section['key'] ?? null);
        $title = $section['title'] ?? null;
        $this->text("$path.title", $key, $title, 'Section title', FormSchema::MAX_LABEL_LENGTH, true);
        $this->text(
            "$path.description",
            $key,
            $section['description'] ?? null,
            'Section description',
            FormSchema::MAX_TEXT_LENGTH,
            false,
        );
        if (array_key_exists('show_if', $section)) {
            $this->condition("$path.show_if", $key, $section['show_if'], 0);
        }
        if (!isset($section['fields']) || !is_array($section['fields']) || !array_is_list($section['fields'])) {
            $this->error("$path.fields", $key, 'A section must have a list of fields.');

            return;
        }
        foreach ($section['fields'] as $f => $field) {
            $this->field("$path.fields.$f", $field);
        }
    }

    /**
     * @param mixed $field Decoded field.
     */
    private function field(string $path, mixed $field): void
    {
        $this->fieldCount++;
        if ($this->fieldCount === FormSchema::MAX_FIELDS + 1) {
            $this->error($path, null, sprintf('A form can have at most %d fields.', FormSchema::MAX_FIELDS));
        }
        if (!is_array($field)) {
            $this->error($path, null, 'Each field must be an object.');

            return;
        }
        $key = $this->key($path, $field['key'] ?? null);
        $type = $field['type'] ?? null;
        if ($type === FormSchema::DATA_BLOCK) {
            if (array_key_exists('show_if', $field)) {
                $this->condition("$path.show_if", $key, $field['show_if'], 0);
            }
            $this->dataBlock($path, $key, $field);
            $this->remember($key, $field);

            return;
        }
        if (!is_string($type) || !in_array($type, FormSchema::fieldTypes(), true)) {
            $this->error("$path.type", $key, 'Choose a field type.');

            return;
        }

        if (array_key_exists('show_if', $field)) {
            $this->condition("$path.show_if", $key, $field['show_if'], 0);
        }

        if (in_array($type, FormSchema::DISPLAY_TYPES, true)) {
            $this->text("$path.text", $key, $field['text'] ?? null, 'Text', FormSchema::MAX_TEXT_LENGTH, true);
            $this->remember($key, $field);

            return;
        }

        if ($type === 'attestation') {
            $this->text(
                "$path.statement",
                $key,
                $field['statement'] ?? null,
                'Attestation statement',
                FormSchema::MAX_TEXT_LENGTH,
                true,
            );
        } else {
            $this->text("$path.label", $key, $field['label'] ?? null, 'Label', FormSchema::MAX_LABEL_LENGTH, true);
        }
        $this->text("$path.help", $key, $field['help'] ?? null, 'Help text', FormSchema::MAX_TEXT_LENGTH, false);
        foreach (['required', 'sensitive'] as $flag) {
            if (array_key_exists($flag, $field) && !is_bool($field[$flag])) {
                $this->error("$path.$flag", $key, sprintf('"%s" must be true or false.', $flag));
            }
        }

        match (true) {
            in_array($type, FormSchema::OPTION_TYPES, true)
                => $this->options("$path.options", $key, $field['options'] ?? null),
            $type === 'number' => $this->numberLimits($path, $key, $field),
            in_array($type, ['text', 'textarea'], true) => $this->maxLength($path, $key, $field),
            $type === 'table' => $this->table($path, $key, $field),
            in_array($type, FormSchema::PICKER_TYPES, true) => $this->pickerFilter($path, $key, $type, $field),
            default => null,
        };

        $this->remember($key, $field);
    }

    /**
     * A data block: a known source and settings that source accepts (design section 7).
     *
     * @param array<string, mixed> $field
     */
    private function dataBlock(string $path, ?string $key, array $field): void
    {
        $sourceKey = $field['source'] ?? null;
        if (!is_string($sourceKey) || !ReportDataSources::has($sourceKey)) {
            $this->error("$path.source", $key, 'Choose what the data block shows.');

            return;
        }
        $source = ReportDataSources::SOURCES[$sourceKey];
        $this->text("$path.label", $key, $field['label'] ?? null, 'Title', FormSchema::MAX_LABEL_LENGTH, false);
        $this->text("$path.help", $key, $field['help'] ?? null, 'Help text', FormSchema::MAX_TEXT_LENGTH, false);
        foreach (['required', 'sensitive'] as $flag) {
            if (!empty($field[$flag])) {
                $this->error("$path.$flag", $key, sprintf('A data block can\'t be %s.', $flag));
            }
        }

        if (array_key_exists('scope', $field)) {
            if (!$source['scoped']) {
                $this->error("$path.scope", $key, 'This data block always shows the report\'s own details.');
            } elseif (
                !is_string($field['scope'])
                || !isset(ReportDataSources::scopesFor($sourceKey)[$field['scope']])
            ) {
                $this->error("$path.scope", $key, 'Choose which branches the data block covers.');
            } elseif ($field['scope'] === 'region') {
                $this->text("$path.region_type", $key, $field['region_type'] ?? null, 'Region branch type', 100, true);
            }
        }
        if (array_key_exists('period', $field)) {
            if (!$source['periodic']) {
                $this->error("$path.period", $key, 'This data block always shows records as they are now.');
            } elseif (!is_string($field['period']) || !isset(ReportDataSources::PERIODS[$field['period']])) {
                $this->error("$path.period", $key, 'Choose which dates the data block covers.');
            } elseif (
                $field['period'] === 'rolling'
                && (
                    !is_int($field['rolling_days'] ?? null)
                    || $field['rolling_days'] < 1
                    || $field['rolling_days'] > 731
                )
            ) {
                $this->error("$path.rolling_days", $key, 'Enter a number of days from 1 to 731.');
            }
        }

        $filters = $field['filters'] ?? [];
        if (!is_array($filters) || (array_is_list($filters) && $filters !== [])) {
            $this->error("$path.filters", $key, 'The filters must be an object.');
        } else {
            foreach ($filters as $name => $value) {
                if (!in_array($name, $source['filters'], true)) {
                    $this->error("$path.filters", $key, sprintf('"%s" is not a filter for this data block.', $name));
                    continue;
                }
                $valid = match (true) {
                    $name === 'question_keys' => is_array($value) && array_is_list($value)
                        && array_filter(
                            $value,
                            fn($v) => !is_string($v) || !preg_match(FormSchema::KEY_PATTERN, $v),
                        ) === [],
                    str_ends_with((string)$name, '_ids') => is_array($value) && array_is_list($value)
                        && array_filter($value, fn($v) => !is_int($v) || $v < 1) === [],
                    default => is_bool($value),
                };
                if (!$valid) {
                    $this->error("$path.filters.$name", $key, sprintf('The "%s" filter has an invalid value.', $name));
                }
            }
        }

        $this->subset("$path.with", $key, $field['with'] ?? [], $source['with'], 'extra detail');
        $display = $field['display'] ?? [];
        if (!is_array($display) || (array_is_list($display) && $display !== [])) {
            $this->error("$path.display", $key, 'The display settings must be an object.');

            return;
        }
        if (
            array_key_exists('mode', $display)
            && !in_array($display['mode'], ['table', 'summary', 'table_and_summary'], true)
        ) {
            $this->error("$path.display.mode", $key, 'Choose a table, a summary or both.');
        }
        if (($display['mode'] ?? 'table') !== 'table' && $source['summary'] === []) {
            $this->error("$path.display.mode", $key, 'This data block has no summary. Show it as a table.');
        }
        $columns = array_keys($source['columns']);
        $summary = array_keys($source['summary']);
        $this->subset("$path.display.columns", $key, $display['columns'] ?? [], $columns, 'column');
        $this->subset("$path.display.summary", $key, $display['summary'] ?? [], $summary, 'summary');
        $this->text(
            "$path.display.empty_text",
            $key,
            $display['empty_text'] ?? null,
            'Text when there is nothing to show',
            FormSchema::MAX_LABEL_LENGTH,
            false,
        );
    }

    /**
     * A list whose items must come from an allowed set.
     *
     * @param list<string> $allowed
     */
    private function subset(string $path, ?string $key, mixed $value, array $allowed, string $noun): void
    {
        if (!is_array($value) || !array_is_list($value)) {
            $this->error($path, $key, sprintf('Choose each %s from the list.', $noun));

            return;
        }
        foreach ($value as $item) {
            if (!is_string($item) || !in_array($item, $allowed, true)) {
                $name = is_scalar($item) ? (string)$item : '';
                $this->error($path, $key, sprintf('"%s" is not a %s this data block offers.', $name, $noun));
            }
        }
    }

    /**
     * @param array<string, mixed> $field
     */
    private function table(string $path, ?string $key, array $field): void
    {
        $columns = $field['columns'] ?? null;
        if (!is_array($columns) || !array_is_list($columns) || $columns === []) {
            $this->error("$path.columns", $key, 'A table needs at least one column.');

            return;
        }
        if (count($columns) > FormSchema::MAX_TABLE_COLUMNS) {
            $this->error(
                "$path.columns",
                $key,
                sprintf('A table can have at most %d columns.', FormSchema::MAX_TABLE_COLUMNS),
            );
        }
        $seen = [];
        foreach ($columns as $c => $column) {
            $columnPath = "$path.columns.$c";
            if (!is_array($column)) {
                $this->error($columnPath, $key, 'Each column must be an object.');
                continue;
            }
            $columnKey = $column['key'] ?? null;
            if (!is_string($columnKey) || !preg_match(FormSchema::KEY_PATTERN, $columnKey)) {
                $this->error(
                    "$columnPath.key",
                    $key,
                    'Column keys use lowercase letters, numbers and underscores, starting with a letter.',
                );
            } elseif (isset($seen[$columnKey])) {
                $this->error("$columnPath.key", $key, sprintf('Column key "%s" is used twice.', $columnKey));
            } else {
                $seen[$columnKey] = true;
            }
            $label = $column['label'] ?? null;
            $this->text("$columnPath.label", $key, $label, 'Column label', FormSchema::MAX_LABEL_LENGTH, true);
            $columnType = $column['type'] ?? null;
            if (!is_string($columnType) || !in_array($columnType, FormSchema::TABLE_COLUMN_TYPES, true)) {
                $this->error("$columnPath.type", $key, 'Choose a column type.');
            } elseif ($columnType === 'select') {
                $this->options("$columnPath.options", $key, $column['options'] ?? null);
            }
            if (array_key_exists('required', $column) && !is_bool($column['required'])) {
                $this->error("$columnPath.required", $key, '"required" must be true or false.');
            }
        }
        foreach (['min_rows', 'max_rows'] as $limit) {
            if (array_key_exists($limit, $field) && (!is_int($field[$limit]) || $field[$limit] < 0)) {
                $this->error("$path.$limit", $key, sprintf('"%s" must be a whole number of zero or more.', $limit));
            }
        }
        if (
            is_int($field['min_rows'] ?? null) && is_int($field['max_rows'] ?? null)
            && $field['min_rows'] > $field['max_rows']
        ) {
            $this->error("$path.max_rows", $key, 'The most rows must not be fewer than the fewest rows.');
        }
    }

    /**
     * @param array<string, mixed> $field
     */
    private function numberLimits(string $path, ?string $key, array $field): void
    {
        foreach (['min', 'max'] as $limit) {
            if (array_key_exists($limit, $field) && !is_int($field[$limit]) && !is_float($field[$limit])) {
                $this->error("$path.$limit", $key, sprintf('"%s" must be a number.', $limit));
            }
        }
        if (array_key_exists('integer', $field) && !is_bool($field['integer'])) {
            $this->error("$path.integer", $key, '"integer" must be true or false.');
        }
        $min = $field['min'] ?? null;
        $max = $field['max'] ?? null;
        if (is_numeric($min) && is_numeric($max) && $min > $max) {
            $this->error("$path.max", $key, 'The maximum must not be less than the minimum.');
        }
    }

    /**
     * @param array<string, mixed> $field
     */
    private function maxLength(string $path, ?string $key, array $field): void
    {
        if (!array_key_exists('max_length', $field)) {
            return;
        }
        $max = $field['max_length'];
        if (!is_int($max) || $max < 1 || $max > FormSchema::MAX_TEXT_LENGTH * 4) {
            $this->error("$path.max_length", $key, 'The maximum length must be a positive whole number.');
        }
    }

    /**
     * @param array<string, mixed> $field
     */
    private function pickerFilter(string $path, ?string $key, string $type, array $field): void
    {
        if (!array_key_exists('filter', $field)) {
            return;
        }
        $filter = $field['filter'];
        $allowed = [
            'office' => ['department_ids'],
            'branch' => ['branch_types'],
            'gathering' => ['same_branch'],
            'member' => [],
            'activity' => ['activity_group_ids'],
        ][$type];
        if (!is_array($filter) || array_is_list($filter) && $filter !== []) {
            $this->error("$path.filter", $key, 'The filter must be an object.');

            return;
        }
        foreach ($filter as $name => $value) {
            if (!in_array($name, $allowed, true)) {
                $this->error("$path.filter", $key, sprintf('"%s" is not a filter for this picker.', $name));
                continue;
            }
            $valid = match ($name) {
                'department_ids', 'activity_group_ids' => is_array($value) && array_is_list($value)
                    && array_filter($value, fn($v) => !is_int($v) || $v < 1) === [],
                'branch_types' => is_array($value) && array_is_list($value)
                    && array_filter($value, fn($v) => !is_string($v) || trim($v) === '') === [],
                'same_branch' => is_bool($value),
                default => false,
            };
            if (!$valid) {
                $this->error("$path.filter.$name", $key, sprintf('The "%s" filter has an invalid value.', $name));
            }
        }
    }

    /**
     * @param mixed $options
     */
    private function options(string $path, ?string $key, mixed $options): void
    {
        if (!is_array($options) || !array_is_list($options) || $options === []) {
            $this->error($path, $key, 'Add at least one option.');

            return;
        }
        if (count($options) > FormSchema::MAX_OPTIONS) {
            $this->error($path, $key, sprintf('A field can have at most %d options.', FormSchema::MAX_OPTIONS));
        }
        $seen = [];
        foreach ($options as $i => $option) {
            if (!is_string($option) || trim($option) === '') {
                $this->error("$path.$i", $key, 'Options can\'t be empty.');
                continue;
            }
            if (mb_strlen($option) > FormSchema::MAX_LABEL_LENGTH) {
                $this->error("$path.$i", $key, 'This option is too long.');
            }
            $normalized = mb_strtolower(trim($option));
            if (isset($seen[$normalized])) {
                $this->error("$path.$i", $key, sprintf('The option "%s" is listed twice.', $option));
            }
            $seen[$normalized] = true;
        }
    }

    /**
     * @param mixed $condition
     */
    private function condition(string $path, ?string $ownerKey, mixed $condition, int $depth): void
    {
        if (!is_array($condition) || $condition === [] || array_is_list($condition)) {
            $this->error($path, $ownerKey, 'A show rule must be a condition or an "all" or "any" group.');

            return;
        }
        foreach (['all', 'any'] as $group) {
            if (!array_key_exists($group, $condition)) {
                continue;
            }
            if (count($condition) !== 1) {
                $this->error($path, $ownerKey, sprintf('An "%s" group can\'t have other settings.', $group));

                return;
            }
            if ($depth >= self::MAX_CONDITION_DEPTH) {
                $this->error($path, $ownerKey, 'Show rules can be nested at most three levels deep.');

                return;
            }
            $members = $condition[$group];
            if (!is_array($members) || !array_is_list($members) || $members === []) {
                $this->error("$path.$group", $ownerKey, 'A group needs at least one condition.');

                return;
            }
            foreach ($members as $i => $member) {
                $this->condition("$path.$group.$i", $ownerKey, $member, $depth + 1);
            }

            return;
        }

        $target = $condition['field'] ?? null;
        $operators = array_values(array_intersect(array_keys($condition), self::CONDITION_OPERATORS));
        if (count($operators) !== 1 || count($condition) !== 2) {
            $this->error(
                $path,
                $ownerKey,
                'A condition names one field and one test: equals, in, includes or not empty.',
            );

            return;
        }
        if ($target !== null && $target === $ownerKey) {
            $this->error("$path.field", $ownerKey, 'A rule can\'t depend on its own field or section.');

            return;
        }
        if (!is_string($target) || !isset($this->earlier[$target])) {
            $this->error(
                "$path.field",
                $ownerKey,
                is_string($target) && isset($this->allKeys[$target])
                    ? sprintf(
                        'The rule refers to "%s", which comes later in the form. Rules can only use earlier fields.',
                        $target,
                    )
                    : sprintf(
                        'The rule refers to a field that doesn\'t exist ("%s").',
                        is_scalar($target) ? $target : '',
                    ),
            );

            return;
        }
        $targetField = $this->earlier[$target];
        $targetType = (string)$targetField['type'];
        if (!FormSchema::isInput($targetType)) {
            $this->error("$path.field", $ownerKey, sprintf('"%s" is display text and has no answer to test.', $target));

            return;
        }
        $operator = $operators[0];
        $value = $condition[$operator];
        $options = is_array($targetField['options'] ?? null) ? $targetField['options'] : [];
        $problem = match ($operator) {
            'not_empty' => $value === true ? null : '"not empty" must be true.',
            'equals' => match (true) {
                $targetType === 'yes_no', $targetType === 'attestation'
                    => is_bool($value) ? null : 'Compare with yes or no.',
                in_array($targetType, ['select', 'radio'], true) => in_array($value, $options, true)
                    ? null : 'Compare with one of the field\'s options.',
                $targetType === 'number' => is_int($value) || is_float($value) ? null : 'Compare with a number.',
                in_array($targetType, ['text', 'email', 'date'], true)
                    => is_string($value) ? null : 'Compare with text.',
                default => sprintf('"equals" can\'t be used with a %s field.', FormSchema::TYPE_LABELS[$targetType]),
            },
            'in' => in_array($targetType, ['select', 'radio'], true)
                ? (is_array($value) && array_is_list($value) && $value !== []
                    && array_diff($value, $options) === [] ? null : 'Choose one or more of the field\'s options.')
                : '"in" works with dropdown and choose-one fields.',
            'includes' => $targetType === 'checklist'
                ? (in_array($value, $options, true) ? null : 'Choose one of the checklist\'s options.')
                : '"includes" works with checklist fields.',
        };
        if ($problem !== null) {
            $this->error("$path.$operator", $ownerKey, $problem);
        }
    }

    /**
     * Validate a key and record it. Returns the key when it is usable for messages.
     *
     * @param mixed $key
     */
    private function key(string $path, mixed $key): ?string
    {
        if (!is_string($key) || !preg_match(FormSchema::KEY_PATTERN, $key)) {
            $this->error(
                "$path.key",
                is_string($key) ? $key : null,
                'Keys use lowercase letters, numbers and underscores, start with a letter, '
                . 'and are at most 63 characters.',
            );

            return null;
        }
        if (isset($this->keys[$key])) {
            $this->error("$path.key", $key, sprintf('The key "%s" is used more than once.', $key));

            return $key;
        }
        $this->keys[$key] = true;

        return $key;
    }

    /**
     * @param mixed $value
     */
    private function text(string $path, ?string $key, mixed $value, string $name, int $max, bool $required): void
    {
        if ($value === null || $value === '') {
            if ($required) {
                $this->error($path, $key, sprintf('%s is required.', $name));
            }

            return;
        }
        if (!is_string($value)) {
            $this->error($path, $key, sprintf('%s must be text.', $name));

            return;
        }
        if ($required && trim($value) === '') {
            $this->error($path, $key, sprintf('%s is required.', $name));
        }
        if (mb_strlen($value) > $max) {
            $this->error($path, $key, sprintf('%s is longer than %d characters.', $name, $max));
        }
    }

    /**
     * Section and field keys inside a decoded section.
     *
     * @param mixed $section Decoded section.
     * @return array<string, true>
     */
    private function keysIn(mixed $section): array
    {
        $keys = [];
        if (!is_array($section)) {
            return $keys;
        }
        if (is_string($section['key'] ?? null)) {
            $keys[$section['key']] = true;
        }
        foreach (is_array($section['fields'] ?? null) ? $section['fields'] : [] as $field) {
            if (is_array($field) && is_string($field['key'] ?? null)) {
                $keys[$field['key']] = true;
            }
        }

        return $keys;
    }

    /**
     * @param array<string, mixed> $field
     */
    private function remember(?string $key, array $field): void
    {
        if ($key !== null && !isset($this->earlier[$key])) {
            $this->earlier[$key] = $field;
        }
    }

    /**
     * Record one problem.
     */
    private function error(string $path, ?string $key, string $message): void
    {
        $this->errors[] = ['path' => $path, 'key' => $key, 'message' => $message];
    }
}
