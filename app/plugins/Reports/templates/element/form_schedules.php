<?php
declare(strict_types=1);

/**
 * The designer's "When it's due" tab: a form's schedules with the report each would open now.
 *
 * @var \App\View\AppView $this
 * @var \Reports\Model\Entity\Form $form
 * @var list<array{schedule: \Reports\Model\Entity\Schedule, current: array<string, mixed>|null}> $schedules
 * @var bool $canEdit
 */

use Reports\Model\Entity\Schedule;

$periodLabel = function (?array $period): string {
    if ($period === null) {
        return __('None open yet');
    }

    return __(
        '{0} to {1}, due {2}',
        $period['period_start']->format('j M Y'),
        $period['period_end']->format('j M Y'),
        $period['due_on']->format('j M Y'),
    );
};
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
    <h2 class="h5 mb-0"><?= __('Schedules') ?></h2>
    <?php if ($canEdit) : ?>
        <?= $this->Html->link(__('Add a schedule'), ['controller' => 'Schedules', 'action' => 'add', $form->id], [
            'class' => 'btn btn-outline-primary btn-sm',
        ]) ?>
    <?php endif; ?>
</div>
<p class="text-body-secondary">
    <?= __('A schedule makes this report due from an office at every branch where the office is held. '
        . 'Officers see it on their Reports page once it opens.') ?>
</p>

<?php if ($schedules === []) : ?>
    <p><?= __('No schedules yet: this form is not due from any office.') ?></p>
<?php else : ?>
    <div class="table-responsive">
        <table class="table table-sm align-middle">
            <caption class="visually-hidden"><?= __('Schedules of {0}', h($form->name)) ?></caption>
            <thead>
                <tr>
                    <th scope="col"><?= __('Office') ?></th>
                    <th scope="col"><?= __('How often') ?></th>
                    <th scope="col"><?= __('Who else may file') ?></th>
                    <th scope="col"><?= __('Report open now') ?></th>
                    <?php if ($canEdit) : ?>
                        <th scope="col"><span class="visually-hidden"><?= __('Actions') ?></span></th>
                    <?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($schedules as $row) :
                    $schedule = $row['schedule']; ?>
                    <tr>
                        <td>
                            <?= h($schedule->office?->name) ?>
                            <?php if (!$schedule->active) : ?>
                                <span class="badge text-bg-secondary"><?= __('Inactive') ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?= h(Schedule::CADENCES[$schedule->cadence] ?? $schedule->cadence) ?>,
                            <?= __('due {0} days after the period', $schedule->due_offset_days) ?>
                        </td>
                        <td>
                            <?php $policy = $schedule->stand_in_policy; ?>
                            <?= h(Schedule::STAND_IN_POLICIES[$policy] ?? $policy) ?>
                            <?php if ($schedule->allow_deputies) : ?>
                                <div class="small text-body-secondary"><?= __('Deputies may file') ?></div>
                            <?php endif; ?>
                        </td>
                        <td><?= h($periodLabel($row['current'])) ?></td>
                        <?php if ($canEdit) : ?>
                            <td class="text-end text-nowrap">
                                <?= $this->Html->link(
                                    __('Edit'),
                                    ['controller' => 'Schedules', 'action' => 'edit', $schedule->id],
                                    [
                                        'class' => 'btn btn-outline-secondary btn-sm',
                                        'aria-label' => __('Edit the {0} schedule', $schedule->office?->name),
                                    ],
                                ) ?>
                                <?= $this->Form->postLink(
                                    __('Remove'),
                                    ['controller' => 'Schedules', 'action' => 'delete', $schedule->id],
                                    [
                                        'class' => 'btn btn-outline-danger btn-sm',
                                        'confirm' => __(
                                            'Remove the {0} schedule? Reports already created are kept.',
                                            $schedule->office?->name,
                                        ),
                                        'aria-label' => __('Remove the {0} schedule', $schedule->office?->name),
                                    ],
                                ) ?>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
