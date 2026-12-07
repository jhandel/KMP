<?php
declare(strict_types=1);

/**
 * The platform template library: forms every kingdom can start from.
 *
 * @var \App\View\AppView $this
 * @var list<array<string, mixed>>|null $templates Null when the library can't be reached.
 */

$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . __('Start from a template');
$this->KMP->endBlock();

$byCategory = [];
foreach ($templates ?? [] as $template) {
    $byCategory[(string)($template['category'] ?: __('Other'))][] = $template;
}
?>

<div class="row align-items-start mb-3">
    <div class="col">
        <h3><?= $this->element('backButton') ?> <?= __('Start from a template') ?></h3>
        <p class="text-body-secondary mb-0">
            <?= __('Forms shared by the platform for every kingdom. Starting from one makes a draft copy that is '
                . 'yours to change; the template never changes your form.') ?>
        </p>
    </div>
    <div class="col-auto">
        <?= $this->Html->link(
            __('Import a file instead'),
            ['action' => 'import'],
            ['class' => 'btn btn-outline-secondary'],
        ) ?>
    </div>
</div>

<?php if ($templates === null) : ?>
    <div class="alert alert-warning" role="status">
        <?= __('The template library can\'t be reached right now. Try again later, or import a file.') ?>
    </div>
<?php elseif ($templates === []) : ?>
    <div class="alert alert-info" role="status"><?= __('The template library is empty.') ?></div>
<?php else : ?>
    <?php foreach ($byCategory as $category => $list) : ?>
        <section class="mb-4" aria-labelledby="<?= h('templates-' . md5($category)) ?>">
            <h2 class="h5" id="<?= h('templates-' . md5($category)) ?>"><?= h($category) ?></h2>
            <ul class="list-group">
                <?php foreach ($list as $template) : ?>
                    <li class="list-group-item d-flex flex-wrap justify-content-between align-items-start gap-2">
                        <div>
                            <?= $this->Html->link(
                                (string)$template['name'],
                                ['action' => 'template', $template['id']],
                                ['class' => 'fw-semibold'],
                            ) ?>
                            <span class="small text-body-secondary">
                                · <?= h((string)($template['department'] ?? '')) ?>
                                · <?= __('Version {0}', (int)$template['version']) ?>
                            </span>
                            <?php if (!empty($template['description'])) : ?>
                                <div class="small"><?= h((string)$template['description']) ?></div>
                            <?php endif; ?>
                        </div>
                        <?= $this->Html->link(__('Use this template'), ['action' => 'useTemplate', $template['id']], [
                            'class' => 'btn btn-sm btn-primary',
                            'aria-label' => __('Use this template: {0}', (string)$template['name']),
                        ]) ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endforeach; ?>
<?php endif; ?>
