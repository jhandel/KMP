<?php
declare(strict_types=1);

/**
 * Choose the branch that sponsors one activity at a gathering.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\Gathering $gathering
 * @var \App\Model\Entity\GatheringActivity $activity
 * @var \App\Model\Entity\GatheringsGatheringActivity $link
 * @var array<int, string> $branches
 * @var array<string, mixed> $backUrl
 */

$this->extend('/layout/TwitterBootstrap/dashboard');

$title = __('Sponsoring branch');
echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . $title . ' - ' . h($activity->name);
$this->KMP->endBlock();
?>

<div class="gatherings form content">
    <?= $this->Form->create(null) ?>
    <fieldset>
        <legend>
            <?= $this->Html->link(
                '<kmp-icon name="arrow-left" aria-hidden="true"></kmp-icon><span class="visually-hidden">'
                    . __('Back to the gathering') . '</span>',
                $backUrl,
                ['escape' => false, 'class' => 'btn btn-sm btn-outline-secondary me-2'],
            ) ?>
            <?= h($title) ?>: <?= h($activity->name) ?>, <?= h($gathering->name) ?>
        </legend>

        <p>
            <?= __(
                'Choose the group that runs this activity at the gathering, when it is not the host. Reports '
                    . 'after the gathering go to that group\'s officers, so a visiting marshal\'s report reaches '
                    . 'the right office.',
            ) ?>
        </p>

        <?= $this->Form->control('sponsoring_branch_id', [
            'label' => __('Branch that runs it'),
            'type' => 'select',
            'options' => $branches,
            'empty' => __('The host branch ({0})', $gathering->branch->name ?? __('host')),
            'value' => $link->sponsoring_branch_id,
            'help' => __(
                'You can name a branch only where you can arrange this activity yourself. Otherwise ask an '
                    . 'officer of that branch to name it.',
            ),
        ]) ?>
    </fieldset>
    <div class="d-flex gap-2">
        <?= $this->Form->button(__('Save sponsoring branch'), ['class' => 'btn btn-primary']) ?>
        <?= $this->Html->link(__('Cancel'), $backUrl, ['class' => 'btn btn-outline-secondary']) ?>
    </div>
    <?= $this->Form->end() ?>
</div>
