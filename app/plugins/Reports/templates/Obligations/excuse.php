<?php
declare(strict_types=1);

/**
 * Excuse a report that isn't needed, with a reason.
 *
 * @var \App\View\AppView $this
 * @var \Reports\Model\Entity\Obligation $obligation
 * @var string $periodLabel
 * @var \Cake\I18n\DateTime $dueOn
 * @var string|null $error
 */

$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . __('Excuse a report');
$this->KMP->endBlock();
$error ??= null;
?>
<h3><?= __('Excuse a report') ?></h3>
<dl class="row">
    <dt class="col-sm-3"><?= __('Report') ?></dt>
    <dd class="col-sm-9"><?= h($obligation->form->name) ?></dd>
    <dt class="col-sm-3"><?= __('Office') ?></dt>
    <dd class="col-sm-9"><?= h($obligation->office->name) ?>, <?= h($obligation->branch->name) ?></dd>
    <dt class="col-sm-3"><?= __('Period') ?></dt>
    <dd class="col-sm-9"><?= h($periodLabel) ?></dd>
    <dt class="col-sm-3"><?= __('Due') ?></dt>
    <dd class="col-sm-9"><?= h($dueOn->format('j M Y')) ?></dd>
</dl>
<p>
    <?= __('An excused report is no longer expected. Its to-do is cancelled, and it shows as excused, not overdue.') ?>
</p>

<?= $this->Form->create(null, ['novalidate' => false]) ?>
<div class="mb-3">
    <label class="form-label" for="excuse-reason"><?= __('Why isn\'t this report needed?') ?></label>
    <textarea
        class="form-control<?= $error ? ' is-invalid' : '' ?>"
        id="excuse-reason"
        name="reason"
        rows="3"
        maxlength="2000"
        required
        <?= $error ? 'aria-invalid="true" aria-describedby="excuse-reason-error"' : '' ?>
    ><?= h((string)$this->request->getData('reason')) ?></textarea>
    <?php if ($error) : ?>
        <div class="invalid-feedback" id="excuse-reason-error"><?= h($error) ?></div>
    <?php endif; ?>
</div>
<?= $this->Form->button(__('Excuse the report'), ['class' => 'btn btn-primary']) ?>
<?= $this->Html->link(__('Cancel'), ['action' => 'index'], ['class' => 'btn btn-link']) ?>
<?= $this->Form->end() ?>
