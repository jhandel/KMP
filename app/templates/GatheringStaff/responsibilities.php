<?php
declare(strict_types=1);

/**
 * Choose what one gathering staff member is responsible for.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\GatheringStaff $staff
 * @var array{activities: list<\App\Model\Entity\GatheringsGatheringActivity>, scheduled: list<\App\Model\Entity\GatheringScheduledActivity>} $choices
 * @var list<int> $chosenLinks
 * @var list<int> $chosenScheduled
 * @var array<string, mixed> $backUrl
 */

$this->extend('/layout/TwitterBootstrap/dashboard');

$title = __('Responsible for');
echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . $title . ' - ' . h($staff->display_name);
$this->KMP->endBlock();
$gathering = $staff->gathering;
?>

<div class="gatherings form content">
    <?= $this->Form->create(null) ?>
    <h3>
        <?= $this->Html->link(
            '<kmp-icon name="arrow-left" aria-hidden="true"></kmp-icon><span class="visually-hidden">'
                . __('Back to the gathering') . '</span>',
            $backUrl,
            ['escape' => false, 'class' => 'btn btn-sm btn-outline-secondary me-2'],
        ) ?>
        <?= h($title) ?>: <?= h($staff->display_name) ?>
    </h3>
    <p>
        <?= __(
            'Choose the activities and scheduled entries {0} runs at {1}. Reports expected after the gathering '
                . 'go to the staff responsible for them, so they get the to-do and can file the report.',
            h($staff->display_name),
            h($gathering->name),
        ) ?>
    </p>
    <?php if ($staff->member_id === null) : ?>
        <div class="alert alert-warning" role="note">
            <?= __(
                'This staff entry is not linked to a member account, so it can\'t get a to-do or file a report. '
                    . 'Reports for what it is responsible for go to the office instead.',
            ) ?>
        </div>
    <?php endif; ?>

    <fieldset class="mb-3">
        <legend class="fs-5"><?= __('Activities') ?></legend>
        <?php if ($choices['activities'] === []) : ?>
            <p class="text-body-secondary"><?= __('The gathering has no activities yet.') ?></p>
        <?php endif; ?>
        <?php foreach ($choices['activities'] as $link) : ?>
            <?php $inputId = 'responsible-activity-' . (int)$link->id; ?>
            <div class="form-check">
                <input class="form-check-input" type="checkbox" name="activity_link_ids[]"
                    id="<?= h($inputId) ?>" value="<?= (int)$link->id ?>"
                    <?= in_array((int)$link->id, $chosenLinks, true) ? 'checked' : '' ?>>
                <label class="form-check-label" for="<?= h($inputId) ?>">
                    <?= h($link->gathering_activity->name ?? __('Activity')) ?>
                </label>
            </div>
        <?php endforeach; ?>
    </fieldset>

    <fieldset class="mb-3">
        <legend class="fs-5"><?= __('Scheduled entries') ?></legend>
        <?php if ($choices['scheduled'] === []) : ?>
            <p class="text-body-secondary"><?= __('The schedule has no entries for an activity yet.') ?></p>
        <?php endif; ?>
        <?php foreach ($choices['scheduled'] as $entry) : ?>
            <?php $inputId = 'responsible-scheduled-' . (int)$entry->id; ?>
            <div class="form-check">
                <input class="form-check-input" type="checkbox" name="scheduled_ids[]"
                    id="<?= h($inputId) ?>" value="<?= (int)$entry->id ?>"
                    <?= in_array((int)$entry->id, $chosenScheduled, true) ? 'checked' : '' ?>>
                <label class="form-check-label" for="<?= h($inputId) ?>">
                    <?= h($entry->display_title) ?>
                    <span class="text-body-secondary">
                        (<?= h($entry->gathering_activity->name ?? '') ?>,
                        <?= h($this->Timezone->format(
                            $entry->start_datetime,
                            'D j M, g:i A',
                            false,
                            null,
                            $gathering,
                        )) ?>)
                    </span>
                </label>
            </div>
        <?php endforeach; ?>
    </fieldset>

    <div class="d-flex gap-2">
        <?= $this->Form->button(__('Save what they are responsible for'), ['class' => 'btn btn-primary']) ?>
        <?= $this->Html->link(__('Cancel'), $backUrl, ['class' => 'btn btn-outline-secondary']) ?>
    </div>
    <?= $this->Form->end() ?>
</div>
