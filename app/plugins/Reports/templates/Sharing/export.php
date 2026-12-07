<?php
declare(strict_types=1);

/**
 * Export a version of a report form for another kingdom.
 *
 * @var \App\View\AppView $this
 * @var \Reports\Model\Entity\Form $form
 * @var list<\Reports\Model\Entity\FormVersion> $versions Published versions, newest first.
 */

$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . __('Export') . ' - ' . h($form->name);
$this->KMP->endBlock();

$options = [];
foreach ($versions as $version) {
    $options[(int)$version->version] = __('Version {0}', (int)$version->version)
        . ($version->change_summary ? ' – ' . mb_strimwidth((string)$version->change_summary, 0, 80, '…') : '');
}
?>

<div class="reports form content">
    <?= $this->Form->create(null, ['type' => 'get', 'url' => ['action' => 'export', $form->id]]) ?>
    <?= $this->Form->hidden('download', ['value' => '1']) ?>
    <fieldset>
        <legend><?= $this->element('backButton') ?> <?= __('Export {0}', h($form->name)) ?></legend>
        <p>
            <?= __('The file holds the form\'s questions and data blocks, naming offices, departments and activities '
                . 'by name so another kingdom can match them to its own. Fixed email addresses are left out.') ?>
        </p>
        <?php if ($options === []) : ?>
            <p class="text-body-secondary"><?= __('Nothing is published yet, so the current draft is exported.') ?></p>
        <?php else : ?>
            <?= $this->Form->control('version', [
                'type' => 'select',
                'label' => __('Version'),
                'options' => $options,
                'value' => $form->current_version?->version,
            ]) ?>
        <?php endif; ?>
        <?= $this->Form->control('settings', [
            'type' => 'checkbox',
            'label' => __('Include who files it, who receives it, its schedules and its gathering triggers'),
            'checked' => true,
            'hiddenField' => '0',
        ]) ?>
    </fieldset>
    <div class="text-end">
        <?= $this->Form->button(__('Download the file'), ['class' => 'btn-primary']) ?>
    </div>
    <?= $this->Form->end() ?>
</div>
