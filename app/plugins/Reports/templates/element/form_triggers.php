<?php
declare(strict_types=1);

/**
 * The designer's "After gatherings" tab: triggers that expect this report after gatherings with chosen activities.
 *
 * @var \App\View\AppView $this
 * @var \Reports\Model\Entity\Form $form
 * @var list<array{trigger: \Reports\Model\Entity\Trigger, activities: list<string>, types: list<string>, excluded: list<string>, defaults: list<string>, map: array<string, list<string>>, counts: array<string, int>}> $triggers
 * @var bool $canEdit
 */

use Reports\Model\Entity\Trigger;

?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
    <h2 class="h5 mb-0"><?= __('After gatherings') ?></h2>
    <?php if ($canEdit) : ?>
        <?= $this->Html->link(
            __('Expect it after gatherings'),
            ['controller' => 'Triggers', 'action' => 'add', $form->id],
            ['class' => 'btn btn-outline-primary btn-sm'],
        ) ?>
    <?php endif; ?>
</div>
<p class="text-body-secondary">
    <?= __('A trigger expects this report once a gathering with a matching activity ends. The report goes to the '
        . 'office of the branch that ran the activity, and the staff responsible for the activity get the to-do. '
        . 'Reports are listed on the gathering\'s Reports tab.') ?>
</p>

<?php if ($triggers === []) : ?>
    <p><?= __('No triggers yet: this report is not expected after gatherings.') ?></p>
<?php endif; ?>

<?php foreach ($triggers as $row) :
    $trigger = $row['trigger'];
    $headingId = 'trigger-' . $trigger->id . '-heading';
    $about = array_merge($row['activities'], array_map(fn($type) => __('any {0} activity', $type), $row['types']));
    ?>
    <section class="card mb-3" aria-labelledby="<?= h($headingId) ?>">
        <div class="card-body">
            <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
                <div>
                    <h3 class="h6 mb-1" id="<?= h($headingId) ?>">
                        <?= h(implode(', ', $about)) ?>
                        <?php if (!$trigger->active) : ?>
                            <span class="badge text-bg-secondary"><?= __('Inactive') ?></span>
                        <?php endif; ?>
                    </h3>
                    <p class="small mb-0">
                        <?= h(__(Trigger::GRANULARITIES[$trigger->granularity] ?? $trigger->granularity)) ?>,
                        <?= __('due {0} days after it ends', $trigger->due_offset_days) ?>
                    </p>
                </div>
                <?php if ($canEdit) : ?>
                    <div class="d-flex gap-2">
                        <?= $this->Html->link(
                            __('Edit'),
                            ['controller' => 'Triggers', 'action' => 'edit', $trigger->id],
                            [
                                'class' => 'btn btn-outline-secondary btn-sm',
                                'aria-label' => __('Edit the trigger for {0}', implode(', ', $about)),
                            ],
                        ) ?>
                        <?= $this->Form->postLink(
                            __('Remove'),
                            ['controller' => 'Triggers', 'action' => 'delete', $trigger->id],
                            [
                                'class' => 'btn btn-outline-danger btn-sm',
                                'confirm' => __('Remove this trigger? Reports already expected for it are kept.'),
                                'aria-label' => __('Remove the trigger for {0}', implode(', ', $about)),
                            ],
                        ) ?>
                    </div>
                <?php endif; ?>
            </div>
            <dl class="row small mb-0 mt-2">
                <?php if ($row['excluded'] !== []) : ?>
                    <dt class="col-sm-4"><?= __('Never for') ?></dt>
                    <dd class="col-sm-8"><?= h(implode(', ', $row['excluded'])) ?></dd>
                <?php endif; ?>
                <?php foreach ($row['map'] as $activity => $offices) : ?>
                    <dt class="col-sm-4"><?= h($activity) ?></dt>
                    <dd class="col-sm-8"><?= h(implode(__(', then '), $offices)) ?></dd>
                <?php endforeach; ?>
                <?php if ($row['defaults'] !== []) : ?>
                    <dt class="col-sm-4"><?= __('Default offices') ?></dt>
                    <dd class="col-sm-8"><?= h(implode(__(', then '), $row['defaults'])) ?></dd>
                <?php endif; ?>
                <dt class="col-sm-4"><?= __('Reports so far') ?></dt>
                <dd class="col-sm-8">
                    <?= __(
                        '{0} after upcoming gatherings, {1} open, {2} filed',
                        $row['counts']['upcoming'] ?? 0,
                        $row['counts']['open'] ?? 0,
                        $row['counts']['submitted'] ?? 0,
                    ) ?>
                </dd>
            </dl>
        </div>
    </section>
<?php endforeach; ?>
