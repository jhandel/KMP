<?php
declare(strict_types=1);

namespace Reports\Services;

/**
 * The ids of the controls a filing form renders (element `Reports.form_field`), so the error summary can
 * link each problem to a control that takes keyboard focus. A link to a wrapper or a hidden input moves
 * the page but not the focus, which leaves keyboard and screen-reader users nowhere near the question.
 */
final class FilingControls
{
    private const GROUPS = ['radio', 'yes_no', 'checklist'];
    private const SEARCH_PICKERS = ['member', 'gathering'];
    private const LIST_PICKERS = ['branch', 'office', 'activity'];

    /**
     * Id of a question's wrapper and plain control.
     */
    public static function id(string $prefix, string $key): string
    {
        return $prefix . '-' . str_replace('_', '-', $key);
    }

    /**
     * Id of one cell of a table question. The row is the index used in the cell's name.
     */
    public static function cellId(string $prefix, string $key, string $row, string $columnKey): string
    {
        return self::id($prefix, $key) . '-' . $row . '-' . str_replace('_', '-', $columnKey);
    }

    /**
     * Id of the control to focus for a question's problem: the input itself, the first choice of a group,
     * a picker's text box, or for a table its first marked cell (else its first cell, else its Add button).
     *
     * @param array<string, mixed> $field Field from the schema.
     * @param mixed $value The answer shown in the form.
     * @param array<int, array<string, list<string>>> $cells Table cell problems by row and column key.
     */
    public static function focusTarget(string $prefix, array $field, mixed $value = null, array $cells = []): string
    {
        $key = (string)($field['key'] ?? '');
        $type = (string)($field['type'] ?? '');
        $id = self::id($prefix, $key);
        if (in_array($type, self::GROUPS, true)) {
            return $id . '-0';
        }
        if (in_array($type, self::SEARCH_PICKERS, true)) {
            return $id . '-disp';
        }
        if (in_array($type, self::LIST_PICKERS, true)) {
            return $id . '-pickers__' . $key . '-disp';
        }
        if ($type !== 'table') {
            return $id;
        }

        $columns = [];
        foreach (array_values(array_filter((array)($field['columns'] ?? []), 'is_array')) as $column) {
            $columns[(string)($column['key'] ?? '')] = (string)($column['type'] ?? 'text');
        }
        ksort($cells);
        foreach ($cells as $row => $rowCells) {
            foreach ($columns as $columnKey => $columnType) {
                if (!empty($rowCells[$columnKey])) {
                    return self::cellControl($prefix, $key, (string)$row, $columnKey, $columnType);
                }
            }
        }
        $rows = max(
            is_array($value) ? count(array_filter($value, 'is_array')) : 0,
            (int)($field['min_rows'] ?? 0),
        );
        if ($rows > 0 && $columns !== []) {
            $first = (string)array_key_first($columns);

            return self::cellControl($prefix, $key, '0', $first, $columns[$first]);
        }

        return $id . '-add';
    }

    /**
     * Id of the focusable control inside a table cell.
     */
    private static function cellControl(
        string $prefix,
        string $key,
        string $row,
        string $columnKey,
        string $columnType,
    ): string {
        $id = self::cellId($prefix, $key, $row, $columnKey);

        return $columnType === 'member' ? $id . '-disp' : $id;
    }
}
