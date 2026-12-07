<?php
declare(strict_types=1);

/**
 * The body of a filing page: a returned report's comment (or that someone who files it reopened it), the
 * error summary, the questions, who the report goes to, and the save and submit buttons. Shared by scheduled
 * and catalog reports.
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
 * @var array<string, array<int, array<string, list<string>>>> $cellErrors Table cell messages.
 * @var list<string> $withheldKeys Sensitive questions whose saved answer the person filing can't see.
 * @var list<string> $dependentKeys Questions that depend on a withheld answer.
 * @var list<string> $removedSections Sections whose answers were removed.
 * @var string $stateToken The saved report these answers are typed against.
 * @var int|null $reportBranchId Branch the report is about.
 * @var array<int|string, mixed> $formUrl Where the form posts.
 * @var string $draftNote What saving a draft does.
 * @var list<array{id: int, public_id: string, name: string}> $tell Members the filer chose to tell.
 */

use Reports\Model\Entity\Submission;
use Reports\Services\FilingControls;
use Reports\Services\FormSchema;
use Reports\Services\ReportSharing;

$recipientsUrl = $this->Url->build(['action' => 'recipients', $submission->id]);
?>
<?php if ($returned !== null && $returned->action === 'reopened') : ?>
    <div class="alert alert-warning" role="status">
        <p class="mb-0">
            <?= __(
                '{0} reopened this report to change it. It counts as not filed, and the people it was sent to '
                . 'can\'t read it, until it is submitted again.',
                h($returned->actor->sca_name ?? __('Someone who files this report')),
            ) ?>
        </p>
    </div>
<?php elseif ($returned !== null) : ?>
    <div class="alert alert-warning" role="status">
        <p class="mb-1">
            <strong><?= __('Returned by {0}:', h($returned->actor->sca_name ?? __('an officer above you'))) ?></strong>
        </p>
        <p class="mb-0"><?= nl2br(h((string)$returned->comment)) ?></p>
    </div>
<?php endif; ?>

<?php if ($errors !== []) :
    // Each problem links to the control that takes focus for its question (see FilingControls).
    $labels = [];
    $targets = [];
    foreach (FormSchema::fields($schema) as $entry) {
        $entryKey = (string)($entry['field']['key'] ?? '');
        $labels[$entryKey] = (string)($entry['field']['label']
            ?? $entry['field']['statement'] ?? $entry['field']['key'] ?? '');
        $targets[$entryKey] = FilingControls::focusTarget(
            'report',
            $entry['field'],
            $answers[$entryKey] ?? null,
            $cellErrors[$entryKey] ?? [],
        );
    }
    ?>
    <?php // Focus starts on the summary, so the problems are the first thing read after a failed submit. ?>
    <div class="alert alert-danger" role="alert" tabindex="-1" id="report-errors" autofocus>
        <p class="mb-1"><?= __('Check these questions:') ?></p>
        <ul class="mb-0">
            <?php foreach ($errors as $key => $messages) :
                $label = mb_strimwidth($labels[$key] ?? (string)$key, 0, 80, '…') . ': ' . implode(' ', $messages);
                ?>
                <li>
                    <?php if (!isset($targets[$key])) : ?>
                        <?= h(implode(' ', $messages)) ?>
                    <?php else : ?>
                        <a class="alert-link d-inline-block py-1" href="#<?= h($targets[$key]) ?>">
                            <?= h($label) ?>
                        </a>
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
<?php // The saved report these answers start from; a save against a report someone else changed is refused. ?>
<input type="hidden" name="state" value="<?= h($stateToken) ?>">
<?= $this->element('Reports.form_renderer', [
    'schema' => $schema,
    'answers' => $answers,
    'errors' => $errors,
    'cellErrors' => $cellErrors,
    'pickerChoices' => $pickerChoices,
    'selectedLabels' => $selectedLabels,
    'gatheringSearchUrl' => $gatheringSearchUrl,
    'idPrefix' => 'report',
    'blocks' => $blocks,
    'withheldKeys' => $withheldKeys,
    'dependentKeys' => $dependentKeys,
    'removedSections' => $removedSections,
    'reportBranchId' => $reportBranchId,
]) ?>
<section class="card mb-3" aria-labelledby="report-recipients-heading">
    <div class="card-body">
        <h2 class="h5" id="report-recipients-heading"><?= __('Who receives this report') ?></h2>
        <div data-reports-recipients-target="list" aria-live="polite" aria-busy="false">
            <p class="mb-0 text-body-secondary"><?= __('Working out who receives this report…') ?></p>
        </div>
        <?php
        // The list posts as tell[]; the marker says an empty list means nobody.
        $tellEmptyHidden = $tell === [] ? '' : ' hidden';
        ?>
        <div class="border-top mt-3 pt-3" data-controller="reports-tell"
            data-reports-tell-max-value="<?= ReportSharing::MAX_MEMBERS ?>"
            data-action="autocomplete.change->reports-tell#picked">
            <h3 class="h6" id="report-tell-heading"><?= __('Tell other members') ?></h3>
            <p class="small text-body-secondary mb-2" id="report-tell-help">
                <?= __(
                    'They get an email when you submit, and can read this report in {0} after signing in. '
                    . 'The email never includes your answers, and sensitive answers stay hidden from them.',
                    h($this->KMP->getAppSetting('KMP.ShortSiteTitle')),
                ) ?>
            </p>
            <input type="hidden" name="tell_listed" value="1">
            <ul class="list-unstyled mb-2" aria-labelledby="report-tell-heading" data-reports-tell-target="list">
                <?php foreach ($tell as $member) : ?>
                    <li class="d-flex align-items-center gap-2 mb-1" data-reports-tell-target="item"
                        data-member="<?= h($member['public_id']) ?>">
                        <span><?= h($member['name']) ?></span>
                        <input type="hidden" name="tell[]" value="<?= h($member['public_id']) ?>">
                        <button type="button" class="btn btn-sm btn-outline-secondary"
                            data-action="reports-tell#remove"
                            aria-label="<?= h(__('Remove {0}', $member['name'])) ?>">
                            <?= __('Remove') ?>
                        </button>
                    </li>
                <?php endforeach; ?>
            </ul>
            <p class="small text-body-secondary mb-2" data-reports-tell-target="empty"<?= $tellEmptyHidden ?>>
                <?= __('Nobody else yet.') ?>
            </p>
            <?= $this->element('autoCompleteControl', [
                'Form' => $this->Form,
                'inputField' => 'tell_search',
                'resultField' => 'tell_pick',
                'url' => $this->Url->build('/members/auto-complete'),
                'label' => __('Add a member'),
                'required' => false,
                'allowOtherValues' => false,
                'minLength' => 3,
                'additionalAttrs' => ['id' => 'report-tell', 'describedBy' => 'report-tell-help'],
            ]) ?>
            <p class="visually-hidden" role="status" data-reports-tell-target="status"></p>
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
