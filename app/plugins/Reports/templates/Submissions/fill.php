<?php
declare(strict_types=1);

/**
 * Fill in, save and submit a catalog report.
 *
 * @var \App\View\AppView $this
 * @var \Reports\Model\Entity\Form $form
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
 * @var string|null $anchorLabel What the report is about.
 */

use Reports\Model\Entity\Submission;

$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . h($form->name);
$this->KMP->endBlock();
?>
<div class="mb-3">
    <h3><?= $this->element('backButton') ?> <?= h($form->name) ?></h3>
    <p class="mb-1">
        <?php if ($submission->office !== null && $submission->status === Submission::STATUS_RETURNED) : ?>
            <?= h($submission->office->name) ?>, <?= h($submission->branch->name ?? '') ?> ·
        <?php endif; ?>
        <?php if ($anchorLabel !== null) : ?>
            <?= __('About: {0}', h($anchorLabel)) ?> ·
        <?php endif; ?>
        <?= __('Filing as: {0}', h(Submission::CAPACITIES[$capacity] ?? $capacity)) ?>
    </p>
    <?php if ($form->description) : ?>
        <p class="text-body-secondary mb-0"><?= nl2br(h($form->description)) ?></p>
    <?php endif; ?>
</div>

<?= $this->element('Reports.filing_body', [
    'formUrl' => ['action' => 'fill', $submission->id],
    'draftNote' => __('Saving a draft keeps your answers without sending the report. '
        . 'Find it again under File a report.'),
]) ?>
