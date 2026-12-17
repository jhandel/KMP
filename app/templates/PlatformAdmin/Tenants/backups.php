<?php
declare(strict_types=1);

use App\Services\Backups\TenantBackupEncryptor;
use App\Services\Backups\TenantBackupService;

// phpcs:disable Generic.Files.LineLength.TooLong

/**
 * @var \App\View\AppView $this
 * @var array<string, mixed> $tenant
 * @var list<array<string, mixed>> $jobs
 * @var list<array<string, mixed>> $backups
 * @var list<array<string, mixed>> $restoreTargets
 * @var int $page
 * @var int $pages
 * @var int $defaultRetentionDays
 * @var string $nonce
 */
$this->assign('title', __('Tenant Backups: {0}', $tenant['slug']));

$restoreTargetOptions = [];
foreach ($restoreTargets as $target) {
    $label = $target['display_name'] . ' (' . $target['slug'] . ')';
    if ((string)$target['slug'] === (string)$tenant['slug']) {
        $label .= ' ' . __('(this tenant)');
    }
    $restoreTargetOptions[(string)$target['slug']] = $label;
}
?>
<?= $this->element('PlatformAdmin/tenant_header') ?>
<h2 class="h4 mb-3"><?= __('Tenant Backups') ?></h2>

<section class="card mb-4" aria-labelledby="tenant-backup-request-heading">
    <div class="card-body">
        <h2 id="tenant-backup-request-heading" class="h5"><?= __('Create Tenant Backup') ?></h2>
        <p class="text-muted">
            <?= __('Creates an encrypted, gzip-compressed JSON logical archive in the configured backup storage backend.') ?>
        </p>
        <?= $this->Form->create(null, [
            'url' => ['prefix' => 'PlatformAdmin', 'controller' => 'Tenants', 'action' => 'createBackup', $tenant['slug']],
        ]) ?>
        <?= $this->Form->hidden('nonce', ['value' => $nonce]) ?>
        <div class="row g-3 align-items-end">
            <div class="col-12 col-md-3">
                <?= $this->Form->control('retention_days', [
                    'type' => 'number',
                    'label' => __('Retention days'),
                    'value' => $defaultRetentionDays,
                    'min' => 1,
                    'max' => 365,
                ]) ?>
            </div>
            <div class="col-12 col-md-auto">
                <?= $this->Form->button(__('Queue backup'), ['class' => 'btn btn-primary']) ?>
            </div>
        </div>
        <?= $this->Form->end() ?>
    </div>
</section>

<?php $tenantBackupModalId = 'tenant-backup-action-modal'; ?>
<section
    class="card"
    aria-labelledby="recorded-tenant-backups-heading"
    data-controller="guarded-action-modal"
>
    <div class="card-body">
        <h2 id="recorded-tenant-backups-heading" class="h5"><?= __('Recorded Tenant Backups') ?></h2>
        <div class="alert alert-warning" role="note" aria-labelledby="tenant-recovery-key-warning-heading">
            <h3 id="tenant-recovery-key-warning-heading" class="h6 alert-heading">
                <?= __('Recovery keys are sensitive') ?>
            </h3>
            <p class="mb-0">
                <?= __('A recovery-key file decrypts only its matching archive; it never contains the reusable tenant key-encryption key. Download the two files separately, store them in separate protected locations, and delete browser copies when custody is complete.') ?>
            </p>
        </div>
        <?php if ($tenant['status'] !== 'suspended') : ?>
            <p>
                <?= __('Only suspended tenants can receive a restore.') ?>
                <?php if ($tenant['status'] === 'active') : ?>
                    <?= $this->Html->link(__('Review suspension on the tenant overview'), ['action' => 'view', $tenant['slug'], '#' => 'lifecycle-heading']) ?>
                <?php endif; ?>
            </p>
        <?php endif; ?>
        <ul class="list-group list-group-flush">
            <?php foreach ($backups as $backup) : ?>
                <?php
                $backupId = (string)($backup['id'] ?? '');
                $domBackupId = (string)preg_replace('/[^A-Za-z0-9_-]/', '-', $backupId);
                $backupType = (string)($backup['backup_type'] ?? '');
                $backupTypeLabel = match ($backupType) {
                    'json' => __('JSON logical archive'),
                    'pg_dump' => __('Legacy PostgreSQL dump'),
                    TenantBackupService::LEGACY_BACKUP_TYPE => __('Legacy .kmpbackup archive'),
                    default => __('Unknown format'),
                };
                $retentionTimestamp = strtotime((string)($backup['retention_until'] ?? ''));
                $canDownloadArchive = in_array(
                    $backupType,
                    ['json', 'pg_dump', TenantBackupService::LEGACY_BACKUP_TYPE],
                    true,
                )
                    && !empty($backup['has_archive'])
                    && ($backup['status'] ?? '') === 'completed'
                    && ($retentionTimestamp === false || $retentionTimestamp > time());
                $canRestoreArchive = $canDownloadArchive
                    && in_array($backupType, ['json', 'pg_dump'], true);
                $canExportRecoveryKey = $canDownloadArchive
                    && $backupType === 'json'
                    && ($backup['encryption_algorithm'] ?? '') ===
                        TenantBackupEncryptor::DATA_ALGORITHM;
                $canDeleteArchive = !empty($backup['has_archive'])
                    && in_array(
                        $backupType,
                        ['json', 'pg_dump', TenantBackupService::LEGACY_BACKUP_TYPE],
                        true,
                    )
                    && in_array((string)($backup['status'] ?? ''), ['completed', 'failed', 'deleting'], true);
                ?>
                <li class="list-group-item px-0 py-3">
                    <?= $this->element('PlatformAdmin/backup_summary', [
                        'backup' => $backup,
                        'backupTypeLabel' => $backupTypeLabel,
                    ]) ?>
                    <?php if ($canDownloadArchive || $canDeleteArchive) : ?>
                        <div
                            class="d-flex flex-wrap gap-2"
                            role="group"
                            aria-label="<?= h(__('Actions for tenant backup {0}', $backupId)) ?>"
                        >
                            <?php if ($canDownloadArchive) : ?>
                                <?= $this->element('PlatformAdmin/guarded_backup_action', [
                                    'modalId' => $tenantBackupModalId,
                                    'templateId' => 'tenant-backup-' . $domBackupId . '-download',
                                    'url' => ['prefix' => 'PlatformAdmin', 'controller' => 'Tenants', 'action' => 'downloadBackup', $tenant['slug'], $backupId],
                                    'nonce' => $nonce,
                                    'buttonLabel' => __('Download encrypted archive'),
                                    'modalTitle' => __('Download tenant backup'),
                                    'description' => __('Download the encrypted archive for tenant backup {0}.', $backupId),
                                    'confirmation' => 'DOWNLOAD ' . $tenant['slug'],
                                    'submitLabel' => __('Download encrypted archive'),
                                    'tone' => 'primary',
                                ]) ?>
                            <?php endif; ?>
                            <?php if ($canExportRecoveryKey) : ?>
                                <?= $this->element('PlatformAdmin/guarded_backup_action', [
                                    'modalId' => $tenantBackupModalId,
                                    'templateId' => 'tenant-backup-' . $domBackupId . '-recovery-key',
                                    'url' => ['prefix' => 'PlatformAdmin', 'controller' => 'Tenants', 'action' => 'downloadBackupRecoveryKey', $tenant['slug'], $backupId],
                                    'nonce' => $nonce,
                                    'buttonLabel' => __('Download recovery key'),
                                    'modalTitle' => __('Download tenant recovery key'),
                                    'description' => __('Export the recovery key for tenant backup {0}.', $backupId),
                                    'confirmation' => 'DOWNLOAD KEY ' . $tenant['slug'],
                                    'submitLabel' => __('Download recovery key'),
                                    'warning' => __('This file is a high-sensitivity secret. Store it separately from the encrypted archive.'),
                                    'tone' => 'warning',
                                ]) ?>
                            <?php endif; ?>
                            <?php if ($canRestoreArchive) : ?>
                                <?= $this->element('PlatformAdmin/guarded_backup_action', [
                                    'modalId' => $tenantBackupModalId,
                                    'templateId' => 'tenant-backup-' . $domBackupId . '-restore',
                                    'url' => ['prefix' => 'PlatformAdmin', 'controller' => 'Tenants', 'action' => 'restoreBackup', $tenant['slug'], $backupId],
                                    'nonce' => $nonce,
                                    'buttonLabel' => __('Queue destructive restore'),
                                    'disabled' => !$restoreTargetOptions,
                                    'modalTitle' => __('Queue tenant restore'),
                                    'description' => __('Queue tenant backup {0} to replace the selected tenant\'s database. Choose this tenant for a normal restore, or a different suspended tenant for a cross-tenant restore.', $backupId),
                                    'confirmation' => $tenant['status'] === 'suspended' ? 'RESTORE ' . $tenant['slug'] : __('Select a target first'),
                                    'submitLabel' => __('Queue destructive restore'),
                                    'warning' => __('Restore is destructive. The restore target tenant must be suspended before this request can be queued.'),
                                    'tone' => 'danger',
                                    'fieldsHtml' => $this->Form->control('target_tenant_slug', [
                                        'type' => 'select',
                                        'label' => __('Restore into tenant'),
                                        'options' => $restoreTargetOptions,
                                        'value' => $tenant['status'] === 'suspended' ? $tenant['slug'] : '',
                                        'empty' => $tenant['status'] !== 'suspended' ? __('Choose a suspended tenant') : false,
                                        'required' => true,
                                        'data-guarded-action-initial-focus' => $tenant['status'] !== 'suspended',
                                        'id' => 'tenant-backup-' . $domBackupId . '-restore-target',
                                        'data-confirmation-template' => 'RESTORE {value}',
                                    ]),
                                ]) ?>
                            <?php endif; ?>
                            <?php if ($canDeleteArchive) : ?>
                                <?= $this->element('PlatformAdmin/guarded_backup_action', [
                                    'modalId' => $tenantBackupModalId,
                                    'templateId' => 'tenant-backup-' . $domBackupId . '-delete',
                                    'url' => ['prefix' => 'PlatformAdmin', 'controller' => 'Tenants', 'action' => 'deleteBackup', $tenant['slug'], $backupId],
                                    'nonce' => $nonce,
                                    'buttonLabel' => __('Delete backup'),
                                    'modalTitle' => __('Delete tenant backup'),
                                    'description' => __('Delete the encrypted archive for tenant backup {0}.', $backupId),
                                    'confirmation' => 'DELETE BACKUP ' . $tenant['slug'],
                                    'submitLabel' => __('Delete backup'),
                                    'warning' => __('This permanently removes the encrypted archive. Operational and audit metadata will be retained.'),
                                    'tone' => 'danger',
                                ]) ?>
                            <?php endif; ?>
                        </div>
                    <?php else : ?>
                        <span class="text-muted"><?= __('No guarded actions are available for this backup.') ?></span>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
            <?php if ($backups === []) : ?>
                <li class="list-group-item px-0"><?= __('No tenant backups found.') ?></li>
            <?php endif; ?>
        </ul>
        <?php if ($pages > 1) : ?>
            <nav class="d-flex flex-wrap gap-2 align-items-center" aria-label="<?= __('Backup history') ?>">
                <?php foreach ([$page - 1 => __('Newer backups'), $page + 1 => __('Older backups')] as $number => $label) : ?>
                    <?php if ($number >= 1 && $number <= $pages) : ?>
                        <?= $this->Html->link($label, ['action' => 'backups', $tenant['slug'], '?' => ['page' => $number], '#' => 'recorded-tenant-backups-heading'], ['class' => 'btn btn-sm btn-outline-secondary']) ?>
                    <?php endif; ?>
                <?php endforeach; ?>
                <?= __('Page {0} of {1}', $page, $pages) ?>
            </nav>
        <?php endif; ?>
    </div>
    <?= $this->element('PlatformAdmin/guarded_backup_action_modal', [
        'modalId' => $tenantBackupModalId,
    ]) ?>
</section>

<section class="card my-4" aria-labelledby="tenant-backup-jobs-heading">
    <div class="card-body">
        <h2 id="tenant-backup-jobs-heading" class="h5"><?= __('Recent backup and restore jobs') ?></h2>
        <div class="table-responsive" role="region" tabindex="0" aria-labelledby="tenant-backup-jobs-heading">
            <table class="table table-sm align-middle">
                <thead><tr><th scope="col"><?= __('Type') ?></th><th scope="col"><?= __('Status') ?></th><th scope="col"><?= __('Created') ?></th><th scope="col"><?= __('Started') ?></th><th scope="col"><?= __('Finished') ?></th><th scope="col"><?= __('Error') ?></th></tr></thead>
                <tbody>
                <?php foreach ($jobs as $job) : ?>
                    <tr>
                        <td><?= $this->Html->link(ucfirst(str_replace('_', ' ', $job['job_type'])), ['controller' => 'Operations', 'action' => 'job', $job['id']]) ?></td>
                        <td><?= $this->element('PlatformAdmin/status', ['status' => $job['status']]) ?></td>
                        <td><?= h($job['created_at'] ?? '') ?></td>
                        <td><?= h($job['started_at'] ?? '') ?></td>
                        <td><?= h($job['finished_at'] ?? '') ?></td>
                        <td><?= !empty($job['has_error']) ? __('Yes') : __('No') ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($jobs === []) :
                    ?><tr><td colspan="6" class="text-muted"><?= __('No platform-admin backup operations have been queued for this tenant.') ?></td></tr><?php
                endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<?php $importModalId = 'tenant-backup-import-modal'; ?>
<section class="card mb-4" aria-labelledby="tenant-backup-import-heading" data-controller="guarded-action-modal">
    <div class="card-body">
        <h2 id="tenant-backup-import-heading" class="h5"><?= __('Import Legacy Backup') ?></h2>
        <p class="text-muted">
            <?= __('Import a passphrase-encrypted .kmpbackup archive (from the retired tenant self-service system or an upstream KMP install). The archive is re-encrypted with this tenant\'s managed keys and recorded as a normal managed backup, ready for the guarded restore flow. Importing does not modify the tenant database.') ?>
        </p>
        <?= $this->element('PlatformAdmin/guarded_backup_action', [
            'modalId' => $importModalId,
            'templateId' => 'tenant-backup-import',
            'url' => [
                'prefix' => 'PlatformAdmin',
                'controller' => 'Tenants',
                'action' => 'importLegacyBackup',
                $tenant['slug'],
            ],
            'nonce' => $nonce,
            'multipart' => true,
            'buttonLabel' => __('Import legacy backup'),
            'modalTitle' => __('Import legacy backup'),
            'description' => __('Upload a legacy .kmpbackup archive and the encryption key it was created with.'),
            'confirmation' => 'IMPORT ' . $tenant['slug'],
            'submitLabel' => __('Import backup'),
            'tone' => 'warning',
            'fieldsHtml' => $this->Form->control('backup_file', [
                'type' => 'file',
                'label' => __('Legacy backup file (.kmpbackup)'),
                'accept' => '.kmpbackup,.enc,application/octet-stream',
                'required' => true,
            ]) . $this->Form->control('passphrase', [
                'type' => 'password',
                'label' => __('Backup encryption key'),
                'required' => true,
                'autocomplete' => 'off',
            ]),
        ]) ?>
    </div>
    <?= $this->element('PlatformAdmin/guarded_backup_action_modal', [
        'modalId' => $importModalId,
    ]) ?>
</section>
