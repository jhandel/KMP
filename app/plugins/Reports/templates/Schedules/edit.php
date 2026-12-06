<?php
declare(strict_types=1);

/**
 * Add or change one schedule of a report form.
 *
 * @var \App\View\AppView $this
 * @var \Reports\Model\Entity\Form $form
 * @var \Reports\Model\Entity\Schedule $schedule
 * @var array<int, string> $offices
 * @var array<string, string> $cadences
 * @var array<string, string> $standInPolicies
 */

$this->extend('/layout/TwitterBootstrap/dashboard');

$title = $schedule->isNew() ? __('Add a schedule') : __('Edit schedule');
echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . $title . ' - ' . h($form->name);
$this->KMP->endBlock();

$months = [];
for ($m = 1; $m <= 12; $m++) {
    $months[$m] = date('F', mktime(0, 0, 0, $m, 1));
}
?>

<div class="reports form content">
    <?= $this->Form->create($schedule) ?>
    <fieldset>
        <legend>
            <?= $this->element('backButton') ?>
            <?= h($title) ?>: <?= h($form->name) ?>
        </legend>

        <?= $this->Form->control('office_id', [
            'label' => __('Office that files it'),
            'type' => 'select',
            'options' => $offices,
            'empty' => __('Choose an office'),
            'help' => __('The report is due at every branch where this office is held.'),
        ]) ?>

        <div class="row">
            <div class="col-md-6">
                <?= $this->Form->control('cadence', [
                    'label' => __('How often'),
                    'type' => 'select',
                    'options' => $cadences,
                ]) ?>
            </div>
            <div class="col-md-6">
                <?= $this->Form->control('period_anchor_month', [
                    'label' => __('First period starts in'),
                    'type' => 'select',
                    'options' => $months,
                    'help' => __('For quarterly, half-yearly and annual reports. '
                        . 'Quarters starting in December run Dec–Feb, Mar–May and so on.'),
                ]) ?>
            </div>
        </div>

        <div class="row">
            <div class="col-md-6">
                <?= $this->Form->control('due_offset_days', [
                    'label' => __('Due this many days after the period ends'),
                    'type' => 'number',
                    'min' => 0,
                    'max' => 90,
                ]) ?>
            </div>
            <div class="col-md-6">
                <?= $this->Form->control('todo_lead_days', [
                    'label' => __('Can be filed this many days before it is due'),
                    'type' => 'number',
                    'min' => 0,
                    'max' => 120,
                ]) ?>
            </div>
        </div>

        <?= $this->Form->control('stand_in_policy', [
            'label' => __('Who else may file when the office is empty'),
            'type' => 'select',
            'options' => $standInPolicies,
            'help' => __('The officer, their Emergency Replacement (ER) and anyone who held the office during '
                . 'the period can always file. Officers above the office can always return a report.'),
        ]) ?>

        <?= $this->Form->control('allow_deputies', [
            'label' => __('Deputies of the office may file it'),
            'type' => 'checkbox',
        ]) ?>
        <?= $this->Form->control('active', [
            'label' => __('Active'),
            'type' => 'checkbox',
            'help' => __('An inactive schedule creates no new reports. Reports already created are kept.'),
        ]) ?>
    </fieldset>
    <div class="text-end">
        <?= $this->Html->link(
            __('Cancel'),
            ['controller' => 'Forms', 'action' => 'view', $form->id, '?' => ['tab' => 'schedules']],
            ['class' => 'btn btn-outline-secondary'],
        ) ?>
        <?= $this->Form->button(__('Save schedule'), ['class' => 'btn-primary']) ?>
    </div>
    <?= $this->Form->end() ?>
</div>
