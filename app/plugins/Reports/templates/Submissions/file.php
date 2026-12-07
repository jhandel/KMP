<?php
declare(strict_types=1);

/**
 * Fill in, save and submit a report.
 *
 * @var \App\View\AppView $this
 * @var \Reports\Model\Entity\Obligation $obligation
 * @var \Reports\Model\Entity\Submission $submission
 * @var array<string, mixed> $schema
 * @var array<string, mixed> $answers
 * @var array<string, list<string>> $errors
 * @var string $capacity
 * @var \Reports\Model\Entity\SubmissionRevision|null $returned
 * @var array<string, array<int, string>> $pickerChoices
 * @var array<string, string> $selectedLabels
 * @var array<string, array<string, mixed>> $blocks
 * @var string $gatheringSearchUrl
 * @var \Cake\I18n\Date $dueOn
 */

use Reports\Model\Entity\Submission;
use Reports\Services\ObligationLabels;

$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . h($obligation->form->name);
$this->KMP->endBlock();

$standIn = !in_array($capacity, ['officer', 'emergency_replacement'], true);
?>
<div class="mb-3">
    <h3><?= $this->element('backButton') ?> <?= h($obligation->form->name) ?></h3>
    <p class="mb-1">
        <?= h($obligation->office->name) ?>, <?= h($obligation->branch->name) ?>
        · <?= $obligation->isTriggered() ? h((new ObligationLabels())->label($obligation)) : __(
            '{0} to {1}',
            $obligation->period_start?->format('j M Y'),
            $obligation->period_end?->format('j M Y'),
        ) ?>
        · <?= __('Due {0}', $dueOn->format('j M Y')) ?>
    </p>
    <?php if ($standIn) : ?>
        <p class="mb-1">
            <span class="badge text-bg-info">
                <?= __('Filing as: {0}', h(Submission::CAPACITIES[$capacity] ?? $capacity)) ?>
            </span>
        </p>
    <?php endif; ?>
    <?php if ($obligation->form->description) : ?>
        <p class="text-body-secondary mb-0"><?= nl2br(h($obligation->form->description)) ?></p>
    <?php endif; ?>
</div>

<?= $this->element('Reports.filing_body', [
    'formUrl' => ['action' => 'file', $obligation->id],
    'draftNote' => __('Saving a draft keeps your answers without sending the report.'),
]) ?>
