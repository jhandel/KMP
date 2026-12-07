<?php
declare(strict_types=1);

// phpcs:disable Generic.Files.LineLength.TooLong

/**
 * A kingdom's form submitted for the template library: review, publish or decline.
 *
 * @var \App\View\AppView $this
 * @var array<string, mixed> $submission
 * @var list<array{title: string, questions: list<string>}> $outline
 * @var list<string> $problems
 * @var list<array<string, mixed>> $templates
 */
$this->assign('title', __('Submitted form: {0}', (string)$submission['form_name']));
$link = fn(string $action, ?string $id = null): array => array_filter(['prefix' => 'PlatformAdmin', 'controller' => 'ReportTemplates', 'action' => $action, $id], fn($v) => $v !== null);
$pending = $submission['status'] === 'pending';
$document = $submission['document'];
$templateOptions = [];
foreach ($templates as $template) {
    $templateOptions[(string)$template['id']] = __('{0} (now version {1})', (string)$template['name'], (int)$template['version']);
}
?>
<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-start gap-2 mb-3">
    <div>
        <h1 class="h2 mb-1"><?= h((string)$submission['form_name']) ?></h1>
        <p class="text-muted mb-0">
            <?= __('Submitted by {0} of {1} on {2}', h((string)($submission['submitted_by_name'] ?? __('a member'))), h((string)$submission['tenant_name']), h((string)$submission['submitted_at'])) ?>
            <?php if (!empty($submission['submitted_by_email'])) : ?>
                · <a href="mailto:<?= h((string)$submission['submitted_by_email']) ?>"><?= h((string)$submission['submitted_by_email']) ?></a>
            <?php endif; ?>
        </p>
    </div>
    <div class="d-flex gap-2">
        <?= $this->Html->link(__('Download'), $link('downloadSubmission', (string)$submission['id']), ['class' => 'btn btn-outline-primary', 'download' => true]) ?>
        <?= $this->Html->link(__('Back to templates'), $link('index'), ['class' => 'btn btn-outline-secondary']) ?>
    </div>
</div>

<?php if (!empty($submission['note'])) : ?>
    <figure class="mb-3">
        <figcaption class="fw-semibold"><?= __('Their note') ?></figcaption>
        <blockquote class="mb-0"><?= nl2br(h((string)$submission['note'])) ?></blockquote>
    </figure>
<?php endif; ?>
<?php if (!$pending) : ?>
    <div class="alert alert-secondary" role="status">
        <?= $submission['status'] === 'published' ? __('Published by {0} on {1}.', h((string)$submission['reviewed_by']), h((string)$submission['reviewed_at'])) : __('Declined by {0} on {1}.', h((string)$submission['reviewed_by']), h((string)$submission['reviewed_at'])) ?>
        <?php if (!empty($submission['review_note'])) :
            ?> <?= h((string)$submission['review_note']) ?><?php
        endif; ?>
    </div>
<?php endif; ?>
<?php if ($problems !== []) : ?>
    <div class="alert alert-danger" role="alert">
        <p class="mb-1"><?= __('This form can\'t be published as it is:') ?></p>
        <ul class="mb-0"><?php foreach ($problems as $problem) :
            ?><li><?= h($problem) ?></li><?php
                         endforeach; ?></ul>
    </div>
<?php endif; ?>

<div class="row g-4">
    <section class="col-lg-7" aria-labelledby="questions-heading">
        <div class="card"><div class="card-body">
            <h2 class="h5" id="questions-heading"><?= __('Questions') ?></h2>
            <?php if (!empty($document['description'])) :
                ?><p><?= h((string)$document['description']) ?></p><?php
            endif; ?>
            <?php foreach ($outline as $section) : ?>
                <h3 class="h6 mt-3"><?= h($section['title']) ?></h3>
                <ul class="mb-0">
                    <?php foreach ($section['questions'] as $question) : ?>
                        <li><?= h($question) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endforeach; ?>
        </div></div>
    </section>
    <?php if ($pending) : ?>
        <div class="col-lg-5">
            <section class="card mb-3" aria-labelledby="publish-heading"><div class="card-body">
                <h2 class="h5" id="publish-heading"><?= __('Publish') ?></h2>
                <?= $this->Form->create(null, ['url' => $link('review', (string)$submission['id'])]) ?>
                <?= $this->Form->hidden('outcome', ['value' => 'publish']) ?>
                <?= $this->Form->control('template_id', ['type' => 'select', 'label' => __('Publish as'), 'options' => $templateOptions, 'empty' => __('A new template'), 'required' => false]) ?>
                <?= $this->Form->control('change_summary', ['label' => __('Note for designers'), 'required' => false]) ?>
                <?= $this->Form->control('review_note', ['label' => __('Note on the review'), 'required' => false]) ?>
                <?= $this->Form->button(__('Publish'), ['class' => 'btn btn-primary', 'disabled' => $problems !== []]) ?>
                <?= $this->Form->end() ?>
            </div></section>
            <section class="card" aria-labelledby="decline-heading"><div class="card-body">
                <h2 class="h5" id="decline-heading"><?= __('Decline') ?></h2>
                <?= $this->Form->create(null, ['url' => $link('review', (string)$submission['id'])]) ?>
                <?= $this->Form->hidden('outcome', ['value' => 'decline']) ?>
                <?= $this->Form->control('review_note', ['id' => 'decline-review-note', 'label' => __('Why'), 'required' => false]) ?>
                <?= $this->Form->button(__('Decline'), ['class' => 'btn btn-outline-danger']) ?>
                <?= $this->Form->end() ?>
            </div></section>
        </div>
    <?php endif; ?>
</div>
