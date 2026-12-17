<?php
declare(strict_types=1);

/** @var array<string, mixed> $checks */
?>
<?php if (!$checks['telemetry_available'] || !$checks['jobs_available'] || !$checks['backup_window']) : ?>
    <div class="alert alert-warning" role="status">
        <?php if (!$checks['telemetry_available']) : ?>
            <?= __('Traffic data is unavailable.') ?>
        <?php endif; ?>
        <?php if (!$checks['jobs_available']) : ?>
            <?= __('Job status is unavailable.') ?>
        <?php endif; ?>
        <?php if (!$checks['backup_window']) : ?>
            <?= __('Backup coverage could not be verified.') ?>
        <?php endif; ?>
        <?= __('Only available checks are shown.') ?>
    </div>
<?php endif; ?>
