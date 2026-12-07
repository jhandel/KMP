<?php
declare(strict_types=1);

/**
 * Report forms list.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\Member $user
 */

$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . __('Report Forms');
$this->KMP->endBlock();
?>

<div class="row align-items-start mb-3">
    <div class="col">
        <h3><?= __('Report Forms') ?></h3>
        <p class="text-body-secondary mb-0">
            <?= __('Design the forms officers file. A form only changes for filers when a new version is published.') ?>
        </p>
    </div>
    <div class="col-auto text-end">
        <?php if ($user->checkCan('add', 'Reports.Forms')) : ?>
            <?= $this->Html->link(
                __('Start from a template'),
                ['controller' => 'Sharing', 'action' => 'templates'],
                ['class' => 'btn btn-outline-secondary', 'data-turbo-frame' => '_top'],
            ) ?>
            <?= $this->Html->link(
                __('Import'),
                ['controller' => 'Sharing', 'action' => 'import'],
                ['class' => 'btn btn-outline-secondary', 'data-turbo-frame' => '_top'],
            ) ?>
            <?= $this->Html->link(
                ' ' . __('Add Form'),
                ['action' => 'add'],
                ['class' => 'btn btn-primary', 'icon' => 'circle-plus', 'data-turbo-frame' => '_top'],
            ) ?>
        <?php endif; ?>
    </div>
</div>

<?= $this->element('dv_grid', [
    'gridKey' => 'Reports.Forms.index.main',
    'frameId' => 'report-forms-grid',
    'dataUrl' => $this->Url->build(['action' => 'gridData']),
]) ?>
