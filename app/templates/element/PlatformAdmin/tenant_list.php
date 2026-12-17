<?php
declare(strict_types=1);

// phpcs:disable Generic.Files.LineLength.TooLong

/**
 * @var \App\View\AppView $this
 * @var list<array<string, mixed>> $tenants
 */
?>
<ul class="list-group list-group-flush">
    <?php foreach ($tenants as $row) : ?>
        <?php $link = ['prefix' => 'PlatformAdmin', 'controller' => 'Tenants', $row['slug']]; ?>
        <li class="list-group-item py-3">
            <div class="row gy-2 align-items-center">
                <div class="col-12 col-lg-4">
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <?= $this->Html->link($row['display_name'], ['action' => 'view'] + $link, ['class' => 'fw-semibold fs-6']) ?>
                        <?= $this->element('PlatformAdmin/status', ['status' => $row['status']]) ?>
                    </div>
                    <div><?= h($row['primary_host'] ?: __('No primary host')) ?></div>
                    <span class="text-body-secondary"><?= h($row['slug']) ?> · <?= h($row['region']) ?></span>
                </div>
                <div class="col-12 col-sm-6 col-lg-4">
                    <span class="visually-hidden"><?= __('Health') ?></span>
                    <?= $this->element('PlatformAdmin/tenant_checks', ['tenant' => $row]) ?>
                </div>
                <div class="col-12 col-sm-6 col-lg-4">
                    <div class="d-flex align-items-center flex-wrap gap-2">
                        <?= $this->Html->link(__('Backups'), ['action' => 'backups'] + $link, ['aria-label' => __('Backups for {0}', $row['display_name'])]) ?>
                        <?= $this->element('PlatformAdmin/status', ['status' => $row['backup_status']]) ?>
                    </div>
                    <?php if ($row['backup_completed_at']) : ?>
                        <div class="text-body-secondary"><?= h($row['backup_completed_at']) ?> UTC</div>
                    <?php endif; ?>
                    <?= $this->Html->link(__('Configuration'), ['action' => 'config'] + $link, ['class' => 'd-inline-block mt-1', 'aria-label' => __('Configuration for {0}', $row['display_name'])]) ?>
                </div>
            </div>
        </li>
    <?php endforeach; ?>
</ul>
