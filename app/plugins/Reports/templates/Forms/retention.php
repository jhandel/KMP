<?php
declare(strict_types=1);

/**
 * Retention change that needs fixing or confirming before it is saved.
 *
 * @var \App\View\AppView $this
 * @var \Reports\Model\Entity\Form $form
 * @var array<string, string> $retentionSections
 * @var array{report: string, sections: array<string, string>} $values
 * @var array<string, string> $errors
 * @var array{report: int, sections: array<string, int>, total: int}|null $affected
 * @var string|null $confirmationToken
 */

$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . __('Retention') . ' - ' . h($form->name);
$this->KMP->endBlock();
?>
<h3><?= __('Retention: {0}', h($form->name)) ?></h3>
<?php if ($errors !== []) : ?>
    <div class="alert alert-danger" role="alert"><?= __('Check the highlighted periods.') ?></div>
<?php endif; ?>
<?= $this->element('Reports.form_retention', [
    'form' => $form,
    'retentionSections' => $retentionSections,
    'canChangeRetention' => true,
    'values' => $values,
    'errors' => $errors,
    'affected' => $affected,
    'confirmationToken' => $confirmationToken,
]) ?>
