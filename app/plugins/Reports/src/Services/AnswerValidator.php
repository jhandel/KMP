<?php
declare(strict_types=1);

namespace Reports\Services;

use DateTimeImmutable;

/**
 * Checks and normalizes posted answers against a form version's schema. The server is the authority;
 * `assets/js/form-logic.js` mirrors the show-rule semantics in the browser.
 *
 * Questions hidden by a show rule (or in a hidden section) are dropped, never stored. Yes/no and
 * attestation answers become booleans, numbers become int or float, pickers become record ids, and
 * table rows with no values are removed. Drafts skip the "required" checks; submitting applies them.
 *
 * A picker's answer must be a record that exists and that the picker offers (`PickerOptions::allows`), in
 * table cells too, so a posted id can't name a record outside the picker's limits or one that has gone.
 */
final class AnswerValidator
{
    /**
     * Messages of the table being checked, by row and column.
     *
     * @var array<int, array<string, list<string>>>
     */
    private array $tableCells = [];

    /**
     * The report's branch, for gathering pickers limited to it.
     */
    private ?int $branchId = null;

    /**
     * @param \Reports\Services\PickerOptions|null $pickers Says which records a picker offers.
     */
    public function __construct(private ?PickerOptions $pickers = null)
    {
    }

    /**
     * @param array<string, mixed> $schema Decoded version schema.
     * @param array<string, mixed> $posted Posted `answers` array.
     * @param bool $submitting Whether required answers must be present.
     * @param array{removed_sections?: list<string>, kept?: array<string, mixed>, branch_id?: int|null} $context
     *   `removed_sections`: sections whose data was removed, never asked or stored again. `kept`: stored
     *   answers the filer can't see, kept as they are whatever was posted and whether or not their question
     *   is still shown. `branch_id`: the report's branch.
     * @return array{answers: array<string, mixed>, errors: array<string, list<string>>,
     *     cells: array<string, array<int, array<string, list<string>>>>} Answers to store, problems by field
     *     key, and for tables the problems of single cells by field key, row (as stored) and column key.
     */
    public function check(array $schema, array $posted, bool $submitting, array $context = []): array
    {
        $answers = [];
        $errors = [];
        $cells = [];
        $removed = (array)($context['removed_sections'] ?? []);
        $kept = (array)($context['kept'] ?? []);
        $this->branchId = isset($context['branch_id']) ? (int)$context['branch_id'] : null;
        $valueOf = function (string $key) use (&$answers): mixed {
            return $answers[$key] ?? null;
        };

        foreach (array_values(array_filter((array)($schema['sections'] ?? []), 'is_array')) as $section) {
            if (in_array((string)($section['key'] ?? ''), $removed, true)) {
                continue;
            }
            $sectionShown = !isset($section['show_if']) || self::evaluate($section['show_if'], $valueOf);
            foreach (array_values(array_filter((array)($section['fields'] ?? []), 'is_array')) as $field) {
                $key = (string)($field['key'] ?? '');
                $type = (string)($field['type'] ?? '');
                if ($key === '' || !FormSchema::isInput($type) || $type === 'data_block') {
                    continue;
                }
                // Kept before the show rules: someone who can't see an answer never removes it, not even by
                // changing the answer that decides whether its question is asked.
                if (array_key_exists($key, $kept)) {
                    if (self::isAnswered($kept[$key])) {
                        $answers[$key] = $kept[$key];
                    }
                    continue;
                }
                if (!$sectionShown || (isset($field['show_if']) && !self::evaluate($field['show_if'], $valueOf))) {
                    continue;
                }
                $messages = [];
                $this->tableCells = [];
                $value = $this->normalize($field, $posted[$key] ?? null, $messages);
                if ($this->tableCells !== []) {
                    $cells[$key] = $this->tableCells;
                }
                $required = !empty($field['required']) || $type === 'attestation';
                if ($submitting && $required && !self::isAnswered($value)) {
                    $messages[] = $type === 'attestation'
                        ? __('Confirm this statement to submit the report.')
                        : __('Answer this question to submit the report.');
                }
                if ($messages !== []) {
                    $errors[$key] = $messages;
                }
                if (self::isAnswered($value)) {
                    $answers[$key] = $value;
                }
            }
        }

        return ['answers' => $answers, 'errors' => $errors, 'cells' => $cells];
    }

    /**
     * Evaluate a show rule against answers so far. A missing or malformed rule shows the question.
     *
     * @param mixed $condition Rule from the schema.
     * @param callable(string): mixed $valueOf Answer by key, null when unanswered or hidden.
     */
    public static function evaluate(mixed $condition, callable $valueOf): bool
    {
        if (!is_array($condition) || array_is_list($condition)) {
            return true;
        }
        if (isset($condition['all']) && is_array($condition['all'])) {
            foreach ($condition['all'] as $member) {
                if (!self::evaluate($member, $valueOf)) {
                    return false;
                }
            }

            return true;
        }
        if (isset($condition['any']) && is_array($condition['any'])) {
            foreach ($condition['any'] as $member) {
                if (self::evaluate($member, $valueOf)) {
                    return true;
                }
            }

            return false;
        }
        $value = $valueOf((string)($condition['field'] ?? ''));
        if (array_key_exists('not_empty', $condition)) {
            return !self::isEmpty($value);
        }
        if (array_key_exists('equals', $condition)) {
            return self::equals($value, $condition['equals']);
        }
        if (array_key_exists('in', $condition)) {
            foreach ((array)$condition['in'] as $target) {
                if (self::equals($value, $target)) {
                    return true;
                }
            }

            return false;
        }
        if (array_key_exists('includes', $condition)) {
            return is_array($value) && in_array($condition['includes'], $value, true);
        }

        return true;
    }

    /**
     * Whether an answer counts as empty for "is answered" rules, as in form-logic.js (where "No" is empty).
     */
    public static function isEmpty(mixed $value): bool
    {
        return $value === null || $value === false || $value === [] || (is_string($value) && trim($value) === '');
    }

    /**
     * Whether a normalized answer was given. Unlike `isEmpty`, "No" counts as an answer.
     */
    private static function isAnswered(mixed $value): bool
    {
        return $value !== null && $value !== [] && !(is_string($value) && trim($value) === '');
    }

    /**
     * Rule comparison, as in form-logic.js.
     */
    private static function equals(mixed $value, mixed $target): bool
    {
        return match (true) {
            is_bool($target) => $value === $target,
            is_int($target), is_float($target) => is_numeric($value) && (float)$value === (float)$target,
            is_string($target) => is_string($value) && trim($value) === trim($target),
            default => false,
        };
    }

    /**
     * Normalize one answer, adding messages for values that can't be stored.
     *
     * @param array<string, mixed> $field Field from the schema.
     * @param list<string> $messages Messages for this field.
     */
    private function normalize(array $field, mixed $raw, array &$messages): mixed
    {
        $type = (string)$field['type'];
        $options = array_values(array_filter((array)($field['options'] ?? []), 'is_string'));

        switch ($type) {
            case 'text':
            case 'textarea':
            case 'email':
                $text = is_scalar($raw) ? trim((string)$raw) : '';
                if ($text === '') {
                    return null;
                }
                $max = (int)($field['max_length'] ?? FormSchema::MAX_TEXT_LENGTH * 4);
                if (mb_strlen($text) > $max) {
                    $messages[] = __('Use at most {0} characters.', $max);

                    return null;
                }
                if ($type === 'email' && filter_var($text, FILTER_VALIDATE_EMAIL) === false) {
                    $messages[] = __('Enter an email address, like name@example.com.');

                    return null;
                }

                return $text;
            case 'number':
                return $this->number($field, $raw, $messages);
            case 'date':
                return $this->date($raw, $messages);
            case 'yes_no':
                return $this->yesNo($raw);
            case 'attestation':
                return $raw === true || $raw === '1' || $raw === 1 ? true : null;
            case 'select':
            case 'radio':
                $choice = is_scalar($raw) ? (string)$raw : '';
                if ($choice === '') {
                    return null;
                }
                if (!in_array($choice, $options, true)) {
                    $messages[] = __('Choose one of the listed options.');

                    return null;
                }

                return $choice;
            case 'checklist':
                $chosen = array_values(array_unique(array_filter(
                    array_map(fn($v) => is_scalar($v) ? (string)$v : '', (array)$raw),
                    fn(string $v) => $v !== '',
                )));
                if (array_diff($chosen, $options) !== []) {
                    $messages[] = __('Choose from the listed options.');
                }

                return array_values(array_intersect($options, $chosen)) ?: null;
            case 'table':
                return $this->table($field, $raw, $messages);
        }

        if (in_array($type, FormSchema::PICKER_TYPES, true)) {
            if ($raw === null || $raw === '') {
                return null;
            }
            if ($type === 'member' && is_string($raw) && !ctype_digit($raw)) {
                // The member search gives public ids.
                $this->pickers ??= new PickerOptions();
                $raw = $this->pickers->memberId(trim($raw));
            }
            if (!is_scalar($raw) || !ctype_digit((string)$raw) || (int)$raw < 1) {
                $messages[] = __('Choose from the list.');

                return null;
            }
            $filter = is_array($field['filter'] ?? null) ? $field['filter'] : [];
            $this->pickers ??= new PickerOptions();
            if (!$this->pickers->allows($type, $filter, (int)$raw, $this->branchId)) {
                $messages[] = __('That choice is not available any more. Choose from the list.');

                return null;
            }

            return (int)$raw;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $field
     * @param list<string> $messages
     */
    private function number(array $field, mixed $raw, array &$messages): int|float|null
    {
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return null;
        }
        if (!is_numeric($raw)) {
            $messages[] = __('Enter a number.');

            return null;
        }
        $number = $raw + 0;
        if (!empty($field['integer']) && floor((float)$number) !== (float)$number) {
            $messages[] = __('Enter a whole number.');

            return null;
        }
        if (isset($field['min']) && is_numeric($field['min']) && $number < $field['min']) {
            $messages[] = __('Enter {0} or more.', $field['min']);

            return null;
        }
        if (isset($field['max']) && is_numeric($field['max']) && $number > $field['max']) {
            $messages[] = __('Enter {0} or less.', $field['max']);

            return null;
        }

        return is_float($number) && floor($number) === $number && abs($number) < PHP_INT_MAX ? (int)$number : $number;
    }

    /**
     * @param list<string> $messages
     */
    private function date(mixed $raw, array &$messages): ?string
    {
        $text = is_scalar($raw) ? trim((string)$raw) : '';
        if ($text === '') {
            return null;
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $text);
        if ($parsed === false || $parsed->format('Y-m-d') !== $text) {
            $messages[] = __('Enter a date.');

            return null;
        }

        return $text;
    }

    /**
     * Yes/no from the posted radio value.
     */
    private function yesNo(mixed $raw): ?bool
    {
        return match (true) {
            $raw === true, $raw === '1', $raw === 1 => true,
            $raw === false, $raw === '0', $raw === 0 => false,
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $field
     * @param list<string> $messages
     * @return list<array<string, mixed>>|null
     */
    private function table(array $field, mixed $raw, array &$messages): ?array
    {
        $columns = array_values(array_filter((array)($field['columns'] ?? []), 'is_array'));
        $rows = [];
        $cells = [];
        foreach (is_array($raw) ? $raw : [] as $postedRow) {
            if (!is_array($postedRow)) {
                continue;
            }
            $row = [];
            $missing = [];
            $rowCells = [];
            foreach ($columns as $column) {
                $columnKey = (string)($column['key'] ?? '');
                $cellMessages = [];
                $value = $this->normalize(
                    ['type' => $column['type'] ?? 'text'] + $column,
                    $postedRow[$columnKey] ?? null,
                    $cellMessages,
                );
                foreach ($cellMessages as $message) {
                    $messages[] = __('Row {0}, {1}: {2}', count($rows) + 1, $column['label'] ?? $columnKey, $message);
                    $rowCells[$columnKey][] = $message;
                }
                if (!self::isAnswered($value)) {
                    if (!empty($column['required']) && $cellMessages === []) {
                        $missing[$columnKey] = (string)($column['label'] ?? $columnKey);
                    }
                    continue;
                }
                $row[$columnKey] = $value;
            }
            if ($row === []) {
                continue;
            }
            foreach ($missing as $columnKey => $label) {
                $messages[] = __('Row {0}: fill in {1}.', count($rows) + 1, $label);
                $rowCells[$columnKey][] = __('Fill this in.');
            }
            if ($rowCells !== []) {
                $cells[count($rows)] = $rowCells;
            }
            $rows[] = $row;
        }
        $this->tableCells = $cells;
        $min = (int)($field['min_rows'] ?? 0);
        $max = isset($field['max_rows']) ? (int)$field['max_rows'] : null;
        if ($rows !== [] && count($rows) < $min) {
            $messages[] = __('Add at least {0} rows.', $min);
        }
        if ($max !== null && count($rows) > $max) {
            $messages[] = __('Add at most {0} rows.', $max);
        }

        return $rows ?: null;
    }
}
