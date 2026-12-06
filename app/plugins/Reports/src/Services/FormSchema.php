<?php
declare(strict_types=1);

namespace Reports\Services;

/**
 * Field types and limits of a report form schema (design section 5).
 *
 * A schema is `{"sections": [{"key", "title", "description"?, "show_if"?, "fields": [...]}]}`.
 * Answers are stored by field key, so keys are stable identifiers.
 */
final class FormSchema
{
    public const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,62}$/';

    public const MAX_SECTIONS = 50;

    public const MAX_FIELDS = 300;

    public const MAX_OPTIONS = 200;

    public const MAX_TABLE_COLUMNS = 20;

    public const MAX_LABEL_LENGTH = 500;

    public const MAX_TEXT_LENGTH = 5000;

    /** Scalar inputs. */
    public const SCALAR_TYPES = ['text', 'textarea', 'email', 'number', 'date', 'yes_no'];

    /** Inputs that choose from the field's own options. */
    public const OPTION_TYPES = ['select', 'radio', 'checklist'];

    /** Inputs that store the id of a KMP record. */
    public const PICKER_TYPES = ['member', 'branch', 'office', 'gathering', 'activity'];

    /** Display-only content: no answer is stored. */
    public const DISPLAY_TYPES = ['heading', 'display_text'];

    /** A block of KMP records (see `ReportDataSources`). Placed like a field but has no answer. */
    public const DATA_BLOCK = 'data_block';

    /** Column types allowed inside a table. */
    public const TABLE_COLUMN_TYPES = ['text', 'number', 'date', 'yes_no', 'select', 'member'];

    public const TYPE_LABELS = [
        'text' => 'Short text',
        'textarea' => 'Long text',
        'email' => 'Email address',
        'number' => 'Number',
        'date' => 'Date',
        'yes_no' => 'Yes or no',
        'select' => 'Dropdown',
        'radio' => 'Choose one',
        'checklist' => 'Checklist',
        'table' => 'Table',
        'member' => 'Member',
        'branch' => 'Branch',
        'office' => 'Office',
        'gathering' => 'Gathering',
        'activity' => 'Activity',
        'attestation' => 'Attestation',
        'heading' => 'Heading',
        'display_text' => 'Display text',
    ];

    /**
     * Every field type a phase 1 schema may use.
     *
     * @return list<string>
     */
    public static function fieldTypes(): array
    {
        return array_keys(self::TYPE_LABELS);
    }

    /**
     * Whether a field of this type stores an answer.
     */
    public static function isInput(string $type): bool
    {
        return isset(self::TYPE_LABELS[$type]) && !in_array($type, self::DISPLAY_TYPES, true);
    }

    /**
     * Fields in form order with their section index, field index and section key.
     *
     * @param array<string, mixed> $schema Decoded schema.
     * @return list<array{section: int, index: int, section_key: string, field: array<string, mixed>}>
     */
    public static function fields(array $schema): array
    {
        $fields = [];
        foreach (array_values((array)($schema['sections'] ?? [])) as $s => $section) {
            if (!is_array($section)) {
                continue;
            }
            foreach (array_values((array)($section['fields'] ?? [])) as $f => $field) {
                if (is_array($field)) {
                    $fields[] = [
                        'section' => $s,
                        'index' => $f,
                        'section_key' => (string)($section['key'] ?? ''),
                        'field' => $field,
                    ];
                }
            }
        }

        return $fields;
    }

    /**
     * Field type by key for every field in the schema.
     *
     * @param array<string, mixed> $schema Decoded schema.
     * @return array<string, string>
     */
    public static function typesByKey(array $schema): array
    {
        $types = [];
        foreach (self::fields($schema) as $entry) {
            $key = $entry['field']['key'] ?? null;
            if (is_string($key)) {
                $types[$key] = (string)($entry['field']['type'] ?? '');
            }
        }

        return $types;
    }
}
