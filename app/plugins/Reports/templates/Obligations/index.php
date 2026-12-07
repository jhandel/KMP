<?php
declare(strict_types=1);

/**
 * Compliance: expected reports of the offices the member oversees and whether they came in.
 *
 * @var \App\View\AppView $this
 * @var array<string, int> $counts
 */

use Reports\Services\Compliance;

$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . __('Report Compliance');
$this->KMP->endBlock();
?>
<div class="row align-items-start mb-3">
    <div class="col">
        <h3><?= __('Report Compliance') ?></h3>
        <p class="text-body-secondary mb-0">
            <?= __('Reports expected from the offices you oversee. Overdue and late are worked out from each '
                . 'report\'s due date.') ?>
        </p>
    </div>
    <div class="col-auto">
        <?= $this->Html->link(
            __('Submitted reports'),
            ['controller' => 'Submissions', 'action' => 'index'],
            ['class' => 'btn btn-outline-secondary', 'data-turbo-frame' => '_top'],
        ) ?>
    </div>
</div>

<h4 class="visually-hidden"><?= __('Totals') ?></h4>
<ul class="list-unstyled d-flex flex-wrap gap-2 mb-3">
    <?php foreach (Compliance::LABELS as $status => $label) :
        // The exception is only worth a place when there is one.
        if ($status === Compliance::REMOVED && ($counts[$status] ?? 0) === 0) {
            continue;
        }
        ?>
        <li class="border rounded px-3 py-2">
            <span class="badge <?= Compliance::BADGES[$status] ?>"><?= h(__($label)) ?></span>
            <span class="fs-5 fw-semibold ms-1"><?= $this->Number->format($counts[$status] ?? 0) ?></span>
        </li>
    <?php endforeach; ?>
</ul>
<?php if (($counts[Compliance::REMOVED] ?? 0) > 0) : ?>
    <p class="small text-body-secondary">
        <?= __('"Removed while returned" means the report was sent back for changes and its contents were then '
            . 'removed, under the retention policy or by hand, before it was sent again. Nothing more can be '
            . 'filed for it, so it is not counted as overdue.') ?>
    </p>
<?php endif; ?>

<?= $this->element('dv_grid', [
    'gridKey' => 'Reports.Obligations.index.main',
    'frameId' => 'report-compliance-grid',
    'dataUrl' => $this->Url->build(['action' => 'gridData']),
]) ?>
