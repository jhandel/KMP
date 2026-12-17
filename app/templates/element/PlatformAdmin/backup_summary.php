<?php
declare(strict_types=1);

/**
 * @var array<string, mixed> $backup
 * @var string $backupTypeLabel
 */
$times = [
    'created_at' => __('Created'),
    'completed_at' => __('Completed'),
    'retention_until' => __('Retain until'),
];
?>
<div class="d-flex gap-2 align-items-center flex-wrap">
    <strong><?= h($backupTypeLabel) ?></strong>
    <?= $this->element('PlatformAdmin/status', ['status' => $backup['status']]) ?>
    <?php if ($backup['object_size_bytes'] !== null) : ?>
        <span><?= __('{0} bytes', number_format((int)$backup['object_size_bytes'])) ?></span>
    <?php endif; ?>
    <?php if (!empty($backup['has_error'])) : ?>
        <span><?= __('Error recorded') ?></span>
    <?php endif; ?>
</div>
<dl class="d-flex flex-wrap gap-2 column-gap-4 my-2 small">
    <?php foreach ($times as $field => $label) : ?>
        <div>
            <dt><?= h($label) ?></dt>
            <dd class="mb-0"><?= $backup[$field] ? h($backup[$field]) . ' UTC' : '—' ?></dd>
        </div>
    <?php endforeach; ?>
</dl>
