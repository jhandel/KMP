<?php
declare(strict_types=1);

/**
 * Create a report form.
 *
 * @var \App\View\AppView $this
 * @var \Reports\Model\Entity\Form $form
 * @var array<int, string> $departments
 */

$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . __('Add Report Form');
$this->KMP->endBlock();
?>

<div class="reports form content">
    <?php if ($departments === []) : ?>
        <h3><?= $this->element('backButton') ?> <?= __('Add Report Form') ?></h3>
        <div class="alert alert-info" role="status">
            <?= __('You can add forms for departments you head at the kingdom. You don\'t currently head '
                . 'a department, so ask someone with a kingdom-wide grant to add the form.') ?>
        </div>
    <?php else : ?>
        <?= $this->Form->create($form) ?>
        <fieldset>
            <legend><?= $this->element('backButton') ?> <?= __('Add Report Form') ?></legend>
            <?= $this->element('Reports.form_details_fields', ['departments' => $departments]) ?>
        </fieldset>
        <div class="text-end">
            <?= $this->Form->button(__('Create form'), ['class' => 'btn-primary']) ?>
        </div>
        <?= $this->Form->end() ?>
    <?php endif; ?>
</div>
