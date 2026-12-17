<?php
declare(strict_types=1);

/**
 * One report as filed, with its history and the reviewer's actions.
 *
 * @var \App\View\AppView $this
 * @var \Reports\Model\Entity\Submission $submission
 * @var array<string, mixed> $schema
 * @var bool $showSensitive
 * @var array<string, array<string, mixed>> $blocks
 * @var bool $canReturn
 * @var bool $canMarkReviewed
 * @var bool $canFile
 * @var \Cake\I18n\Date|null $dueOn
 * @var array<string, array{removed_at: \Cake\I18n\DateTime, reason: string}> $removals By section key; '' is
 *   the whole report.
 * @var bool $canRemoveData
 * @var string|null $confirmation The form's confirmation message, right after the filer submitted.
 * @var list<array{reason: string, label: string, emailed: bool, member_id: int|null}> $told Who was told the
 *   report was submitted.
 * @var list<array{id: int, name: string, email: string, added_by: string|null, added_on: \Cake\I18n\DateTime|null}> $sharedWith
 *   Members someone chose to tell.
 * @var bool $canShare Whether the member may tell another member.
 */

use Reports\Model\Entity\Submission;
use Reports\Services\ReportPeriods;
use Reports\Services\RetentionService;
use Reports\Services\SubmissionAnswers;

$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . h($submission->form->name);
$this->KMP->endBlock();

$wholeRemoved = $removals[''] ?? null;
$sections = $wholeRemoved !== null ? [] : (new SubmissionAnswers())->forReading(
    $schema,
    (array)$submission->answers,
    $showSensitive,
    array_values(array_filter(array_map('strval', array_keys($removals)))),
);
$removalText = fn(array $removal): string => $removal['reason'] === RetentionService::REASON_RETENTION
    ? __('Removed under the retention policy on {0}.', $this->Timezone->format($removal['removed_at'], 'j M Y'))
    : __('Removed on {0}.', $this->Timezone->format($removal['removed_at'], 'j M Y'));
// Returned and then removed whole: it can't be sent again, so it doesn't read as waiting for the filer.
$removedWhileReturned = $wholeRemoved !== null && $submission->status === Submission::STATUS_RETURNED;
// Whether the report is back with the filer because an officer above returned it, or because someone who
// files it reopened it: the last of the two in its history.
$backBy = null;
foreach ((array)$submission->submission_revisions as $revision) {
    $backBy = in_array($revision->action, ['returned', 'reopened'], true) ? $revision->action : $backBy;
}
$statusLabels = [
    Submission::STATUS_DRAFT => __('Draft'),
    Submission::STATUS_SUBMITTED => __('Submitted'),
    Submission::STATUS_RETURNED => match (true) {
        $removedWhileReturned => __('Returned, then removed'),
        $backBy === 'reopened' => __('Reopened by the filer'),
        default => __('Returned to the filer'),
    },
];
$late = $submission->submitted_at !== null && $submission->obligation !== null
    && $submission->submitted_at > $submission->obligation->due_at;
$actionLabels = [
    'submitted' => __('Submitted'),
    'resubmitted' => __('Submitted again'),
    'returned' => __('Returned'),
    'reopened' => __('Reopened to change it'),
    'reviewed' => __('Marked reviewed'),
    'corrected' => __('Corrected'),
];
?>
<div class="row align-items-start mb-3">
    <div class="col">
        <h3><?= $this->element('backButton') ?> <?= h($submission->form->name) ?></h3>
        <p class="mb-1">
            <?php if ($submission->office !== null) : ?>
                <?= h($submission->office->name) ?>, <?= h($submission->branch->name ?? '') ?>
            <?php endif; ?>
            <?php if ($submission->gathering !== null) : ?>
                · <?= __('About: {0}', h($submission->gathering->name)) ?>
            <?php endif; ?>
            <?php if ($submission->period_start) : ?>
                · <?= h(ReportPeriods::label($submission->period_start, $submission->period_end)) ?>
            <?php endif; ?>
            <?php if ($dueOn !== null) : ?>
                · <?= __('Due {0}', $dueOn->format('j M Y')) ?>
            <?php endif; ?>
        </p>
        <p class="mb-0">
            <?php $badge = $submission->status === Submission::STATUS_RETURNED && !$removedWhileReturned
                ? 'warning' : 'secondary'; ?>
            <span class="badge text-bg-<?= $badge ?>">
                <?= h($statusLabels[$submission->status] ?? $submission->status) ?>
            </span>
            <?php if ($late) : ?>
                <span class="badge text-bg-danger"><?= __('Filed late') ?></span>
            <?php endif; ?>
            <?php if ($submission->reviewed_at !== null) : ?>
                <span class="badge text-bg-success text-wrap text-break mw-100">
                    <?= __('Reviewed by {0}', h($submission->reviewed_by->sca_name ?? '')) ?>
                </span>
            <?php endif; ?>
            <?php if ($submission->submitted_at !== null) : ?>
                <?= __(
                    'Filed by {0} on {1}',
                    h($submission->submitted_by->sca_name ?? ''),
                    h($this->Timezone->format($submission->submitted_at, 'j M Y g:i A')),
                ) ?>
                <?php if (!in_array($submission->submitted_capacity, ['officer', null], true)) : ?>
                    <?php $capacity = $submission->submitted_capacity; ?>
                    (<?= h(Submission::CAPACITIES[$capacity] ?? $capacity) ?>)
                <?php endif; ?>
            <?php endif; ?>
        </p>
    </div>
    <div class="col-auto d-flex flex-wrap gap-2">
        <?php if ($canFile) : ?>
            <?= $this->Html->link(
                $submission->status === Submission::STATUS_DRAFT ? __('Continue') : __('Change and submit again'),
                $submission->isCatalog()
                    ? ['action' => 'fill', $submission->id]
                    : ['action' => 'file', $submission->obligation_id],
                ['class' => 'btn btn-primary btn-sm'],
            ) ?>
        <?php endif; ?>
        <?php if ($canMarkReviewed && $submission->reviewed_at === null) : ?>
            <?= $this->Form->postLink(__('Mark reviewed'), ['action' => 'markReviewed', $submission->id], [
                'class' => 'btn btn-outline-success btn-sm',
            ]) ?>
        <?php endif; ?>
    </div>
</div>

<?php if ($confirmation !== null) : ?>
    <div class="alert alert-success" role="status">
        <h4 class="h6"><?= __('What happens next') ?></h4>
        <p class="mb-0"><?= nl2br(h($confirmation)) ?></p>
    </div>
<?php endif; ?>

<?php if ($wholeRemoved === null && !$showSensitive && (new SubmissionAnswers())->sensitiveKeys($schema) !== []) : ?>
    <p class="small text-body-secondary"><?= __('Sensitive answers are withheld from you.') ?></p>
<?php endif; ?>

<?php if ($wholeRemoved !== null) : ?>
    <div class="alert alert-secondary" role="status">
        <?= h($removalText($wholeRemoved)) ?>
        <?= __('Only the record that this report was filed is kept.') ?>
        <?php if ($removedWhileReturned) : ?>
            <?= __('It had been returned for changes and was not sent again before it was removed, so nothing '
                . 'more can be filed for it.') ?>
            <?php if ($submission->obligation_id !== null) : ?>
                <?= __('The compliance view lists it as "Removed while returned", not as overdue.') ?>
            <?php endif; ?>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php foreach ($sections as $i => $section) : ?>
    <section class="mb-4" aria-labelledby="report-section-<?= $i ?>">
        <h4 class="h5" id="report-section-<?= $i ?>"><?= h($section['title']) ?></h4>
        <?php if ($section['removed']) : ?>
            <p class="text-body-secondary"><?= h($removalText($removals[$section['key']])) ?></p>
        </section>
            <?php continue;
        endif; ?>
        <dl class="row">
            <?php foreach ($section['items'] as $item) :
                $field = $item['field'];
                if ($item['kind'] === 'display_text') :
                    continue;
                endif;
                if ($item['kind'] === 'heading') : ?>
                        <dt class="col-12"><h5 class="h6 mt-2 mb-0"><?= h($field['text'] ?? '') ?></h5></dt>
                <?php elseif ($item['kind'] === 'data_block') : ?>
                        <div class="col-12">
                            <?= $this->element('Reports.data_block', [
                                'field' => $field,
                                'block' => $blocks[$field['key']] ?? null,
                            ]) ?>
                        </div>
                <?php else : ?>
                        <dt class="col-sm-4"><?= h($item['label']) ?></dt>
                        <dd class="col-sm-8">
                            <?php if ($item['withheld']) : ?>
                                <em><?= __('Sensitive answer withheld') ?></em>
                            <?php elseif ($item['value'] === null) : ?>
                                <span class="text-body-secondary"><?= __('Not answered') ?></span>
                            <?php elseif (is_array($item['value']) && isset($item['value']['rows'])) : ?>
                                <div class="table-responsive">
                                    <table class="table table-sm mb-0">
                                        <caption class="visually-hidden"><?= h($item['label']) ?></caption>
                                        <thead>
                                            <tr>
                                                <?php foreach ($item['value']['columns'] as $column) : ?>
                                                    <th scope="col"><?= h($column) ?></th>
                                                <?php endforeach; ?>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($item['value']['rows'] as $row) : ?>
                                                <tr>
                                                    <?php foreach ($row as $cell) : ?>
                                                        <td><?= h($cell) ?></td>
                                                    <?php endforeach; ?>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php elseif (is_array($item['value'])) : ?>
                                <ul class="mb-0">
                                    <?php foreach ($item['value'] as $value) : ?>
                                        <li><?= h($value) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php else : ?>
                                <?= nl2br(h($item['value'])) ?>
                            <?php endif; ?>
                        </dd>
                <?php endif;
            endforeach; ?>
        </dl>
    </section>
<?php endforeach; ?>

<?php if ($submission->status !== Submission::STATUS_DRAFT) :
    $siteTitle = (string)$this->KMP->getAppSetting('KMP.ShortSiteTitle');
    $toldNotes = [
        'submitter' => __('filed it'),
        'owning' => __('receives the report'),
        'upline' => __('the office above'),
        'extra' => __('copy'),
        'conditional' => __('copy, because of the answers'),
    ];
    $toldOffices = array_values(array_filter($told, fn(array $row): bool => $row['reason'] !== 'added'));
    ?>
    <section class="card mb-4" aria-labelledby="told-heading">
        <div class="card-body">
            <h4 class="h6 card-title" id="told-heading"><?= __('Who was told') ?></h4>
            <?php if ($toldOffices === []) : ?>
                <p class="mb-2"><?= __('No email is recorded for this report.') ?></p>
            <?php else : ?>
                <ul class="mb-2">
                    <?php foreach ($toldOffices as $row) : ?>
                        <li>
                            <?= h($row['label']) ?>
                            <?php $toldNote = $toldNotes[$row['reason']] ?? $row['reason']; ?>
                            <span class="text-body-secondary">(<?= h($toldNote) ?>)</span>
                            <?php if (!$row['emailed']) : ?>
                                <span class="small text-body-secondary">
                                    — <?= __('no email address, so no email was sent') ?>
                                </span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if ($sharedWith !== []) : ?>
                <h5 class="h6" id="shared-heading"><?= __('Members also told') ?></h5>
                <ul class="list-unstyled mb-2" aria-labelledby="shared-heading">
                    <?php foreach ($sharedWith as $member) : ?>
                        <li class="d-flex flex-wrap align-items-center gap-2 mb-1">
                            <span>
                                <?= h($member['name']) ?>
                                <?php if ($member['added_by'] !== null && $member['added_on'] !== null) : ?>
                                    <?php $addedOn = $this->Timezone->format($member['added_on'], 'j M Y'); ?>
                                    <span class="small text-body-secondary">
                                        — <?= __('added by {0} on {1}', h($member['added_by']), h($addedOn)) ?>
                                    </span>
                                <?php endif; ?>
                                <?php if (filter_var($member['email'], FILTER_VALIDATE_EMAIL) === false) : ?>
                                    <span class="small text-body-secondary">
                                        — <?= __('no email address, so no email was sent') ?>
                                    </span>
                                <?php endif; ?>
                            </span>
                            <?php if ($canShare) : ?>
                                <?= $this->Form->postButton(
                                    __('Remove'),
                                    ['action' => 'unshare', $submission->id],
                                    [
                                        'data' => ['member_id' => $member['id']],
                                        'class' => 'btn btn-sm btn-outline-secondary',
                                        'aria-label' => __('Remove {0}', $member['name']),
                                        'form' => ['class' => 'd-inline'],
                                    ],
                                ) ?>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <p class="small text-body-secondary<?= $canShare ? '' : ' mb-0' ?>">
                <?= __(
                    'Emails say only that the report was filed. Everyone listed reads it in {0} after signing in.',
                    h($siteTitle),
                ) ?>
            </p>
            <?php if ($canShare) : ?>
                <?= $this->Form->create(null, ['url' => ['action' => 'share', $submission->id]]) ?>
                <?= $this->element('autoCompleteControl', [
                    'Form' => $this->Form,
                    'inputField' => 'tell_search',
                    'resultField' => 'tell_member',
                    'url' => $this->Url->build('/members/auto-complete'),
                    'label' => __('Tell another member'),
                    'required' => true,
                    'allowOtherValues' => false,
                    'minLength' => 3,
                    'additionalAttrs' => ['id' => 'report-tell', 'describedBy' => 'report-tell-help'],
                ]) ?>
                <p class="small text-body-secondary mt-1 mb-2" id="report-tell-help">
                    <?= __(
                        'They are emailed that this report was filed and can then read it here. Sensitive '
                        . 'answers stay hidden from them.',
                    ) ?>
                </p>
                <?= $this->Form->button(__('Tell them'), ['class' => 'btn-outline-primary btn-sm']) ?>
                <?= $this->Form->end() ?>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<?php if ($canReturn) : ?>
    <section class="card mb-4" aria-labelledby="return-heading">
        <div class="card-body">
            <h4 class="h6 card-title" id="return-heading"><?= __('Return to the filer') ?></h4>
            <?= $this->Form->create(null, ['url' => ['action' => 'returnReport', $submission->id]]) ?>
            <?= $this->Form->control('comment', [
                'type' => 'textarea',
                'rows' => 3,
                'label' => __('What needs changing'),
                'required' => true,
                'aria-describedby' => 'return-comment-help',
            ]) ?>
            <p class="small text-body-secondary" id="return-comment-help">
                <?= __('The filer is emailed that the report was returned, and reads this on the report.') ?>
            </p>
            <?= $this->Form->button(__('Return report'), ['class' => 'btn-outline-warning btn-sm']) ?>
            <?= $this->Form->end() ?>
        </div>
    </section>
<?php endif; ?>

<?php if ($canRemoveData && $wholeRemoved === null) :
    $parts = ['' => __('The whole report (keeps only its bare record)')];
    foreach ($sections as $section) {
        if (!$section['removed'] && $section['key'] !== '') {
            $parts[$section['key']] = __('Section: {0}', $section['title']);
        }
    } ?>
    <section class="card mb-4 border-danger-subtle" aria-labelledby="remove-heading">
        <div class="card-body">
            <h4 class="h6 card-title" id="remove-heading"><?= __('Remove report data') ?></h4>
            <p class="small"><?= __('Removes answers from the report and its history now, ahead of any '
                . 'retention policy. This can\'t be undone.') ?></p>
            <?= $this->Form->create(null, ['url' => ['action' => 'removeData', $submission->id]]) ?>
            <?= $this->Form->control('part', [
                'type' => 'select',
                'options' => $parts,
                'label' => __('What to remove'),
            ]) ?>
            <?= $this->Form->control('reason', [
                'type' => 'textarea',
                'rows' => 2,
                'label' => __('Why'),
                'required' => true,
            ]) ?>
            <?= $this->Form->button(__('Remove data'), [
                'class' => 'btn-outline-danger btn-sm',
                'data-controller' => 'confirmation',
                'data-action' => 'confirmation#confirm',
                'data-confirmation-message-value' => __('Remove this data now? It can\'t be undone.'),
                'data-confirmation-title-value' => __('Remove report data'),
                'data-confirmation-confirm-label-value' => __('Remove'),
            ]) ?>
            <?= $this->Form->end() ?>
        </div>
    </section>
<?php endif; ?>

<section aria-labelledby="history-heading">
    <h4 class="h6" id="history-heading"><?= __('History') ?></h4>
    <ol class="list-unstyled">
        <?php foreach ((array)$submission->submission_revisions as $revision) : ?>
            <li class="mb-1">
                <?= h($this->Timezone->format($revision->created, 'j M Y g:i A')) ?>:
                <?= h($actionLabels[$revision->action] ?? $revision->action) ?>
                <?= __('by {0}', h($revision->actor->sca_name ?? '')) ?>
                <?php if ($revision->comment) : ?>
                    <div class="small ms-3">“<?= h($revision->comment) ?>”</div>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ol>
</section>
