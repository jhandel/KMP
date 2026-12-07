<?php
declare(strict_types=1);

// phpcs:disable Generic.Files.LineLength.TooLong

/**
 * One report template: details, questions, a new version and withdrawal.
 *
 * @var \App\View\AppView $this
 * @var array<string, mixed> $template
 * @var list<array{title: string, questions: list<string>}> $outline
 */
$this->assign('title', __('Report template: {0}', (string)$template['name']));
$link = fn(string $action, ?string $id = null): array => array_filter(['prefix' => 'PlatformAdmin', 'controller' => 'ReportTemplates', 'action' => $action, $id], fn($v) => $v !== null);
$withdrawn = $template['status'] !== 'published';
$document = $template['document'];
?>
<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-start gap-2 mb-3">
    <div>
        <h1 class="h2 mb-1"><?= h((string)$template['name']) ?></h1>
        <p class="text-muted mb-1">
            <?= h((string)($template['department'] ?? '')) ?>
            <?php if (!empty($template['category'])) :
                ?> · <?= h((string)$template['category']) ?><?php
            endif; ?>
            · <?= __('Version {0}', (int)$template['version']) ?>
            · <?= $withdrawn ? __('Withdrawn') : __('Published') ?>
        </p>
        <p class="text-muted mb-0 small"><?= __('Last published {0} by {1}', h((string)$template['published_at']), h((string)($template['published_by'] ?? ''))) ?></p>
    </div>
    <div class="d-flex gap-2">
        <?= $this->Html->link(__('Download'), $link('download', (string)$template['id']), ['class' => 'btn btn-outline-primary', 'download' => true]) ?>
        <?= $this->Html->link(__('Back to templates'), $link('index'), ['class' => 'btn btn-outline-secondary']) ?>
    </div>
</div>

<?php if (!empty($template['description'])) : ?>
    <p><?= h((string)$template['description']) ?></p>
<?php endif; ?>
<?php if (!empty($template['change_summary'])) : ?>
    <p><strong><?= __('What changed:') ?></strong> <?= h((string)$template['change_summary']) ?></p>
<?php endif; ?>

<div class="row g-4">
    <section class="col-lg-7" aria-labelledby="questions-heading">
        <div class="card"><div class="card-body">
            <h2 class="h5" id="questions-heading"><?= __('Questions') ?></h2>
            <?php foreach ($outline as $section) : ?>
                <h3 class="h6 mt-3"><?= h($section['title']) ?></h3>
                <ul class="mb-0">
                    <?php foreach ($section['questions'] as $question) : ?>
                        <li><?= h($question) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endforeach; ?>
            <?php if (!empty($document['catalog']) || !empty($document['schedules']) || !empty($document['triggers'])) : ?>
                <p class="mt-3 mb-0 text-muted"><?= __('Includes suggested filing, routing, schedule or gathering trigger settings.') ?></p>
            <?php endif; ?>
        </div></div>
    </section>
    <div class="col-lg-5">
        <section class="card mb-3" aria-labelledby="version-heading"><div class="card-body">
            <h2 class="h5" id="version-heading"><?= __('Publish a new version') ?></h2>
            <p class="small text-muted"><?= __('Replaces the template for new forms. Kingdoms that started from an earlier version are told a newer one exists.') ?></p>
            <?= $this->Form->create(null, ['type' => 'file', 'url' => $link('publish')]) ?>
            <?= $this->Form->hidden('template_id', ['value' => (string)$template['id']]) ?>
            <?= $this->Form->control('document_file', ['type' => 'file', 'label' => __('Report form file (.json)'), 'accept' => '.json,application/json', 'required' => true]) ?>
            <?= $this->Form->control('change_summary', ['label' => __('What changed'), 'required' => false]) ?>
            <?= $this->Form->button(__('Publish version {0}', (int)$template['version'] + 1), ['class' => 'btn btn-primary']) ?>
            <?= $this->Form->end() ?>
        </div></section>
        <section class="card" aria-labelledby="status-heading"><div class="card-body">
            <h2 class="h5" id="status-heading"><?= $withdrawn ? __('Publish again') : __('Withdraw') ?></h2>
            <p class="small text-muted"><?= $withdrawn
                ? __('Designers will see this template again.')
                : __('Designers stop seeing this template. Forms already started from it are not affected.') ?></p>
            <?= $this->Form->postButton(
                $withdrawn ? __('Publish again') : __('Withdraw template'),
                $link('status', (string)$template['id']),
                ['data' => ['status' => $withdrawn ? 'published' : 'withdrawn'], 'class' => $withdrawn ? 'btn btn-outline-primary' : 'btn btn-outline-danger'],
            ) ?>
        </div></section>
    </div>
</div>
