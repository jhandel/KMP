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
 */

use Reports\Services\FormSchema;

$selectedLabel ??= null;
$key = (string)($field['key'] ?? '');
$type = (string)($field['type'] ?? '');
$id = $idPrefix . '-' . str_replace('_', '-', $key);
$name = 'answers[' . $key . ']';
$required = !empty($field['required']) || $type === 'attestation';
$sensitive = !empty($field['sensitive']);
$label = (string)($field['label'] ?? '');
$help = trim((string)($field['help'] ?? ''));
$helpId = $help !== '' ? $id . '-help' : null;
$sensitiveId = $sensitive ? $id . '-sensitive' : null;
$errorId = $messages ? $id . '-error' : null;
$describedBy = implode(' ', array_filter([$helpId, $sensitiveId, $errorId]));
$describedByAttr = $describedBy !== '' ? ' aria-describedby="' . h($describedBy) . '"' : '';
$describedByAttr .= $messages ? ' aria-invalid="true"' : '';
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
            <fieldset<?= $describedByAttr ?>>
                <legend class="form-label fs-6"><?= $labelHtml ?></legend>
                <?php $i = 0;
                foreach ($items as $itemValue => $itemLabel) :
                    $itemId = $id . '-' . $i++;
                    ?>
                    <div class="form-check<?= $type === 'yes_no' ? ' form-check-inline' : '' ?>">
                        <input class="form-check-input<?= $invalid ?>" type="<?= $isChecklist ? 'checkbox' : 'radio' ?>"
                            id="<?= h($itemId) ?>" name="<?= h($name . ($isChecklist ? '[]' : '')) ?>"
                            value="<?= h((string)$itemValue) ?>" data-answer-for="<?= h($key) ?>"
                            <?= in_array((string)$itemValue, $selected, true) ? ' checked' : '' ?>
                            <?= !$isChecklist ? $requiredAttr : '' ?>>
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
                'additionalAttrs' => [
                    'idPrefix' => $id,
                    'data-answer-picker' => $key,
                    'describedBy' => $describedBy,
                ] + $pickerAttrs,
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
        $rowArgs = ['field' => $field, 'columns' => $columns, 'id' => $id, 'name' => $name, 'key' => $key];
        ?>
        <div <?= $wrapperAttrs ?> data-min-rows="<?= $minRows ?>"
            <?= $maxRows !== null ? ' data-max-rows="' . $maxRows . '"' : '' ?>
            data-next-row="<?= count($rows) ?>"
            data-text-row="<?= h(__('Row {0}', '{n}')) ?>"
            data-text-cell="<?= h(__('{0}, row {1}', '{label}', '{n}')) ?>"
            data-text-remove="<?= h(__('Remove row {0}', '{n}')) ?>"
            data-text-added="<?= h(__('Row {0} added to {1}.', '{n}', $label)) ?>"
            data-text-removed="<?= h(__('Row {0} removed from {1}.', '{n}', $label)) ?>">
            <fieldset<?= $describedByAttr ?>>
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
                <button type="button" class="btn btn-outline-secondary btn-sm" data-action="reports-form#addRow"
                    data-reports-form-add-row>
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
