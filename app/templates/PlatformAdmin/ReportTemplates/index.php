<?php
declare(strict_types=1);

// phpcs:disable Generic.Files.LineLength.TooLong

/**
 * Report form library: templates, submissions waiting for review and recent reviews.
 *
 * @var \App\View\AppView $this
 * @var list<array<string, mixed>> $templates
 * @var list<array<string, mixed>> $pending
 * @var list<array<string, mixed>> $reviewed
 * @var list<string> $missingStarters
 */
$this->assign('title', __('Report templates'));
$link = fn(string $action, ?string $id = null): array => array_filter(['prefix' => 'PlatformAdmin', 'controller' => 'ReportTemplates', 'action' => $action, $id], fn($v) => $v !== null);
?>
<h1 class="h2 mb-1"><?= __('Report templates') ?></h1>
<p class="text-muted"><?= __('Report forms every kingdom\'s designers can start from. A kingdom\'s copy never changes when a template does; its designer is told a newer version exists.') ?></p>

<section class="card mb-4" aria-labelledby="pending-heading">
    <div class="card-body">
        <h2 class="h5" id="pending-heading"><?= __('Waiting for review') ?></h2>
        <?php if ($pending === []) : ?>
            <p class="text-muted mb-0"><?= __('No kingdom has a form waiting for review.') ?></p>
        <?php else : ?>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th scope="col"><?= __('Form') ?></th><th scope="col"><?= __('Kingdom') ?></th><th scope="col"><?= __('Submitted by') ?></th><th scope="col"><?= __('Submitted') ?></th></tr></thead>
                    <tbody>
                    <?php foreach ($pending as $row) : ?>
                        <tr>
                            <td><?= $this->Html->link(h((string)$row['form_name']), $link('submission', (string)$row['id']), ['escape' => false]) ?></td>
                            <td><?= h((string)$row['tenant_name']) ?> <span class="text-muted">(<?= h((string)$row['tenant_slug']) ?>)</span></td>
                            <td><?= h((string)($row['submitted_by_name'] ?? '')) ?></td>
                            <td><?= h((string)$row['submitted_at']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="card mb-4" aria-labelledby="templates-heading">
    <div class="card-body">
        <h2 class="h5" id="templates-heading"><?= __('Templates') ?></h2>
        <div class="table-responsive">
            <table class="table table-sm align-middle">
                <thead><tr><th scope="col"><?= __('Name') ?></th><th scope="col"><?= __('Category') ?></th><th scope="col"><?= __('Department') ?></th><th scope="col"><?= __('Version') ?></th><th scope="col"><?= __('Status') ?></th><th scope="col"><?= __('Published') ?></th></tr></thead>
                <tbody>
                <?php foreach ($templates as $template) : ?>
                    <tr>
                        <td><?= $this->Html->link(h((string)$template['name']), $link('view', (string)$template['id']), ['escape' => false]) ?></td>
                        <td><?= h((string)($template['category'] ?? '')) ?></td>
                        <td><?= h((string)($template['department'] ?? '')) ?></td>
                        <td><?= (int)$template['version'] ?></td>
                        <td><?= $template['status'] === 'published' ? __('Published') : __('Withdrawn') ?></td>
                        <td><?= h((string)$template['published_at']) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($templates === []) :
                    ?><tr><td colspan="6" class="text-muted"><?= __('The library is empty.') ?></td></tr><?php
                endif; ?>
                </tbody>
            </table>
        </div>

        <div class="row g-4">
            <div class="col-lg-7">
                <?= $this->Form->create(null, ['type' => 'file', 'url' => $link('publish')]) ?>
                <fieldset>
                    <legend class="h6"><?= __('Publish a form file as a new template') ?></legend>
                    <?= $this->Form->control('document_file', ['type' => 'file', 'label' => __('Report form file (.json)'), 'accept' => '.json,application/json', 'required' => true]) ?>
                    <?= $this->Form->control('change_summary', ['label' => __('Note for designers'), 'required' => false]) ?>
                </fieldset>
                <?= $this->Form->button(__('Publish template'), ['class' => 'btn btn-primary']) ?>
                <?= $this->Form->end() ?>
            </div>
            <?php if ($missingStarters !== []) : ?>
                <div class="col-lg-5">
                    <h3 class="h6"><?= __('Starter forms') ?></h3>
                    <p class="mb-2">
                        <?= __n(
                            '{0} starter form shipped with the Reports module is not in the library yet.',
                            '{0} starter forms shipped with the Reports module are not in the library yet.',
                            count($missingStarters),
                            count($missingStarters),
                        ) ?>
                    </p>
                    <?= $this->Form->postButton(__('Publish the starter forms'), $link('publishStarters'), ['class' => 'btn btn-outline-primary']) ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</section>

<?php if ($reviewed !== []) : ?>
    <section class="card mb-4" aria-labelledby="reviewed-heading">
        <div class="card-body">
            <h2 class="h5" id="reviewed-heading"><?= __('Recently reviewed') ?></h2>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th scope="col"><?= __('Form') ?></th><th scope="col"><?= __('Kingdom') ?></th><th scope="col"><?= __('Outcome') ?></th><th scope="col"><?= __('Reviewed by') ?></th><th scope="col"><?= __('Reviewed') ?></th></tr></thead>
                    <tbody>
                    <?php foreach ($reviewed as $row) : ?>
                        <tr>
                            <td><?= $this->Html->link(h((string)$row['form_name']), $link('submission', (string)$row['id']), ['escape' => false]) ?></td>
                            <td><?= h((string)$row['tenant_name']) ?></td>
                            <td><?= $row['status'] === 'published' ? __('Published') : __('Declined') ?></td>
                            <td><?= h((string)($row['reviewed_by'] ?? '')) ?></td>
                            <td><?= h((string)($row['reviewed_at'] ?? '')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
<?php endif; ?>
