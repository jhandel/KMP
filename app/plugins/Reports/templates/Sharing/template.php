<?php
declare(strict_types=1);

/**
 * One template in the library: what it asks and how to use it.
 *
 * @var \App\View\AppView $this
 * @var array<string, mixed> $template
 * @var list<array{title: string, questions: list<string>}> $outline
 * @var bool $hasSettings
 */

$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . __('Template') . ' - ' . h((string)$template['name']);
$this->KMP->endBlock();
?>

<div class="row align-items-start mb-3">
    <div class="col">
        <h3><?= $this->element('backButton') ?> <?= h((string)$template['name']) ?></h3>
        <p class="text-body-secondary mb-1">
            <?= h((string)($template['department'] ?? '')) ?>
            <?php if (!empty($template['category'])) :
                ?> · <?= h((string)$template['category']) ?><?php
            endif; ?>
            · <?= __('Version {0}', (int)$template['version']) ?>
        </p>
        <?php if (!empty($template['description'])) : ?>
            <p class="mb-1"><?= h((string)$template['description']) ?></p>
        <?php endif; ?>
        <?php if (!empty($template['change_summary'])) : ?>
            <p class="mb-0 small">
                <strong><?= __('What changed in this version:') ?></strong>
                <?= h((string)$template['change_summary']) ?>
            </p>
        <?php endif; ?>
    </div>
    <div class="col-auto d-flex flex-wrap gap-2">
        <?= $this->Html->link(__('Download'), ['action' => 'downloadTemplate', $template['id']], [
            'class' => 'btn btn-outline-secondary',
            'download' => true,
        ]) ?>
        <?= $this->Html->link(__('Use this template'), ['action' => 'useTemplate', $template['id']], [
            'class' => 'btn btn-primary',
        ]) ?>
    </div>
</div>

<?php if ($hasSettings) : ?>
    <p class="text-body-secondary">
        <?= __('The template also suggests who files the form, who receives it, and when it is due. '
            . 'You choose whether to bring those settings when you use it.') ?>
    </p>
<?php endif; ?>

<?php foreach ($outline as $i => $section) : ?>
    <section class="mb-3" aria-labelledby="<?= 'template-section-' . $i ?>">
        <h2 class="h6" id="<?= 'template-section-' . $i ?>"><?= h($section['title']) ?></h2>
        <ul class="mb-0">
            <?php foreach ($section['questions'] as $question) : ?>
                <li><?= h($question) ?></li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endforeach; ?>
