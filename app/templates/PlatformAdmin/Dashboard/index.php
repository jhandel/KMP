<?php
declare(strict_types=1);

// phpcs:disable Generic.Files.LineLength.TooLong

/**
 * @var \App\View\AppView $this
 * @var array<string, mixed> $health
 * @var array<string, mixed> $fleet
 * @var bool $operationalDataAvailable
 * @var array<string, mixed> $backupReadiness
 * @var array<string, mixed> $releaseStatus
 */
$this->assign('title', __('Platform operations'));
$directory = ['controller' => 'Tenants', 'action' => 'index'];
$attention = $directory + ['?' => ['health' => 'attention', 'sort' => 'health']];
$operations = ['controller' => 'Operations'];
$summary = $fleet['summary'];
$totals = $operationalDataAvailable ? [
        [__('All tenants'), $summary['tenant_count'], $directory, 'building-community'],
        [__('Active'), $summary['active_tenants'], $directory + ['?' => ['status' => 'active']], 'circle-check'],
        [__('Needs attention'), $summary['attention_tenants'], $attention, 'alert-circle'],
        [__('Current backups'), $summary['backup_coverage_percent'] === null ? '—' : $summary['fresh_backups'] . ' / ' . $summary['active_tenants'], $operations + ['action' => 'backups'], 'database'],
    ] : [];
?>
<header class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <h1 class="h2 mb-0"><?= __('Platform operations') ?></h1>
    <div class="d-flex flex-wrap gap-2">
        <?= $this->Html->link($this->Icon->render('plus') . ' ' . __('Create tenant'), ['controller' => 'Tenants', 'action' => 'add'], ['class' => 'btn btn-primary', 'escapeTitle' => false]) ?>
    </div>
</header>
<?php if (!$operationalDataAvailable) : ?>
    <p class="alert alert-danger" role="alert"><?= __('Tenant checks are unavailable. Check the platform database and try again.') ?></p>
<?php else : ?>
    <?= $this->element('PlatformAdmin/check_availability', ['checks' => $fleet]) ?>
    <div class="platform-summary border rounded mb-3">
        <?php foreach ($totals as [$label, $value, $url, $icon]) : ?>
            <a href="<?= $this->Url->build($url) ?>" class="d-flex align-items-center gap-3 text-decoration-none">
                <?= $this->Icon->render($icon, ['size' => 26]) ?>
                <span><strong class="h4 d-block text-body mb-0"><?= h((string)$value) ?></strong><span class="text-decoration-underline"><?= h($label) ?></span></span>
            </a>
        <?php endforeach; ?>
    </div>
    <section class="card mb-3" aria-labelledby="attention-heading">
        <div class="card-header d-flex align-items-center justify-content-between gap-2 flex-wrap">
            <h2 class="h5 mb-0" id="attention-heading"><?= __('Tenants needing attention') ?></h2>
            <?php if ($summary['attention_tenants'] > 8) : ?>
                <?= $this->Html->link(__('Review tenants'), $attention) ?>
            <?php endif; ?>
        </div>
        <?php if ($summary['attention_tenants']) : ?>
            <?= $this->element('PlatformAdmin/tenant_list', ['tenants' => array_slice($fleet['tenants'], 0, min(8, $summary['attention_tenants']))]) ?>
        <?php else : ?>
            <p class="card-body mb-0"><?= $summary['tenant_count'] ? __('No alerts from the available checks.') : __('No tenants have been registered.') ?></p>
        <?php endif; ?>
        <div class="card-footer text-body-secondary">
            <?= __('Checked {0} UTC', h($fleet['generated_at'])) ?>
            <?php if ($summary['critical_tenants']) : ?>
                · <?= $this->Html->link(__('{0} critical', $summary['critical_tenants']), $directory + ['?' => ['health' => 'critical']]) ?>
            <?php endif; ?>
            <?php if ($summary['unknown_tenants']) : ?>
                · <?= $this->Html->link(__('{0} with limited data', $summary['unknown_tenants']), $directory + ['?' => ['health' => 'unknown']]) ?>
            <?php endif; ?>
            <details class="mt-1">
                <summary><?= __('How are tenants assessed?') ?></summary>
                <?php if ($fleet['backup_window']) : ?>
                    <p class="mt-1 mb-1"><?= __('Active tenants have {0} hours for their first backup. After that, a missing backup is critical. We warn after one missed backup window and mark three missed windows critical.', $fleet['backup_window']) ?></p>
                <?php endif; ?>
                <p class="mb-1"><?= __('Over the last 24 hours, a server error rate of 5% triggers a warning and 15% is critical, starting at 20 requests. Client errors are excluded. An average response of at least one second across 10 or more requests triggers a warning.') ?></p>
                <p class="mb-0"><?= __('We flag unfinished setup without a job and jobs queued or running for an hour. Suspended and archived tenants are outside these checks.') ?></p>
            </details>
        </div>
    </section>
<?php endif; ?>

<div class="row g-3">
    <div class="col-12 col-xl-6">
        <section class="card mb-3" aria-labelledby="platform-heading">
            <h2 class="card-header h5" id="platform-heading"><?= __('Platform checks') ?></h2>
            <div class="card-body">
                <dl class="row mb-0">
                    <dt class="col-sm-4"><?= $this->Html->link(__('Database'), $operations + ['action' => 'health']) ?></dt>
                    <dd class="col-sm-8"><?= h($health['message']) ?></dd>
                    <dt class="col-sm-4"><?= __('Release') ?></dt>
                    <dd class="col-sm-8">
                        <?php if ($releaseStatus['available']) : ?>
                            <?= h($releaseStatus['appVersion']) ?> · <?= __('{0} incompatible active tenants', $releaseStatus['incompatibleCount']) ?>
                            <?php foreach ($releaseStatus['errors'] as $error) : ?>
                                <div><?= h($error) ?></div>
                            <?php endforeach; ?>
                        <?php else : ?>
                            <?= h($releaseStatus['message']) ?>
                        <?php endif; ?>
                    </dd>
                    <dt class="col-sm-4"><?= $this->Html->link(__('Platform backup'), $operations + ['action' => 'backups']) ?></dt>
                    <dd class="col-sm-8">
                        <?php if ($fleet['platform_backup']) : ?>
                            <?= $this->element('PlatformAdmin/status', ['status' => $fleet['platform_backup']['status']]) ?>
                            <?= $fleet['platform_backup']['completed_at'] ? h($fleet['platform_backup']['completed_at']) . ' UTC' : '' ?>
                        <?php else : ?>
                            <?= __('No backup information available.') ?>
                        <?php endif; ?>
                    </dd>
                </dl>
                <details<?= !$backupReadiness['ready'] ? ' open' : '' ?>>
                    <summary><?= __('Backup prerequisites') ?> <?= $this->element('PlatformAdmin/status', ['status' => $backupReadiness['ready'] ? 'ready' : 'blocked']) ?></summary>
                    <ul class="mb-0">
                        <?php foreach ($backupReadiness['checks'] as $check) : ?>
                            <li><strong><?= h(str_replace('_', ' ', $check['name'])) ?></strong> · <?= h($check['detail']) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </details>
            </div>
        </section>
        <?php if ($operationalDataAvailable && $fleet['telemetry_available']) : ?>
            <section class="card" aria-labelledby="traffic-heading">
                <h2 class="card-header h5" id="traffic-heading"><?= __('Traffic over 24 hours') ?></h2>
                <div class="card-body">
                    <?php if ($summary['requests_24h']) : ?>
                        <p class="mb-1"><?= __('{0} requests · {1} server errors · {2} client errors', number_format($summary['requests_24h']), number_format($summary['server_errors_24h']), number_format($summary['errors_24h'] - $summary['server_errors_24h'])) ?></p>
                        <?= __('{0} ms average · {1} ms maximum · {2} slow requests', $summary['average_duration_ms_24h'], $summary['max_duration_ms_24h'], number_format($summary['slow_requests_24h'])) ?>
                    <?php else : ?>
                        <?= __('No requests recorded.') ?>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>
    </div>
    <?php if ($operationalDataAvailable) : ?>
        <div class="col-12 col-xl-6">
            <section class="card mb-3" aria-labelledby="jobs-heading">
                <div class="card-header d-flex gap-2 flex-wrap justify-content-between">
                    <h2 id="jobs-heading" class="h5 mb-0"><?= __('Jobs to review') ?></h2>
                    <?= $this->Html->link(__('All jobs'), $operations + ['action' => 'jobs']) ?>
                </div>
                <div class="card-body">
                    <p class="small text-body-secondary mb-1"><?= __('Failures in the last day and jobs queued or running for at least an hour. Open a job for details.') ?></p>
                    <?php if ($fleet['operation_issues'] === null) : ?>
                        <?= __('Job history is unavailable.') ?>
                    <?php elseif (!$fleet['operation_issues']) : ?>
                        <?= __('No jobs to review.') ?>
                    <?php else : ?>
                        <ul class="list-group list-group-flush">
                            <?php foreach ($fleet['operation_issues'] as $job) : ?>
                                <li class="list-group-item px-0">
                                    <?= $this->Html->link(($job['tenant_slug'] ?? __('Platform')) . ' · ' . str_replace('_', ' ', $job['job_type']), $operations + ['action' => 'job', $job['id']]) ?>
                                    <?= $this->element('PlatformAdmin/status', ['status' => $job['status']]) ?>
                                    <div class="text-body-secondary"><?= h($job['finished_at'] ?? $job['started_at'] ?? $job['created_at']) ?> UTC</div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            </section>
            <section class="card" aria-labelledby="schedule-heading">
                <div class="card-header d-flex gap-2 flex-wrap justify-content-between">
                    <h2 id="schedule-heading" class="h5 mb-0"><?= __('Schedules to review') ?></h2>
                    <?= $this->Html->link(__('All schedules'), $operations + ['action' => 'schedules']) ?>
                </div>
                <div class="card-body">
                    <?php if ($fleet['schedule_issues'] === null) : ?>
                        <?= __('Schedule history is unavailable.') ?>
                    <?php elseif (!$fleet['schedule_issues']) : ?>
                        <?= __('No failed or overdue schedules.') ?>
                    <?php else : ?>
                        <ul class="list-group list-group-flush">
                            <?php foreach ($fleet['schedule_issues'] as $schedule) : ?>
                                <li class="list-group-item px-0">
                                    <strong><?= h($schedule['name']) ?></strong> · <?= h($schedule['status']) ?>
                                    <div><?= __('Last success {0} · Next run {1}', h($schedule['last_success_at'] ?? __('unknown')), h($schedule['next_run_at'] ?? __('unknown'))) ?></div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            </section>
        </div>
    <?php endif; ?>
</div>
