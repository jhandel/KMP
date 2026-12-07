<?php
declare(strict_types=1);

/**
 * One row of a table question. The row template uses `__ROW__` (name index) and `__NUMBER__`
 * (position shown to people); the `reports-form` controller replaces both.
 *
 * @var \App\View\AppView $this
 * @var array<string, mixed> $field Table field.
 * @var list<array<string, mixed>> $columns Table columns.
 * @var string $id Control id of the table question.
 * @var string $name Input name of the table question.
 * @var string $key Field key.
 * @var string $row Row index used in names and ids.
 * @var string $number Row position shown to people.
 * @var array<string, mixed> $values Answers in this row by column key.
 * @var string $idPrefix Prefix that keeps control ids unique on the page.
 * @var array<string, list<string>>|null $cellMessages Problems in this row by column key.
 */

use Reports\Services\FilingControls;

$cellMessages ??= [];
$rowLabel = __('Row {0}', $number);
?>
<tr data-reports-form-row>
    <th scope="row" class="text-nowrap" data-reports-form-row-number><?= h($rowLabel) ?></th>
    <?php foreach ($columns as $column) :
        $columnKey = (string)($column['key'] ?? '');
        $columnLabel = (string)($column['label'] ?? '');
        $columnType = (string)($column['type'] ?? 'text');
        $cellId = FilingControls::cellId($idPrefix, $key, $row, $columnKey);
        $problems = $cellMessages[$columnKey] ?? [];
        $cellErrorId = $problems ? $cellId . '-error' : null;
        $cellErrorAttr = $cellErrorId !== null
            ? ' aria-invalid="true" aria-describedby="' . h($cellErrorId) . '"'
            : '';
        $cellInvalid = $problems ? ' is-invalid' : '';
        $cellName = $name . '[' . $row . '][' . $columnKey . ']';
        $cellLabel = __('{0}, row {1}', $columnLabel, $number);
        $required = !empty($column['required']) ? ' required' : '';
        $current = $values[$columnKey] ?? null;
        $scalar = is_scalar($current) ? (string)$current : '';
        ?>
        <td data-column-label="<?= h($columnLabel) ?>">
            <?php if ($columnType === 'member') : ?>
                <?= $this->element('autoCompleteControl', [
                    'Form' => $this->Form,
                    'inputField' => 'pickers__' . $key . '.' . $row . '.' . $columnKey,
                    'resultField' => 'answers.' . $key . '.' . $row . '.' . $columnKey,
                    'url' => $this->Url->build('/members/auto-complete'),
                    'label' => $cellLabel,
                    'required' => $required !== '',
                    'allowOtherValues' => false,
                    'minLength' => 3,
                    'additionalAttrs' => [
                        'id' => $cellId,
                        'class' => 'reports-cell-picker mb-0',
                        'describedBy' => (string)$cellErrorId,
                        'invalid' => (bool)$problems,
                    ],
                ]) ?>
            <?php else : ?>
                <label class="visually-hidden" for="<?= h($cellId) ?>"><?= h($cellLabel) ?></label>
                <?php if ($columnType === 'select' || $columnType === 'yes_no') :
                    $options = $columnType === 'yes_no'
                        ? ['1' => __('Yes'), '0' => __('No')]
                        : array_combine(
                            array_values(array_filter((array)($column['options'] ?? []), 'is_string')),
                            array_values(array_filter((array)($column['options'] ?? []), 'is_string')),
                        );
                    ?>
                    <select class="form-select form-select-sm<?= $cellInvalid ?>" id="<?= h($cellId) ?>"
                        name="<?= h($cellName) ?>"<?= $required . $cellErrorAttr ?>>
                        <option value=""><?= h(__('Choose…')) ?></option>
                        <?php foreach ($options as $optionValue => $optionLabel) : ?>
                            <option value="<?= h((string)$optionValue) ?>"<?= (string)$optionValue === $scalar
                                ? ' selected' : '' ?>><?= h($optionLabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php else : ?>
                    <?php $inputType = in_array($columnType, ['number', 'date'], true) ? $columnType : 'text'; ?>
                    <input class="form-control form-control-sm<?= $cellInvalid ?>" type="<?= h($inputType) ?>"
                        id="<?= h($cellId) ?>" name="<?= h($cellName) ?>" value="<?= h($scalar) ?>"
                        <?= $columnType === 'number' ? ' step="any"' : '' ?><?= $required . $cellErrorAttr ?>>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($cellErrorId !== null) : ?>
                <div class="invalid-feedback d-block" id="<?= h($cellErrorId) ?>">
                    <?= implode('<br>', array_map('h', $problems)) ?>
                </div>
            <?php endif; ?>
        </td>
    <?php endforeach; ?>
    <td class="text-end">
        <button type="button" class="btn btn-outline-danger btn-sm" data-action="reports-form#removeRow"
            data-reports-form-remove-row><?= h(__('Remove row {0}', $number)) ?></button>
    </td>
</tr>
