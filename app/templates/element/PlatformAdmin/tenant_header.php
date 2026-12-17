<?php
declare(strict_types=1);

// phpcs:disable Generic.Files.LineLength.TooLong

/**
 * @var \App\View\AppView $this
 * @var array<string, mixed> $tenant
 */
$pages = [
    'view' => __('Overview'),
    'edit' => __('Edit tenant'),
    'config' => __('Configuration'),
    'backups' => __('Backups'),
];
?>
<header class="mb-3">
    <?= $this->Html->link(__('All tenants'), ['action' => 'index'], ['class' => 'd-inline-block mb-2']) ?>
    <div class="d-flex align-items-center flex-wrap gap-2">
        <h1 class="h2 mb-0"><?= h($tenant['display_name']) ?></h1>
        <?= $this->element('PlatformAdmin/status', ['status' => $tenant['status']]) ?>
    </div>
    <div class="text-body-secondary mt-1"><?= h($tenant['slug']) ?> · <?= h($tenant['primary_host'] ?: __('No primary host')) ?></div>
</header>
<nav class="nav nav-tabs mb-3" aria-label="<?= __('Tenant pages') ?>">
    <?php foreach ($pages as $page => $label) : ?>
        <?php $current = $this->request->getParam('action') === $page; ?>
        <?= $this->Html->link($label, ['action' => $page, $tenant['slug']], [
            'class' => 'nav-link' . ($current ? ' active' : ''),
            'aria-current' => $current ? 'page' : null,
        ]) ?>
    <?php endforeach; ?>
</nav>
