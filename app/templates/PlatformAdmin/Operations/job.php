<?php
declare(strict_types=1);

// phpcs:disable Generic.Files.LineLength.TooLong

/**
 * @var \App\View\AppView $this
 * @var array<string, mixed> $job
 * @var list<array<string, mixed>> $events
 * @var string $retryNonce
 * @var bool $canRetry
 */
$this->assign('title', __('Platform Job'));
?>
<div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-end gap-3 mb-4">
    <div>
        <h1 class="h2 mb-1"><?= h(ucfirst(str_replace('_', ' ', (string)$job['job_type']))) ?></h1>
        <p class="text-muted mb-0"><?= $job['tenant_slug'] ? $this->Html->link($job['tenant_slug'], ['controller' => 'Tenants', 'action' => 'view', $job['tenant_slug']]) : __('Platform') ?> · <?= h((string)$job['id']) ?></p>
    </div>
    <?= $this->Html->link(__('Back to jobs'), ['prefix' => 'PlatformAdmin', 'controller' => 'Operations', 'action' => 'jobs'], ['class' => 'btn btn-outline-secondary']) ?>
</div>

<dl class="platform-summary border rounded mb-3">
    <div>
        <dt><?= __('Status') ?></dt>
        <dd class="mb-0"><?= $this->element('PlatformAdmin/status', ['status' => $job['status']]) ?></dd>
    </div>
    <?php foreach (['created_at' => __('Queued'), 'started_at' => __('Started'), 'finished_at' => __('Finished')] as $field => $label) : ?>
        <div><dt><?= h($label) ?></dt><dd class="mb-0"><?= $job[$field] ? h($job[$field]) . ' UTC' : '—' ?></dd></div>
    <?php endforeach; ?>
</dl>

<div class="row g-4">
    <section class="col-12<?= $canRetry ? ' col-xl-7' : '' ?>" aria-labelledby="job-events-heading">
        <div class="card h-100">
            <div class="card-header">
                <div>
                    <h2 id="job-events-heading" class="h5 mb-0"><?= __('Progress timeline') ?></h2>
                </div>
            </div>
            <ol class="list-group list-group-flush list-group-numbered">
                <?php foreach ($events as $event) : ?>
                    <li class="list-group-item d-flex justify-content-between align-items-start gap-3 py-3">
                        <div>
                            <strong><?= h($event['message'] ?? '') ?></strong>
                            <div class="small text-muted"><?= h($event['created_at'] ?? '') ?> · <?= h(str_replace('.', ' ', (string)($event['event_code'] ?? ''))) ?></div>
                        </div>
                        <?= $this->element('PlatformAdmin/status', ['status' => $event['event_level']]) ?>
                    </li>
                <?php endforeach; ?>
                <?php if ($events === []) : ?>
                    <li class="list-group-item"><?= __('No progress events were recorded. Jobs created before operational event tracking may not have a timeline.') ?></li>
                <?php endif; ?>
            </ol>
        </div>
    </section>

    <?php if ($canRetry) : ?>
        <aside class="col-12 col-xl-5" aria-labelledby="job-retry-heading">
            <div class="card">
                <div class="card-header">
                    <div>
                        <h2 id="job-retry-heading" class="h5 mb-0"><?= __('Retry failed operation') ?></h2>
                    </div>
                </div>
                <div class="p-3">
                    <p><?= __('A retry creates a new audited job with the same safe parameters. Existing records are never overwritten.') ?></p>
                    <?= $this->Form->create(null, [
                        'url' => ['prefix' => 'PlatformAdmin', 'controller' => 'Operations', 'action' => 'retryJob', $job['id']],
                    ]) ?>
                    <?= $this->Form->hidden('nonce', ['value' => $retryNonce]) ?>
                    <?= $this->Form->control('confirmation', ['label' => __('Type RETRY job'), 'required' => true]) ?>
                    <?= $this->Form->control('reason', ['label' => __('Operator reason (at least 10 characters)'), 'minlength' => 10, 'required' => true]) ?>
                    <?= $this->Form->control('totp', ['label' => __('MFA code'), 'required' => true, 'inputmode' => 'numeric', 'autocomplete' => 'one-time-code']) ?>
                    <?= $this->Form->button(__('Queue new attempt'), ['class' => 'btn btn-danger']) ?>
                    <?= $this->Form->end() ?>
                </div>
            </div>
        </aside>
    <?php endif; ?>
</div>
