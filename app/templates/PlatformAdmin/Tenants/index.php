<?php
declare(strict_types=1);

// phpcs:disable Generic.Files.LineLength.TooLong

/**
 * @var \App\View\AppView $this
 * @var array<string, mixed>|null $directory
 */
$this->assign('title', __('Tenants'));
$filterFields = [
    'status' => [__('Status'), ['' => __('All statuses'), 'active' => __('Active'), 'suspended' => __('Suspended'), 'archived' => __('Archived'), 'provisioning' => __('Provisioning'), 'failed' => __('Failed')]],
    'health' => [__('Health'), ['' => __('All checks'), 'attention' => __('Needs attention'), 'critical' => __('Critical'), 'warning' => __('Warning'), 'healthy' => __('Healthy'), 'pending' => __('Pending'), 'unknown' => __('Limited data'), 'inactive' => __('Not monitored')]],
    'sort' => [__('Sort by'), ['name' => __('Name'), 'health' => __('Health')]],
];
?>
<header class="d-flex align-items-center flex-wrap justify-content-between gap-2 mb-3">
    <h1 class="h2 mb-0"><?= __('Tenants') ?></h1>
    <?= $this->Html->link($this->Icon->render('plus') . ' ' . __('Create tenant'), ['action' => 'add'], ['class' => 'btn btn-primary', 'escapeTitle' => false]) ?>
</header>
<?php if ($directory === null) : ?>
    <p class="alert alert-danger" role="alert"><?= __('The tenant directory could not be loaded. Check the platform database and try again.') ?></p>
<?php else : ?>
    <?= $this->element('PlatformAdmin/check_availability', ['checks' => $directory]) ?>
    <?php $filters = $directory['filters']; ?>
    <section class="card" aria-label="<?= __('Tenant directory') ?>">
        <div class="card-body border-bottom">
            <form method="get" action="<?= $this->Url->build(['action' => 'index']) ?>" class="row g-2 align-items-end" role="search" aria-label="<?= __('Find tenants') ?>">
                <div class="col-12 col-xl">
                    <label class="form-label" for="tenant-search"><?= __('Search tenants') ?></label>
                    <input class="form-control" type="search" id="tenant-search" name="q" maxlength="255" value="<?= h($filters['q']) ?>" placeholder="<?= __('Name, host, slug or region') ?>">
                </div>
                <?php foreach ($filterFields as $field => [$label, $choices]) : ?>
                    <div class="col-12 col-sm-4 col-xl-auto">
                        <label class="form-label" for="tenant-<?= $field ?>"><?= $label ?></label>
                        <select class="form-select" id="tenant-<?= $field ?>" name="<?= $field ?>">
                            <?php foreach ($choices as $key => $choice) : ?>
                                <option value="<?= h($key) ?>"<?= $filters[$field] === $key ? ' selected' : '' ?>><?= h($choice) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endforeach; ?>
                <div class="col-12 col-xl-auto">
                    <button class="btn btn-primary" type="submit"><?= __('Apply') ?></button>
                    <?= $this->Html->link(__('Reset'), ['action' => 'index'], ['class' => 'btn btn-outline-secondary']) ?>
                </div>
            </form>
        </div>
        <div class="card-header border-top-0 d-flex flex-wrap gap-2 justify-content-between">
            <strong role="status"><?= __('{0} of {1} tenants', $directory['total'], $directory['summary']['tenant_count']) ?></strong>
            <?php if ($directory['backup_window']) : ?>
                <span><?= __('Backup window of {0} hours', $directory['backup_window']) ?></span>
            <?php endif; ?>
        </div>
        <?php if ($directory['tenants']) : ?>
            <?= $this->element('PlatformAdmin/tenant_list', ['tenants' => $directory['tenants']]) ?>
        <?php elseif (!$directory['summary']['tenant_count']) : ?>
            <p class="card-body mb-0"><?= __('No tenants yet. Create a tenant to register your first kingdom.') ?></p>
        <?php else : ?>
            <p class="card-body mb-0"><?= __('No tenants match these filters.') ?> <?= $this->Html->link(__('Show all tenants'), ['action' => 'index']) ?></p>
        <?php endif; ?>
        <?php if ($directory['pages'] > 1) : ?>
            <nav class="card-footer d-flex align-items-center gap-3" aria-label="<?= __('Tenant pages') ?>">
                <?php if ($directory['page'] > 1) : ?>
                    <?= $this->Html->link(__('Previous'), ['action' => 'index', '?' => $filters + ['page' => $directory['page'] - 1]], ['class' => 'btn btn-sm btn-outline-secondary']) ?>
                <?php endif; ?>
                <?= __('Page {0} of {1}', $directory['page'], $directory['pages']) ?>
                <?php if ($directory['page'] < $directory['pages']) : ?>
                    <?= $this->Html->link(__('Next'), ['action' => 'index', '?' => $filters + ['page' => $directory['page'] + 1]], ['class' => 'btn btn-sm btn-outline-secondary']) ?>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    </section>
<?php endif; ?>
