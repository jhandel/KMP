<?php
declare(strict_types=1);

// phpcs:disable Generic.Files.LineLength.TooLong

/** @var array<string, mixed> $tenant */
?>
<?= $this->element('PlatformAdmin/status', ['status' => $tenant['risk_level']]) ?>
<?php if ($tenant['attention']) : ?>
    <ul class="list-unstyled mb-0 mt-1">
        <?php foreach ($tenant['attention'] as $reason) : ?>
            <li><?= h($reason) ?></li>
        <?php endforeach; ?>
    </ul>
<?php elseif ($tenant['risk_level'] === 'unknown' && $tenant['available'] && !$tenant['request_count']) : ?>
    <div class="text-body-secondary"><?= __('No traffic recorded in 24 hours.') ?></div>
<?php elseif ($tenant['backup_status'] === 'pending') : ?>
    <div class="text-body-secondary"><?= __('Waiting for the first scheduled backup.') ?></div>
<?php endif; ?>
<?php if ($tenant['active_job']) : ?>
    <div class="mt-1">
        <?= $this->Html->link(ucfirst(str_replace('_', ' ', $tenant['active_job']['job_type'])) . ' · ' . $tenant['active_job']['status'], ['controller' => 'Operations', 'action' => 'job', $tenant['active_job']['id']]) ?>
    </div>
<?php endif; ?>
