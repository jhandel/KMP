<?php
declare(strict_types=1);

/**
 * Reports the member can read: their own, those of offices below theirs, and any their permissions cover.
 *
 * @var \App\View\AppView $this
 * @var array<int, string> $exportForms Forms with readable reports, for the answers export.
 */

$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . __('Reports');
$this->KMP->endBlock();
?>
<div class="row align-items-start mb-3">
    <div class="col">
        <h3><?= __('Reports') ?></h3>
        <p class="text-body-secondary mb-0">
            <?= __('Reports you filed, reports of offices that report to yours, and reports your permissions '
                . 'let you read.') ?>
            <?= $this->Html->link(__('Reports you can file'), ['action' => 'mine']) ?>
        </p>
    </div>
</div>

<?php if ($exportForms !== []) : ?>
    <?= $this->Form->create(null, [
        'type' => 'get',
        'url' => ['action' => 'exportAnswers'],
        'class' => 'row row-cols-sm-auto g-2 align-items-end mb-3',
    ]) ?>
    <div class="col-12">
        <label class="form-label" for="export-form-id"><?= __('Answers of one report form') ?></label>
        <select class="form-select" id="export-form-id" name="form_id" aria-describedby="export-form-help">
            <?php foreach ($exportForms as $id => $name) : ?>
                <option value="<?= (int)$id ?>"><?= h($name) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-12">
        <?= $this->Form->button(__('Download answers (CSV)'), [
            'class' => 'btn btn-outline-secondary',
            'data-turbo' => 'false',
        ]) ?>
    </div>
    <div class="col-12 w-100">
        <p class="form-text mb-0" id="export-form-help">
            <?= __('One row per report you can read, one column per question. Sensitive answers are never included.') ?>
        </p>
    </div>
    <?= $this->Form->end() ?>
<?php endif; ?>

<?= $this->element('dv_grid', [
    'gridKey' => 'Reports.Submissions.index.main',
    'frameId' => 'reports-grid',
    'dataUrl' => $this->Url->build(['action' => 'gridData']),
]) ?>
