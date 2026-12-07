<?php
declare(strict_types=1);

/**
 * Import a report form file: the upload step.
 *
 * @var \App\View\AppView $this
 */

$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . __('Import a Report Form');
$this->KMP->endBlock();
?>

<div class="reports form content">
    <?= $this->Form->create(null, ['type' => 'file']) ?>
    <?= $this->Form->hidden('step', ['value' => 'upload']) ?>
    <fieldset>
        <legend><?= $this->element('backButton') ?> <?= __('Import a Report Form') ?></legend>
        <p>
            <?= __('Import a form another kingdom exported, or a template file. Offices, departments and activities '
                . 'are matched by name; next you choose this kingdom\'s record for anything that isn\'t found. '
                . 'The form arrives as a draft for you to review and publish.') ?>
        </p>
        <?= $this->Form->control('document_file', [
            'type' => 'file',
            'label' => __('Report form file'),
            'accept' => '.json,application/json',
            'aria-describedby' => 'document-file-help',
        ]) ?>
        <div class="form-text mb-3" id="document-file-help">
            <?= __('A .json file from Export on a form\'s Versions tab.') ?>
        </div>
        <?= $this->Form->control('document_text', [
            'type' => 'textarea',
            'label' => __('Or paste the file\'s contents'),
            'rows' => 6,
            'class' => 'font-monospace',
            'required' => false,
        ]) ?>
    </fieldset>
    <div class="d-flex justify-content-between flex-wrap gap-2">
        <?= $this->Html->link(__('Start from a template instead'), ['action' => 'templates']) ?>
        <?= $this->Form->button(__('Continue'), ['class' => 'btn-primary']) ?>
    </div>
    <?= $this->Form->end() ?>
</div>
