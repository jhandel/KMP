<?php
declare(strict_types=1);

/**
 * Name, description, category and department inputs shared by add and edit.
 *
 * @var \App\View\AppView $this
 * @var array<int, string> $departments Departments the member may choose.
 */
?>
<?= $this->Form->control('name', ['label' => __('Name'), 'maxlength' => 255]) ?>
<?= $this->Form->control('department_id', [
    'label' => __('Owning department'),
    'type' => 'select',
    'options' => $departments,
    'empty' => __('Choose a department'),
    'help' => __('Members who head this department at the kingdom can edit the form.'),
]) ?>
<?= $this->Form->control('category', [
    'label' => __('Category'),
    'maxlength' => 100,
    'required' => false,
    'help' => __('Optional. Groups forms in lists, for example "Monthly" or "Martial".'),
]) ?>
<?= $this->Form->control('description', [
    'label' => __('Description'),
    'type' => 'textarea',
    'rows' => 3,
    'required' => false,
    'help' => __('Optional. Shown to filers above the questions.'),
]);
