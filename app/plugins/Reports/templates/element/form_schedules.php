<?php
declare(strict_types=1);

/**
 * The designer's "When it's due" tab: a form's schedules, the next periods each will open, the branches it
 * expects reports from, and branches excused from it.
 *
 * @var \App\View\AppView $this
 * @var \Reports\Model\Entity\Form $form
 * @var list<array{schedule: \Reports\Model\Entity\Schedule, current: array<string, mixed>|null, upcoming: list<array<string, mixed>>, branches: list<string>, warrantGap: bool}> $schedules
 * @var bool $canEdit
 * @var array<int, string> $sampleBranches Every branch, for the exemption picker.
 */

use Reports\Model\Entity\Schedule;
use Reports\Services\ReportPeriods;

$periods = new ReportPeriods();
$day = fn($date): string => $date->format('j M Y');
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
    <?= __('A schedule makes this report due from an office at every branch where the office is held, and at '
        . 'branches where it is required or was held recently when someone else may file. The officer and their '
        . 'ER get a to-do and emails when it opens, on reminder days and when it is overdue.') ?>
</p>

<?php if ($schedules === []) : ?>
    <p><?= __('No schedules yet: this form is not due from any office.') ?></p>
<?php endif; ?>

<?php foreach ($schedules as $row) :
    $schedule = $row['schedule'];
    $officeName = (string)$schedule->office?->name;
    $headingId = 'schedule-' . $schedule->id . '-heading';
    $reminders = array_values(array_filter((array)($schedule->reminder_days ?? []), 'is_int'));
    ?>
    <section class="card mb-3" aria-labelledby="<?= h($headingId) ?>">
        <div class="card-body">
            <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
                <div>
                    <h3 class="h6 mb-1" id="<?= h($headingId) ?>">
                        <?= h($officeName) ?>
                        <?php if (!$schedule->active) : ?>
                            <span class="badge text-bg-secondary"><?= __('Inactive') ?></span>
                        <?php endif; ?>
                    </h3>
                    <p class="small mb-0">
                        <?= h(Schedule::CADENCES[$schedule->cadence] ?? $schedule->cadence) ?>,
                        <?= __(
                            'due {0} days after the period ends, open {1} days before',
                            $schedule->due_offset_days,
                            $schedule->todo_lead_days,
                        ) ?>.
                        <?php $policy = $schedule->stand_in_policy; ?>
                        <?= __('Who else may file: {0}.', h(Schedule::STAND_IN_POLICIES[$policy] ?? $policy)) ?>
                        <?php if ($schedule->allow_deputies) : ?>
                            <?= __('Deputies may file.') ?>
                        <?php endif; ?>
                        <?php $notice = $schedule->upline_notice; ?>
                        <?= __(
                            'Higher offices hear about reports: {0}.',
                            h(Schedule::UPLINE_NOTICES[$notice] ?? $notice),
                        ) ?>
                    </p>
                </div>
                <?php if ($canEdit) : ?>
                    <div class="text-nowrap">
                        <?= $this->Html->link(
                            __('Edit'),
                            ['controller' => 'Schedules', 'action' => 'edit', $schedule->id],
                            [
                                'class' => 'btn btn-outline-secondary btn-sm',
                                'aria-label' => __('Edit the {0} schedule', $officeName),
                            ],
                        ) ?>
                        <?= $this->Form->postLink(
                            __('Remove'),
                            ['controller' => 'Schedules', 'action' => 'delete', $schedule->id],
                            [
                                'class' => 'btn btn-outline-danger btn-sm',
                                'confirm' => __(
                                    'Remove the {0} schedule? Reports already created are kept.',
                                    $officeName,
                                ),
                                'aria-label' => __('Remove the {0} schedule', $officeName),
                            ],
                        ) ?>
                    </div>
                <?php endif; ?>
            </div>

            <?php if ($row['warrantGap']) : ?>
                <div class="alert alert-warning mt-3 mb-0" role="status">
                    <?php $lastPeriod = $row['upcoming'] === [] ? null : end($row['upcoming']); ?>
                    <?= __(
                        'Warrant periods are only entered up to {0}. No reports are created for dates no warrant '
                        . 'period covers, so add the next warrant periods in time.',
                        $lastPeriod === null ? __('now') : $day($lastPeriod['period_end']),
                    ) ?>
                </div>
            <?php endif; ?>

            <div class="table-responsive mt-3">
                <table class="table table-sm mb-0">
                    <caption class="caption-top"><?= __('Next periods') ?></caption>
                    <thead>
                        <tr>
                            <th scope="col"><?= __('Period') ?></th>
                            <th scope="col"><?= __('Opens') ?></th>
                            <th scope="col"><?= __('Due') ?></th>
                            <th scope="col"><?= __('Reminders') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($row['upcoming'] === []) : ?>
                            <tr><td colspan="4"><?= __('No periods.') ?></td></tr>
                        <?php endif; ?>
                        <?php foreach ($row['upcoming'] as $period) :
                            $isCurrent = $row['current'] !== null
                                && $row['current']['period_start'] == $period['period_start'];
                            $reminderDates = array_map(
                                fn(int $d) => $day($period['due_on']->subDays($d)),
                                $reminders,
                            );
                            ?>
                            <tr>
                                <td>
                                    <?= h(ReportPeriods::label($period['period_start'], $period['period_end'])) ?>
                                    <?php if ($isCurrent) : ?>
                                        <span class="badge text-bg-primary"><?= __('Open now') ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><?= h($day($periods->localDate($period['opens_at']))) ?></td>
                                <td><?= h($day($period['due_on'])) ?></td>
                                <td>
                                    <?php if ($reminderDates === []) : ?>
                                        <span class="text-body-secondary"><?= __('None') ?></span>
                                    <?php else : ?>
                                        <?= h(implode(', ', $reminderDates)) ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <details class="mt-3">
                <summary><?= __('Expected from {0} branches now', count($row['branches'])) ?></summary>
                <?php if ($row['branches'] === []) : ?>
                    <p class="small mb-0 mt-2"><?= __('None: nobody holds the office and no branch requires it.') ?></p>
                <?php else : ?>
                    <p class="small mb-0 mt-2"><?= h(implode(', ', $row['branches'])) ?></p>
                <?php endif; ?>
            </details>

            <h4 class="h6 mt-3"><?= __('Excused branches') ?></h4>
            <?php if (empty($schedule->exemptions)) : ?>
                <p class="small"><?= __('None.') ?></p>
            <?php else : ?>
                <ul class="list-unstyled small">
                    <?php foreach ($schedule->exemptions as $exemption) : ?>
                        <li class="d-flex flex-wrap align-items-center gap-2 mb-1">
                            <span>
                                <strong><?= h($exemption->branch?->name) ?></strong>:
                                <?= h($exemption->reason) ?>
                                <?= $exemption->until !== null
                                    ? h(__('(until {0})', $day($exemption->until)))
                                    : h(__('(until removed)')) ?>
                            </span>
                            <?php if ($canEdit) : ?>
                                <?= $this->Form->postLink(
                                    __('Remove'),
                                    ['controller' => 'Schedules', 'action' => 'removeExemption', $exemption->id],
                                    [
                                        'class' => 'btn btn-link btn-sm p-0',
                                        'aria-label' => __('Remove the exemption for {0}', $exemption->branch?->name),
                                    ],
                                ) ?>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <?php if ($canEdit) :
                $prefix = 'exempt-' . $schedule->id;
                ?>
                <?= $this->Form->create(null, [
                    'url' => ['controller' => 'Schedules', 'action' => 'exempt', $schedule->id],
                    'class' => 'row g-2 align-items-end',
                    'aria-label' => __('Excuse a branch from the {0} schedule', $officeName),
                ]) ?>
                <div class="col-md-4">
                    <label class="form-label small" for="<?= h($prefix) ?>-branch"><?= __('Branch') ?></label>
                    <select class="form-select form-select-sm" id="<?= h($prefix) ?>-branch" name="branch_id" required>
                        <option value=""><?= __('Choose a branch') ?></option>
                        <?php foreach ($sampleBranches as $branchId => $branchName) : ?>
                            <option value="<?= (int)$branchId ?>"><?= h($branchName) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label small" for="<?= h($prefix) ?>-reason"><?= __('Reason') ?></label>
                    <input class="form-control form-control-sm" id="<?= h($prefix) ?>-reason" name="reason"
                        type="text" maxlength="2000" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label small" for="<?= h($prefix) ?>-until"><?= __('Until (optional)') ?></label>
                    <input class="form-control form-control-sm" id="<?= h($prefix) ?>-until" name="until" type="date">
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-outline-primary btn-sm w-100">
                        <?= __('Excuse branch') ?>
                    </button>
                </div>
                <?= $this->Form->end() ?>
            <?php endif; ?>
        </div>
    </section>
<?php endforeach; ?>
