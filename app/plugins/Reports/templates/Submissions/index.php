<?php
declare(strict_types=1);

/**
 * Reports the member can read: their own, those of offices below theirs, and any their permissions cover.
 *
 * @var \App\View\AppView $this
 * @var list<\Reports\Model\Entity\Submission> $submissions
 */

use Reports\Model\Entity\Submission;

$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . __('Reports');
$this->KMP->endBlock();
?>
<h3><?= __('Reports') ?></h3>
<p class="text-body-secondary">
    <?= __('Reports you filed, reports of offices that report to yours, and reports your permissions let you read.') ?>
    <?= $this->Html->link(__('Reports you can file'), ['action' => 'mine']) ?>
</p>

<?php if ($submissions === []) : ?>
    <p><?= __('No reports to show.') ?></p>
<?php else : ?>
    <div class="table-responsive">
        <table class="table align-middle">
            <caption class="visually-hidden"><?= __('Reports you can read') ?></caption>
            <thead>
                <tr>
                    <th scope="col"><?= __('Report') ?></th>
                    <th scope="col"><?= __('Office') ?></th>
                    <th scope="col"><?= __('Period') ?></th>
                    <th scope="col"><?= __('Filed by') ?></th>
                    <th scope="col"><?= __('Status') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($submissions as $submission) : ?>
                    <tr>
                        <th scope="row">
                            <?= $this->Html->link(h($submission->form->name), ['action' => 'view', $submission->id], [
                                'escape' => false,
                            ]) ?>
                        </th>
                        <td><?= h($submission->office->name) ?>, <?= h($submission->branch->name) ?></td>
                        <td>
                            <?= $submission->period_start ? h($submission->period_start->format('j M Y') . ' – '
                                . $submission->period_end?->format('j M Y')) : '' ?>
                        </td>
                        <td>
                            <?= h($submission->submitted_by->sca_name ?? '') ?>
                            <?php if ($submission->submitted_at) : ?>
                                <div class="small text-body-secondary">
                                    <?= h($this->Timezone->format($submission->submitted_at, 'j M Y')) ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($submission->status === Submission::STATUS_RETURNED) : ?>
                                <span class="badge text-bg-warning"><?= __('Returned') ?></span>
                            <?php elseif ($submission->reviewed_at !== null) : ?>
                                <span class="badge text-bg-success"><?= __('Reviewed') ?></span>
                            <?php else : ?>
                                <span class="badge text-bg-secondary"><?= __('Submitted') ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
