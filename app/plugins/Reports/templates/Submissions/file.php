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
 * @var array<string, array<string, mixed>> $blocks
 * @var \Cake\I18n\Date $dueOn
 */

use Reports\Model\Entity\Submission;
use Reports\Services\FormSchema;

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
        · <?= __(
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

<?php if ($returned !== null) : ?>
    <div class="alert alert-warning" role="status">
        <p class="mb-1">
            <strong><?= __('Returned by {0}:', h($returned->actor->sca_name ?? __('an officer above you'))) ?></strong>
        </p>
        <p class="mb-0"><?= nl2br(h((string)$returned->comment)) ?></p>
    </div>
<?php endif; ?>

<?php if ($errors !== []) :
    $labels = [];
    foreach (FormSchema::fields($schema) as $entry) {
        $labels[(string)($entry['field']['key'] ?? '')] = (string)($entry['field']['label']
            ?? $entry['field']['statement'] ?? $entry['field']['key'] ?? '');
    }
    ?>
    <div class="alert alert-danger" role="alert" tabindex="-1" id="report-errors">
        <p class="mb-1"><?= __('Check these questions:') ?></p>
        <ul class="mb-0">
            <?php foreach ($errors as $key => $messages) :
                $label = mb_strimwidth($labels[$key] ?? $key, 0, 80, '…') . ': ' . implode(' ', $messages);
                ?>
                <li>
                    <a href="#report-<?= h(str_replace('_', '-', $key)) ?>"><?= h($label) ?></a>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?= $this->Form->create(null, ['url' => ['action' => 'file', $obligation->id], 'novalidate' => false]) ?>
<?= $this->element('Reports.form_renderer', [
    'schema' => $schema,
    'answers' => $answers,
    'errors' => $errors,
    'pickerChoices' => $pickerChoices,
    'gatheringSearchUrl' => null,
    'idPrefix' => 'report',
    'blocks' => $blocks,
]) ?>
<div class="d-flex flex-wrap gap-2 align-items-center border-top pt-3">
    <button type="submit" name="intent" value="submit" class="btn btn-primary">
        <?= $submission->status === Submission::STATUS_RETURNED ? __('Submit again') : __('Submit report') ?>
    </button>
    <button type="submit" name="intent" value="save" class="btn btn-outline-secondary" formnovalidate>
        <?= __('Save draft') ?>
    </button>
    <span class="small text-body-secondary">
        <?= __('Saving a draft keeps your answers without sending the report.') ?>
    </span>
</div>
<?= $this->Form->end() ?>
