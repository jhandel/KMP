<?php
declare(strict_types=1);

/**
 * Promote the Emergency Replacement (ER) on the clicked officer row to primary officer.
 *
 * @var \App\View\AppView $this
 */

echo $this->Form->create(null, [
    'id' => 'promote_er__form',
    'url' => ['controller' => 'Officers', 'action' => 'promoteEmergencyReplacement'],
    'data-controller' => 'officers-emergency-replacement',
    'data-officers-emergency-replacement-outlet-btn-outlet' => '.promote-er-btn',
]);
echo $this->Modal->create(__('Promote Emergency Replacement'), [
    'id' => 'promoteEmergencyReplacementModal',
    'close' => true,
    'form' => true,
]);
echo $this->Form->hidden('id', ['id' => 'promote_er__id', 'data-officers-emergency-replacement-target' => 'id']);
?>
<p>
    <?= __('Make {0} the {1}.', [
        '<span class="fw-semibold" data-officers-emergency-replacement-target="memberName"></span>',
        '<span class="fw-semibold" data-officers-emergency-replacement-target="officeName"></span>',
    ]) ?>
</p>
<div class="alert alert-warning border-start border-warning border-4 py-2" role="note">
    <?= __(
        'This is a normal hire: the current officer is replaced from the start date, '
        . 'and the Emergency Replacement assignment ends.',
    ) ?>
</div>
<fieldset class="border rounded-3 bg-white shadow-sm p-3">
    <legend class="float-none w-auto px-2 fs-6 fw-semibold mb-3">
        <kmp-icon name="calendar" class="text-primary me-1" aria-hidden="true"></kmp-icon>
        <?= __('Term') ?>
    </legend>
    <div class="row g-3">
        <div class="col-12 col-md-6">
            <?= $this->Form->control('start_on', [
                'type' => 'date',
                'id' => 'promote_er__start_on',
                'label' => __('Start Date'),
                'required' => false,
                'help' => __('Leave blank for today.'),
            ]) ?>
        </div>
        <div class="col-12 col-md-6">
            <?= $this->Form->control('end_on', [
                'type' => 'date',
                'id' => 'promote_er__end_on',
                'label' => __('End Date (optional)'),
                'required' => false,
            ]) ?>
        </div>
    </div>
</fieldset>
<?php
echo $this->Modal->end([
    $this->Form->button(__('Promote'), [
        'class' => 'btn btn-primary',
        'data-officers-emergency-replacement-target' => 'submitBtn',
    ]),
    $this->Form->button(__('Close'), [
        'data-bs-dismiss' => 'modal',
        'type' => 'button',
    ]),
]);
echo $this->Form->end();
