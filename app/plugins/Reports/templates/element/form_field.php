<?php
declare(strict_types=1);

/**
 * One question of a report form (see form_renderer).
 *
 * @var \App\View\AppView $this
 * @var array<string, mixed> $field Field from the schema.
 * @var mixed $value Current answer.
 * @var list<string> $messages Validation messages for the field.
 * @var array<int, string> $choices Branch, office or activity choices.
 * @var string|null $selectedLabel Name of the member or gathering already picked.
 * @var string|null $gatheringSearchUrl Search endpoint for gathering pickers.
 * @var string $idPrefix Prefix that keeps control ids unique on the page.
 * @var bool|null $withheld Whether a sensitive answer is saved that the person filing can't see.
 * @var bool|null $dependent Whether the question depends on a withheld answer and can't be changed.
 * @var array<int, array<string, list<string>>>|null $cellMessages Table cell messages by row and column key.
 * @var int|null $reportBranchId Branch the report is about, for pickers limited to it.
 */

use Reports\Services\FilingControls;
use Reports\Services\FormSchema;

$selectedLabel ??= null;
$withheld ??= false;
$dependent ??= false;
$cellMessages ??= [];
$reportBranchId ??= null;
$key = (string)($field['key'] ?? '');
$type = (string)($field['type'] ?? '');
$id = FilingControls::id($idPrefix, $key);
$name = 'answers[' . $key . ']';
$required = !empty($field['required']) || $type === 'attestation';
$sensitive = !empty($field['sensitive']);
$label = (string)($field['label'] ?? '');
$help = trim((string)($field['help'] ?? ''));
$helpId = $help !== '' ? $id . '-help' : null;
$sensitiveId = $sensitive ? $id . '-sensitive' : null;
$errorId = $messages ? $id . '-error' : null;
$describedBy = implode(' ', array_filter([$helpId, $sensitiveId, $errorId]));
// A group is described by its help and its error; `aria-invalid` goes on controls and radio groups only.
$groupAttr = $describedBy !== '' ? ' aria-describedby="' . h($describedBy) . '"' : '';
$describedByAttr = $groupAttr . ($messages ? ' aria-invalid="true"' : '');
// Each choice of a group names the error too, so it is read wherever focus lands in the group.
$choiceErrorAttr = $errorId !== null ? ' aria-describedby="' . h($errorId) . '"' : '';
$invalid = $messages ? ' is-invalid' : '';
$requiredText = $required ? ' <span class="reports-required">' . h(__('(required)')) . '</span>' : '';
$sensitiveBadge = $sensitive
    ? ' <span class="badge text-bg-warning">' . h(__('Sensitive')) . '</span>'
    : '';
$labelHtml = h($label) . $requiredText . $sensitiveBadge;
$pickerLabel = $label . ($required ? ' ' . __('(required)') : '') . ($sensitive ? ' ' . __('(sensitive)') : '');
$requiredAttr = $required ? ' required' : '';
$wrapperAttrs = sprintf(
    'class="reports-field mb-3" data-reports-form-target="field" data-field-key="%s" data-field-type="%s"',
    h($key),
    h($type),
);

$extras = function () use ($help, $helpId, $sensitive, $sensitiveId, $messages, $errorId): string {
    $html = '';
    if ($help !== '') {
        $html .= '<div class="form-text" id="' . h($helpId) . '">' . nl2br(h($help)) . '</div>';
    }
    if ($sensitive) {
        $html .= '<div class="form-text" id="' . h($sensitiveId) . '">'
            . h(__('Only people allowed to see sensitive answers can read this answer.')) . '</div>';
    }
    if ($messages) {
        $html .= '<div class="invalid-feedback d-block" id="' . h($errorId) . '">'
            . implode('<br>', array_map('h', $messages)) . '</div>';
    }

    return $html;
};

$options = array_values(array_filter((array)($field['options'] ?? []), 'is_string'));
$scalar = is_scalar($value) ? (string)$value : '';
// A picker shows its saved answer again through the auto-complete's initial selection.
$initSelection = $scalar !== '' && in_array($type, FormSchema::PICKER_TYPES, true)
    ? json_encode([
        'value' => $scalar,
        'text' => (string)($selectedLabel ?? $choices[(int)$scalar] ?? $scalar),
    ])
    : null;
$pickerAttrs = $initSelection === null ? [] : ['data-ac-init-selection-value' => $initSelection];
$pickerAttrs += ['describedBy' => $describedBy, 'invalid' => (bool)$messages];

if (($withheld || $dependent) && FormSchema::isInput($type) && $type !== 'data_block') {
    // No control and no value: saving keeps what is stored (see SubmissionService).
    ?>
    <div class="reports-field mb-3" data-field-key="<?= h($key) ?>" data-field-locked>
        <p class="form-label mb-1">
            <?= $type === 'attestation' ? nl2br(h((string)($field['statement'] ?? ''))) : h($label) ?>
            <?= $sensitiveBadge ?>
        </p>
        <p class="form-text mt-0 mb-0">
            <?= $withheld
                ? __('A sensitive answer is saved here. Only people allowed to see sensitive answers can '
                    . 'read or change it. It stays as it is when you save or submit.')
                : __('This question depends on a sensitive answer you can\'t see, so it can\'t be changed '
                    . 'here. Anything saved for it stays as it is.') ?>
        </p>
    </div>
    <?php

    return;
}

switch ($type) {
    case 'heading':
        ?>
        <h3 class="h5 mt-4" data-field-key="<?= h($key) ?>"><?= h($field['text'] ?? '') ?></h3>
        <?php
        break;

    case 'display_text':
        ?>
        <p data-field-key="<?= h($key) ?>"><?= nl2br(h((string)($field['text'] ?? ''))) ?></p>
        <?php
        break;

    case 'text':
    case 'email':
    case 'number':
    case 'date':
        $attrs = '';
        if ($type === 'text' && isset($field['max_length'])) {
            $attrs .= ' maxlength="' . (int)$field['max_length'] . '"';
        }
        if ($type === 'number') {
            foreach (['min', 'max'] as $limit) {
                if (isset($field[$limit]) && is_numeric($field[$limit])) {
                    $attrs .= ' ' . $limit . '="' . h((string)$field[$limit]) . '"';
                }
            }
            $attrs .= ' step="' . (!empty($field['integer']) ? '1' : 'any') . '"';
        }
        $inputType = $type === 'text' ? 'text' : $type;
        ?>
        <div <?= $wrapperAttrs ?>>
            <label class="form-label" for="<?= h($id) ?>"><?= $labelHtml ?></label>
            <input type="<?= h($inputType) ?>" class="form-control<?= $invalid ?>" id="<?= h($id) ?>"
                name="<?= h($name) ?>" value="<?= h($scalar) ?>" data-answer-for="<?= h($key) ?>"
                <?= $attrs . $requiredAttr . $describedByAttr ?>>
            <?= $extras() ?>
        </div>
        <?php
        break;

    case 'textarea':
        $maxLength = isset($field['max_length']) ? ' maxlength="' . (int)$field['max_length'] . '"' : '';
        ?>
        <div <?= $wrapperAttrs ?>>
            <label class="form-label" for="<?= h($id) ?>"><?= $labelHtml ?></label>
            <textarea class="form-control<?= $invalid ?>" id="<?= h($id) ?>" name="<?= h($name) ?>" rows="4"
                data-answer-for="<?= h($key) ?>"<?= $maxLength . $requiredAttr . $describedByAttr ?>><?=
                    h($scalar) ?></textarea>
            <?= $extras() ?>
        </div>
        <?php
        break;

    case 'select':
        ?>
        <div <?= $wrapperAttrs ?>>
            <label class="form-label" for="<?= h($id) ?>"><?= $labelHtml ?></label>
            <select class="form-select<?= $invalid ?>" id="<?= h($id) ?>" name="<?= h($name) ?>"
                data-answer-for="<?= h($key) ?>"<?= $requiredAttr . $describedByAttr ?>>
                <option value=""><?= h(__('Choose…')) ?></option>
                <?php foreach ($options as $option) : ?>
                    <option value="<?= h($option) ?>"<?= $option === $scalar ? ' selected' : '' ?>>
                        <?= h($option) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <?= $extras() ?>
        </div>
        <?php
        break;

    case 'radio':
    case 'yes_no':
    case 'checklist':
        $isChecklist = $type === 'checklist';
        $items = $type === 'yes_no' ? ['1' => __('Yes'), '0' => __('No')] : array_combine($options, $options);
        $single = $value === true ? '1' : ($value === false ? '0' : $scalar);
        $selected = $isChecklist ? array_map('strval', (array)$value) : [$single];
        ?>
        <div <?= $wrapperAttrs ?>>
            <fieldset<?= $isChecklist
                ? $groupAttr
                : ' role="radiogroup" aria-labelledby="' . h($id) . '-legend"' . $describedByAttr
                    . ($required ? ' aria-required="true"' : '') ?>>
                <legend class="form-label fs-6" id="<?= h($id) ?>-legend"><?= $labelHtml ?></legend>
                <?php $i = 0;
                foreach ($items as $itemValue => $itemLabel) :
                    $itemId = $id . '-' . $i++;
                    ?>
                    <div class="form-check<?= $type === 'yes_no' ? ' form-check-inline' : '' ?>">
                        <input class="form-check-input<?= $invalid ?>" type="<?= $isChecklist ? 'checkbox' : 'radio' ?>"
                            id="<?= h($itemId) ?>" name="<?= h($name . ($isChecklist ? '[]' : '')) ?>"
                            value="<?= h((string)$itemValue) ?>" data-answer-for="<?= h($key) ?>"
                            <?= in_array((string)$itemValue, $selected, true) ? ' checked' : '' ?>
                            <?= !$isChecklist ? $requiredAttr : '' ?>
                            <?= $choiceErrorAttr . ($isChecklist && $messages ? ' aria-invalid="true"' : '') ?>>
                        <label class="form-check-label" for="<?= h($itemId) ?>"><?= h($itemLabel) ?></label>
                    </div>
                <?php endforeach; ?>
                <?= $extras() ?>
            </fieldset>
        </div>
        <?php
        break;

    case 'attestation':
        ?>
        <div <?= $wrapperAttrs ?>>
            <div class="form-check">
                <input type="hidden" name="<?= h($name) ?>" value="0">
                <input class="form-check-input<?= $invalid ?>" type="checkbox" id="<?= h($id) ?>"
                    name="<?= h($name) ?>" value="1" data-answer-for="<?= h($key) ?>"
                    <?= $value ? ' checked' : '' ?> required<?= $describedByAttr ?>>
                <label class="form-check-label" for="<?= h($id) ?>">
                    <?= nl2br(h((string)($field['statement'] ?? ''))) . $requiredText ?>
                </label>
            </div>
            <?= $extras() ?>
        </div>
        <?php
        break;

    case 'member':
    case 'gathering':
        $url = $type === 'member' ? $this->Url->build('/members/auto-complete') : $gatheringSearchUrl;
        $ownBranchOnly = $type === 'gathering' && !empty($field['filter']['same_branch']);
        if ($ownBranchOnly && $url !== null && $reportBranchId !== null) {
            // The picker offers only gatherings of the report's branch, as the server checks.
            $url .= (str_contains($url, '?') ? '&' : '?') . 'branch=' . (int)$reportBranchId;
        }
        ?>
        <div <?= $wrapperAttrs ?>>
            <?php if ($url === null) : ?>
                <label class="form-label" for="<?= h($id) ?>"><?= $labelHtml ?></label>
                <input type="text" class="form-control" id="<?= h($id) ?>" disabled
                    value="<?= h(__('Gathering search is available when the report is filed.')) ?>">
            <?php else :
                echo $this->element('autoCompleteControl', [
                    'Form' => $this->Form,
                    'inputField' => 'pickers__' . $key,
                    'resultField' => 'answers.' . $key,
                    'url' => $url,
                    'label' => $pickerLabel,
                    'required' => $required,
                    'allowOtherValues' => false,
                    'minLength' => $type === 'member' ? 3 : 2,
                    'additionalAttrs' => ['id' => $id, 'data-answer-picker' => $key] + $pickerAttrs,
                ]);
            endif; ?>
            <?= $extras() ?>
        </div>
        <?php
        break;

    case 'branch':
    case 'office':
    case 'activity':
        $data = [];
        foreach ($choices as $choiceId => $choiceName) {
            $data[(string)$choiceId] = $choiceName;
        }
        ?>
        <div <?= $wrapperAttrs ?>>
            <?= $this->element('comboBoxControl', [
                'Form' => $this->Form,
                'inputField' => 'pickers__' . $key,
                'resultField' => 'answers.' . $key,
                'data' => $data,
                'label' => $pickerLabel,
                'required' => $required,
                'allowOtherValues' => false,
                'additionalAttrs' => ['idPrefix' => $id, 'data-answer-picker' => $key] + $pickerAttrs,
            ]) ?>
            <?= $extras() ?>
        </div>
        <?php
        break;

    case 'table':
        $columns = array_values(array_filter((array)($field['columns'] ?? []), 'is_array'));
        $minRows = max(0, (int)($field['min_rows'] ?? 0));
        $maxRows = isset($field['max_rows']) ? (int)$field['max_rows'] : null;
        $rows = is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
        $rows = array_pad($rows, $minRows, []);
        $rowArgs = [
            'field' => $field, 'columns' => $columns, 'id' => $id, 'name' => $name, 'key' => $key,
            'idPrefix' => $idPrefix,
        ];
        ?>
        <div <?= $wrapperAttrs ?> data-min-rows="<?= $minRows ?>"
            <?= $maxRows !== null ? ' data-max-rows="' . $maxRows . '"' : '' ?>
            data-next-row="<?= count($rows) ?>"
            data-text-row="<?= h(__('Row {0}', '{n}')) ?>"
            data-text-cell="<?= h(__('{0}, row {1}', '{label}', '{n}')) ?>"
            data-text-remove="<?= h(__('Remove row {0}', '{n}')) ?>"
            data-text-added="<?= h(__('Row {0} added to {1}.', '{n}', $label)) ?>"
            data-text-removed="<?= h(__('Row {0} removed from {1}.', '{n}', $label)) ?>">
            <fieldset<?= $groupAttr ?>>
                <legend class="form-label fs-6"><?= $labelHtml ?></legend>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-2">
                        <thead>
                            <tr>
                                <th scope="col" class="text-nowrap"><?= h(__('Row')) ?></th>
                                <?php foreach ($columns as $column) : ?>
                                    <th scope="col">
                                        <?= h($column['label'] ?? '') ?>
                                        <?php if (!empty($column['required'])) : ?>
                                            <span class="reports-required"><?= h(__('(required)')) ?></span>
                                        <?php endif; ?>
                                    </th>
                                <?php endforeach; ?>
                                <th scope="col"><span class="visually-hidden"><?= h(__('Actions')) ?></span></th>
                            </tr>
                        </thead>
                        <tbody data-reports-form-rows>
                            <?php foreach ($rows as $index => $row) : ?>
                                <?= $this->element('Reports.form_table_row', $rowArgs + [
                                    'row' => (string)$index,
                                    'number' => (string)($index + 1),
                                    'values' => $row,
                                    'cellMessages' => $cellMessages[$index] ?? [],
                                ]) ?>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <template data-reports-form-row-template>
                    <?= $this->element('Reports.form_table_row', $rowArgs + [
                        'row' => '__ROW__',
                        'number' => '__NUMBER__',
                        'values' => [],
                    ]) ?>
                </template>
                <p class="form-text mb-2" data-reports-form-empty<?= $rows ? ' hidden' : '' ?>>
                    <?= h(__('No rows yet.')) ?>
                </p>
                <button type="button" class="btn btn-outline-secondary btn-sm" id="<?= h($id) ?>-add"
                    data-action="reports-form#addRow" data-reports-form-add-row<?= $choiceErrorAttr ?>>
                    <?= h(__('Add row to {0}', $label)) ?>
                </button>
                <?= $extras() ?>
            </fieldset>
        </div>
        <?php
        break;

    default:
        ?>
        <p class="text-danger" data-field-key="<?= h($key) ?>">
            <?= h(__(
                'This question uses a type that can\'t be shown ({0}).',
                FormSchema::TYPE_LABELS[$type] ?? $type,
            )) ?>
        </p>
        <?php
}
