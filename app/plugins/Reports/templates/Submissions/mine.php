<?php
declare(strict_types=1);

/**
 * "My reports": reports the member can file now and the ones they filed recently.
 *
 * @var \App\View\AppView $this
 * @var list<array{obligation: \Reports\Model\Entity\Obligation, capacity: string}> $fileable
 * @var array<int, true> $reopened Returned reports that someone who files them reopened, by submission id.
 * @var list<\Reports\Model\Entity\Submission> $started Catalog reports started or returned, not submitted.
 * @var bool $hasCatalog Whether the member can file any catalog report.
 * @var list<\Reports\Model\Entity\Submission> $recent
 * @var \Reports\Services\ReportPeriods $periods
 * @var \Cake\I18n\DateTime $now
 */

use Reports\Model\Entity\Submission;
use Reports\Services\ObligationLabels;
use Reports\Services\ReportPeriods;

$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . __('My Reports');
$this->KMP->endBlock();

$period = fn($start, $end): string => $start && $end
    ? $start->format('j M Y') . ' – ' . $end->format('j M Y') : '';
$labels = new ObligationLabels();
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
    <h3 class="mb-0"><?= __('My Reports') ?></h3>
    <?php if ($hasCatalog) : ?>
        <?= $this->Html->link(
            __('File another report'),
            ['action' => 'catalog'],
            ['class' => 'btn btn-outline-primary'],
        ) ?>
    <?php endif; ?>
</div>

<section class="mb-4" aria-labelledby="reports-to-file">
    <h4 id="reports-to-file" class="h5"><?= __('Reports to file') ?></h4>
    <?php if ($fileable === []) : ?>
        <p><?= __('You have no reports to file right now.') ?></p>
    <?php else : ?>
        <div class="table-responsive">
            <table class="table align-middle">
                <caption class="visually-hidden"><?= __('Reports you can file') ?></caption>
                <thead>
                    <tr>
                        <th scope="col"><?= __('Report') ?></th>
                        <th scope="col"><?= __('Office') ?></th>
                        <th scope="col"><?= __('Period') ?></th>
                        <th scope="col"><?= __('Due') ?></th>
                        <th scope="col"><?= __('Status') ?></th>
                        <th scope="col"><span class="visually-hidden"><?= __('Actions') ?></span></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($fileable as $row) :
                        $obligation = $row['obligation'];
                        $submission = $obligation->submission;
                        $overdue = $obligation->isOverdue($now);
                        $returned = $submission?->status === Submission::STATUS_RETURNED;
                        $draft = $submission?->status === Submission::STATUS_DRAFT;
                        ?>
                        <tr>
                            <th scope="row"><?= h($obligation->form->name) ?></th>
                            <td>
                                <?= h($obligation->office->name) ?>, <?= h($obligation->branch->name) ?>
                                <?php if ($row['capacity'] !== 'officer') : ?>
                                    <div class="small text-body-secondary">
                                        <?= __(
                                            'You can file as: {0}',
                                            h(Submission::CAPACITIES[$row['capacity']] ?? $row['capacity']),
                                        ) ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td><?= h($obligation->isTriggered()
                                ? $labels->label($obligation)
                                : $period($obligation->period_start, $obligation->period_end)) ?></td>
                            <td><?= h($periods->localDate($obligation->due_at)->format('j M Y')) ?></td>
                            <td>
                                <?php if ($returned && isset($reopened[(int)$submission->id])) : ?>
                                    <span class="badge text-bg-warning"><?= __('Reopened to change') ?></span>
                                <?php elseif ($returned) : ?>
                                    <span class="badge text-bg-warning"><?= __('Returned to you') ?></span>
                                <?php elseif ($draft) : ?>
                                    <span class="badge text-bg-info"><?= __('Draft saved') ?></span>
                                <?php else : ?>
                                    <span class="badge text-bg-light border"><?= __('Not started') ?></span>
                                <?php endif; ?>
                                <?php if ($overdue) : ?>
                                    <span class="badge text-bg-danger"><?= __('Overdue') ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end">
                                <?= $this->Html->link(
                                    $draft || $returned ? __('Continue') : __('Start'),
                                    ['action' => 'file', $obligation->id],
                                    [
                                        'class' => 'btn btn-primary btn-sm',
                                        'aria-label' => __(
                                            '{0} {1} for {2}',
                                            $draft || $returned ? __('Continue') : __('Start'),
                                            $obligation->form->name,
                                            $obligation->branch->name,
                                        ),
                                    ],
                                ) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php if ($started !== []) : ?>
    <section class="mb-4" aria-labelledby="reports-started">
        <h4 id="reports-started" class="h5"><?= __('Reports you started') ?></h4>
        <ul class="list-group">
            <?php foreach ($started as $submission) :
                $about = $submission->gathering->name ?? $submission->anchor_branch->name ?? null;
                ?>
                <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span>
                        <?= h($submission->form->name) ?>
                        <?php if ($about !== null) : ?>
                            · <?= h($about) ?>
                        <?php endif; ?>
                        <?php if ($submission->status === Submission::STATUS_RETURNED) : ?>
                            <span class="badge text-bg-warning"><?= __('Returned to you') ?></span>
                        <?php else : ?>
                            <span class="badge text-bg-info"><?= __('Draft saved') ?></span>
                        <?php endif; ?>
                    </span>
                    <?= $this->Html->link(__('Continue'), ['action' => 'fill', $submission->id], [
                        'class' => 'btn btn-primary btn-sm',
                        'aria-label' => __('Continue {0}', $submission->form->name . ($about ? ', ' . $about : '')),
                    ]) ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>

<section aria-labelledby="reports-filed">
    <h4 id="reports-filed" class="h5"><?= __('Reports you filed') ?></h4>
    <?php if ($recent === []) : ?>
        <p><?= __('You haven\'t filed any reports yet.') ?></p>
    <?php else : ?>
        <ul class="list-group">
            <?php foreach ($recent as $submission) : ?>
                <li class="list-group-item d-flex flex-wrap justify-content-between gap-2">
                    <span>
                        <?= $this->Html->link($submission->form->name, ['action' => 'view', $submission->id]) ?>
                        · <?= h($submission->office->name ?? '') ?>, <?= h($submission->branch->name ?? '') ?>
                        · <?= h(ReportPeriods::label($submission->period_start, $submission->period_end)) ?>
                    </span>
                    <span>
                        <?php if ($submission->reviewed_at !== null) : ?>
                            <span class="badge text-bg-success"><?= __('Reviewed') ?></span>
                        <?php endif; ?>
                        <?php if ($submission->submitted_at) : ?>
                            <?= h($this->Timezone->format($submission->submitted_at, 'j M Y')) ?>
                        <?php endif; ?>
                    </span>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <p class="mt-3"><?= $this->Html->link(__('All reports you can read'), ['action' => 'index']) ?></p>
</section>
