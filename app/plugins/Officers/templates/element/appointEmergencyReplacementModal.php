<?php
declare(strict_types=1);

/**
 * Appoint the Emergency Replacement (ER) of the office on the clicked officer row.
 *
 * @var \App\View\AppView $this
 */

$url = $this->Url->build([
    'controller' => 'Officers',
    'action' => 'AutoComplete',
    'plugin' => 'Officers',
]);
echo $this->Form->create(null, [
    'id' => 'appoint_er__form',
    'url' => ['controller' => 'Officers', 'action' => 'appointEmergencyReplacement'],
    'data-controller' => 'officers-emergency-replacement',
    'data-officers-emergency-replacement-outlet-btn-outlet' => '.appoint-er-btn',
]);
echo $this->Modal->create(__('Appoint Emergency Replacement'), [
    'id' => 'appointEmergencyReplacementModal',
    'close' => true,
    'form' => true,
]);
echo $this->Form->hidden('office_id', [
    'id' => 'appoint_er__office_id',
    'data-officers-emergency-replacement-target' => 'officeId',
]);
echo $this->Form->hidden('branch_id', [
    'id' => 'appoint_er__branch_id',
    'data-officers-emergency-replacement-target' => 'branchId',
]);
?>
<p class="mb-2">
    <span class="fw-semibold"><?= __('Office') ?>:</span>
    <span data-officers-emergency-replacement-target="officeName"></span>,
    <span data-officers-emergency-replacement-target="branchName"></span>
</p>
<div class="alert alert-info border-start border-info border-4 py-2" role="note">
    <?= __(
        'The Emergency Replacement (ER) gets this office\'s access and warrant, '
        . 'and the current officer stays in office. If the office already has an ER here, they are replaced.',
    ) ?>
</div>
<fieldset class="border rounded-3 bg-white shadow-sm p-3">
    <legend class="float-none w-auto px-2 fs-6 fw-semibold mb-3">
        <kmp-icon name="user-plus" class="text-primary me-1" aria-hidden="true"></kmp-icon>
        <?= __('Emergency Replacement & Term') ?>
    </legend>
    <?php
    echo $this->KMP->autoCompleteControl(
        $this->Form,
        'sca_name',
        'member_id',
        $url,
        __('Emergency Replacement'),
        true,
        false,
        3,
        [
            'id' => 'appoint-er-assignee',
            'data-officers-emergency-replacement-target' => 'assignee',
            'data-action' => 'change->officers-emergency-replacement#checkReadyToSubmit',
        ],
    );
    ?>
    <div class="row g-3">
        <div class="col-12 col-md-6">
            <?= $this->Form->control('start_on', [
                'type' => 'date',
                'id' => 'appoint_er__start_on',
                'label' => __('Start Date'),
                'required' => false,
                'help' => __('Leave blank for today.'),
            ]) ?>
        </div>
        <div class="col-12 col-md-6">
            <?= $this->Form->control('end_on', [
                'type' => 'date',
                'id' => 'appoint_er__end_on',
                'label' => __('End Date (optional)'),
                'required' => false,
            ]) ?>
        </div>
    </div>
    <?= $this->Form->control('email_address', [
        'type' => 'email',
        'id' => 'appoint_er__email_address',
        'label' => __('Email Address (optional)'),
        'required' => false,
    ]) ?>
</fieldset>
<?php
echo $this->Modal->end([
    $this->Form->button(__('Appoint'), [
        'class' => 'btn btn-primary',
        'data-officers-emergency-replacement-target' => 'submitBtn',
    ]),
    $this->Form->button(__('Close'), [
        'data-bs-dismiss' => 'modal',
        'type' => 'button',
    ]),
]);
echo $this->Form->end();
