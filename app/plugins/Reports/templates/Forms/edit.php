<?php
declare(strict_types=1);

/**
 * Change a report form's details.
 *
 * @var \App\View\AppView $this
 * @var \Reports\Model\Entity\Form $form
 * @var array<int, string> $departments
 */

$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . __('Edit Report Form Details');
$this->KMP->endBlock();
?>

<div class="reports form content">
    <?= $this->Form->create($form) ?>
    <fieldset>
        <legend>
            <?= $this->element('backButton') ?>
            <?= __('Edit details of {0}', h($form->getOriginal('name'))) ?>
        </legend>
        <?= $this->element('Reports.form_details_fields', ['departments' => $departments]) ?>
    </fieldset>
    <div class="text-end">
        <?= $this->Html->link(
            __('Cancel'),
            ['action' => 'view', $form->id],
            ['class' => 'btn btn-outline-secondary'],
        ) ?>
        <?= $this->Form->button(__('Save details'), ['class' => 'btn-primary']) ?>
    </div>
    <?= $this->Form->end() ?>
</div>
