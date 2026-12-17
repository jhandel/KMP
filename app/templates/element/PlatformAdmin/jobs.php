<?php
declare(strict_types=1);

// phpcs:disable Generic.Files.LineLength.TooLong

/**
 * @var \App\View\AppView $this
 * @var list<array<string, mixed>>|null $jobs
 * @var bool $showTenant
 */
?>
<?php if (!$jobs) : ?>
    <div class="card-body"><?= $jobs === null ? __('Job history unavailable.') : __('No jobs found.') ?></div>
<?php else : ?>
    <div class="table-responsive" role="region" tabindex="0" aria-label="<?= __('Recent jobs') ?>">
        <table class="table table-sm table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th scope="col"><?= __('Job') ?></th>
                    <?php if ($showTenant) : ?>
                        <th scope="col"><?= __('Tenant') ?></th>
                    <?php endif; ?>
                    <th scope="col"><?= __('Status') ?></th>
                    <th scope="col"><?= __('Queued (UTC)') ?></th>
                    <?php if ($showTenant) : ?>
                        <th scope="col"><?= __('Started (UTC)') ?></th>
                        <th scope="col"><?= __('Finished (UTC)') ?></th>
                    <?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($jobs as $job) : ?>
                    <tr>
                        <td><?= $this->Html->link(ucfirst(str_replace('_', ' ', $job['job_type'])), ['controller' => 'Operations', 'action' => 'job', $job['id']]) ?></td>
                        <?php if ($showTenant) : ?>
                            <td><?= $job['tenant_slug'] ? $this->Html->link($job['tenant_slug'], ['controller' => 'Tenants', 'action' => 'view', $job['tenant_slug']]) : __('Platform') ?></td>
                        <?php endif; ?>
                        <td>
                            <?= $this->element('PlatformAdmin/status', ['status' => $job['status']]) ?>
                            <?php if (!empty($job['has_error'])) : ?>
                                <span class="small"><?= __('Error recorded') ?></span>
                            <?php endif; ?>
                        </td>
                        <td><?= h($job['created_at']) ?></td>
                        <?php if ($showTenant) : ?>
                            <td><?= h($job['started_at'] ?? '—') ?></td>
                            <td><?= h($job['finished_at'] ?? '—') ?></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
