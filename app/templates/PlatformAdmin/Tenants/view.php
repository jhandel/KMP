<?php
declare(strict_types=1);

// phpcs:disable Generic.Files.LineLength.TooLong

/**
 * @var \App\View\AppView $this
 * @var array<string, mixed> $tenant
 * @var list<array<string, mixed>> $hosts
 * @var list<array<string, mixed>>|null $jobs
 * @var list<array<string, mixed>>|null $backups
 * @var array<string, mixed>|null $provisioningJob
 * @var list<array<string, mixed>> $provisioningEvents
 * @var array<string, mixed> $metrics
 * @var string $lifecycleNonce
 * @var bool $lifecycleBlocked
 * @var string|null $reactivationBlock
 * @var int|null $backupWindow
 */
$this->assign('title', __('Tenant · {0}', $tenant['display_name']));
$backupUrl = ['action' => 'backups', $tenant['slug']];
?>
<?= $this->element('PlatformAdmin/tenant_header') ?>
<div class="row g-3 mb-3">
    <section class="col-12 col-lg-7" aria-labelledby="checks-heading">
        <div class="card h-100">
            <h2 id="checks-heading" class="card-header h5"><?= __('Tenant health') ?></h2>
            <div class="card-body">
                <?= $this->element('PlatformAdmin/check_availability', ['checks' => [
                    'telemetry_available' => $metrics['available'],
                    'jobs_available' => $jobs !== null,
                    'backup_window' => $backupWindow,
                ]]) ?>
                <?= $this->element('PlatformAdmin/tenant_checks', ['tenant' => $metrics]) ?>
                <hr>
                <dl class="row mb-0">
                    <dt class="col-sm-4"><?= $this->Html->link(__('Backups'), $backupUrl) ?></dt>
                    <dd class="col-sm-8">
                        <?= $this->element('PlatformAdmin/status', ['status' => $metrics['backup_status']]) ?>
                        <?php if ($backupWindow && $tenant['status'] === 'active') : ?>
                            <?= __('{0} hour window', $backupWindow) ?>
                        <?php endif; ?>
                        <div><?= $metrics['backup_completed_at'] ? __('Last retained backup {0} UTC', h($metrics['backup_completed_at'])) : '' ?></div>
                    </dd>
                    <dt class="col-sm-4"><?= __('Traffic over 24 hours') ?></dt>
                    <dd class="col-sm-8">
                        <?php if (!$metrics['available']) : ?>
                            <?= __('Unavailable') ?>
                        <?php elseif ($metrics['request_count']) : ?>
                            <?= __('{0} requests · {1} server errors · {2} ms average', number_format($metrics['request_count']), number_format($metrics['server_error_count']), $metrics['average_duration_ms']) ?>
                        <?php else : ?>
                            <?= __('No requests recorded.') ?>
                        <?php endif; ?>
                    </dd>
                </dl>
            </div>
        </div>
    </section>
    <section class="col-12 col-lg-5" aria-labelledby="registry-heading">
        <div class="card h-100">
            <h2 class="card-header h5" id="registry-heading"><?= __('Registration') ?></h2>
            <div class="card-body">
                <dl class="row mb-0">
                    <?php foreach (['region' => __('Region'), 'schema_version' => __('Schema'), 'created_at' => __('Created'), 'activated_at' => __('Activated'), 'suspended_at' => __('Suspended'), 'archived_at' => __('Archived'), 'modified_at' => __('Modified')] as $key => $label) : ?>
                        <?php if (!empty($tenant[$key]) || $key === 'schema_version') : ?>
                            <dt class="col-sm-4"><?= h($label) ?></dt>
                            <dd class="col-sm-8"><?= h($tenant[$key] ?: __('Unknown')) ?><?= str_ends_with($key, '_at') ? ' UTC' : '' ?></dd>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </dl>
            </div>
        </div>
    </section>
</div>
<?php if ($tenant['status'] === 'provisioning' || $provisioningJob) : ?>
    <section class="card mb-3" aria-labelledby="provisioning-status-heading">
        <div class="card-body">
            <h2 id="provisioning-status-heading" class="h5"><?= __('Provisioning Status') ?></h2>
            <?php if ($provisioningJob) : ?>
                <?= $this->element('PlatformAdmin/status', ['status' => $provisioningJob['status']]) ?>
                <?= $this->Html->link(__('View provisioning job'), ['controller' => 'Operations', 'action' => 'job', $provisioningJob['id']]) ?>
                <?php if ($provisioningEvents) : ?>
                    <details class="mt-2"<?= $tenant['status'] === 'provisioning' ? ' open' : '' ?>>
                        <summary><?= __('Provisioning progress') ?></summary>
                        <ol class="mb-0">
                            <?php foreach ($provisioningEvents as $event) : ?>
                                <li><?= h($event['message']) ?> · <?= h($event['event_level']) ?> · <?= h($event['created_at']) ?> UTC</li>
                            <?php endforeach; ?>
                        </ol>
                    </details>
                <?php endif; ?>
            <?php else : ?>
                <?= $jobs === null ? __('Job history unavailable.') : __('No provisioning job was found. Review the job history before archiving this registration.') ?>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>
<?php if ($metrics['available'] && $metrics['request_count']) : ?>
    <?= $this->element('PlatformAdmin/traffic') ?>
<?php endif; ?>
<div class="row g-3 mb-3">
    <section class="col-12 col-xl-6" aria-labelledby="tenant-jobs-heading">
        <div class="card">
            <h2 class="card-header h5" id="tenant-jobs-heading"><?= __('Recent jobs') ?></h2>
            <?= $this->element('PlatformAdmin/jobs', ['jobs' => $jobs, 'showTenant' => false]) ?>
        </div>
    </section>
    <section class="col-12 col-xl-6" aria-labelledby="tenant-backups-heading">
        <div class="card">
            <div class="card-header d-flex flex-wrap gap-2 align-items-center justify-content-between">
                <h2 id="tenant-backups-heading" class="h5 mb-0"><?= __('Recent backups') ?></h2>
                <?= $this->Html->link(__('Manage backups'), $backupUrl) ?>
            </div>
            <?php if ($backups) : ?>
                <div class="table-responsive" role="region" tabindex="0" aria-labelledby="tenant-backups-heading">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th scope="col"><?= __('Type') ?></th><th scope="col"><?= __('Status') ?></th><th scope="col"><?= __('Completed (UTC)') ?></th><th scope="col"><?= __('Retain until (UTC)') ?></th></tr></thead>
                        <tbody>
                        <?php foreach (array_slice($backups, 0, 5) as $backup) : ?>
                            <tr>
                                <td><?= h($backup['backup_type']) ?></td>
                                <td><?= $this->element('PlatformAdmin/status', ['status' => $backup['status']]) ?></td>
                                <td><?= h($backup['completed_at'] ?? '—') ?></td>
                                <td><?= h($backup['retention_until'] ?? '—') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else : ?>
                <div class="card-body"><?= $backups === null ? __('Backup history unavailable.') : __('No backups recorded.') ?></div>
            <?php endif; ?>
        </div>
    </section>
</div>
<section class="card mb-4" aria-labelledby="hosts-heading">
    <div class="card-body">
        <h2 id="hosts-heading" class="h5"><?= __('Hosts') ?></h2>
        <div class="table-responsive" role="region" tabindex="0" aria-label="<?= __('Hosts') ?>">
            <table class="table table-sm align-middle">
                <thead><tr><th scope="col"><?= __('Host') ?></th><th scope="col"><?= __('Primary') ?></th><th scope="col"><?= __('Status') ?></th><th scope="col"><?= __('Created') ?></th></tr></thead>
                <tbody>
                <?php foreach ($hosts as $host) : ?>
                    <tr><td><?= h($host['host'] ?? '') ?></td><td><?= !empty($host['is_primary']) ? __('Yes') : __('No') ?></td><td><?= h($host['status'] ?? '') ?></td><td><?= h($host['created_at'] ?? '') ?></td></tr>
                <?php endforeach; ?>
                <?php if ($hosts === []) :
                    ?><tr><td colspan="4" class="text-muted"><?= __('No hosts found.') ?></td></tr><?php
                endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<?= $this->element('PlatformAdmin/lifecycle') ?>
