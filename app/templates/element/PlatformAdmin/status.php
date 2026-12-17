<?php
declare(strict_types=1);

/** @var string $status */
$tone = match ($status) {
    'critical', 'failed', 'error', 'missing', 'blocked' => 'danger',
    'warning', 'overdue' => 'warning',
    'healthy', 'completed', 'current', 'ready' => 'success',
    'running', 'queued', 'provisioning', 'pending' => 'primary',
    default => 'secondary',
};
$label = match ($status) {
    'inactive' => __('Not monitored'),
    'unknown' => __('Limited data'),
    'not_applicable' => __('Not scheduled'),
    default => ucfirst(str_replace('_', ' ', $status)),
};
?>
<span class="badge bg-<?= $tone ?>-subtle text-<?= $tone ?>-emphasis"><?= h($label) ?></span>
