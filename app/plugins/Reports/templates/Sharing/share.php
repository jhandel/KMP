<?php
declare(strict_types=1);

/**
 * Submit a report form to the platform template library for consideration.
 *
 * @var \App\View\AppView $this
 * @var \Reports\Model\Entity\Form $form
 */

$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . __('Share with other kingdoms') . ' - ' . h($form->name);
$this->KMP->endBlock();
?>

<div class="reports form content">
    <?= $this->Form->create(null) ?>
    <fieldset>
        <legend><?= $this->element('backButton') ?> <?= __('Share {0} with other kingdoms', h($form->name)) ?></legend>
        <p>
            <?= __('Version {0} goes to the platform admins, who decide whether to publish it as a template every '
                . 'kingdom can start from. Offices and activities are sent by name and fixed email addresses are '
                . 'left out. Your form doesn\'t change.', (int)$form->current_version?->version) ?>
        </p>
        <?= $this->Form->control('with_settings', [
            'type' => 'checkbox',
            'label' => __('Include who files it, who receives it, its schedules and its gathering triggers'),
            'checked' => true,
        ]) ?>
        <?= $this->Form->control('note', [
            'type' => 'textarea',
            'label' => __('Note for the platform admins'),
            'rows' => 3,
            'maxlength' => 2000,
            'required' => false,
            'aria-describedby' => 'share-note-help',
        ]) ?>
        <div class="form-text mb-3" id="share-note-help">
            <?= __('Optional. For example, what the form is for and how your kingdom uses it.') ?>
        </div>
    </fieldset>
    <div class="text-end">
        <?= $this->Form->button(__('Send for consideration'), ['class' => 'btn-primary']) ?>
    </div>
    <?= $this->Form->end() ?>
</div>
