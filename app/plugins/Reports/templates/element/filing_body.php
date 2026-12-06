<?php
declare(strict_types=1);

/**
 * The body of a filing page: a returned report's comment, the error summary, the questions, who the report
 * goes to, and the save and submit buttons. Shared by scheduled and catalog reports.
 *
 * @var \App\View\AppView $this
 * @var \Reports\Model\Entity\Submission $submission
 * @var array<string, mixed> $schema
 * @var array<string, mixed> $answers
 * @var array<string, list<string>> $errors
 * @var \Reports\Model\Entity\SubmissionRevision|null $returned
 * @var array<string, array<int, string>> $pickerChoices
 * @var array<string, string> $selectedLabels
 * @var array<string, array<string, mixed>> $blocks
 * @var string $gatheringSearchUrl
 * @var array<int|string, mixed> $formUrl Where the form posts.
 * @var string $draftNote What saving a draft does.
 */

use Reports\Model\Entity\Submission;
use Reports\Services\FormSchema;

$recipientsUrl = $this->Url->build(['action' => 'recipients', $submission->id]);
?>
<?php if ($returned !== null) : ?>
    <div class="alert alert-warning" role="status">
        <p class="mb-1">
            <strong><?= __('Returned by {0}:', h($returned->actor->sca_name ?? __('an officer above you'))) ?></strong>
        </p>
        <p class="mb-0"><?= nl2br(h((string)$returned->comment)) ?></p>
    </div>
<?php endif; ?>

<?php if ($errors !== []) :
    $labels = ['_report' => __('Report')];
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
                    <?php if ($key === '_report') : ?>
                        <?= h(implode(' ', $messages)) ?>
                    <?php else : ?>
                        <a href="#report-<?= h(str_replace('_', '-', (string)$key)) ?>"><?= h($label) ?></a>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?= $this->Form->create(null, [
    'url' => $formUrl,
    'novalidate' => false,
    'data-controller' => 'reports-recipients',
    'data-reports-recipients-url-value' => $recipientsUrl,
    'data-action' => 'change->reports-recipients#refresh',
]) ?>
<?= $this->element('Reports.form_renderer', [
    'schema' => $schema,
    'answers' => $answers,
    'errors' => $errors,
    'pickerChoices' => $pickerChoices,
    'selectedLabels' => $selectedLabels,
    'gatheringSearchUrl' => $gatheringSearchUrl,
    'idPrefix' => 'report',
    'blocks' => $blocks,
]) ?>
<section class="card mb-3" aria-labelledby="report-recipients-heading">
    <div class="card-body">
        <h2 class="h5" id="report-recipients-heading"><?= __('Who receives this report') ?></h2>
        <div data-reports-recipients-target="list" aria-live="polite" aria-busy="false">
            <p class="mb-0 text-body-secondary"><?= __('Working out who receives this report…') ?></p>
        </div>
    </div>
</section>
<div class="d-flex flex-wrap gap-2 align-items-center border-top pt-3">
    <button type="submit" name="intent" value="submit" class="btn btn-primary">
        <?= $submission->status === Submission::STATUS_RETURNED ? __('Submit again') : __('Submit report') ?>
    </button>
    <button type="submit" name="intent" value="save" class="btn btn-outline-secondary" formnovalidate>
        <?= __('Save draft') ?>
    </button>
    <span class="small text-body-secondary"><?= h($draftNote) ?></span>
</div>
<?= $this->Form->end() ?>
