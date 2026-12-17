<?php
declare(strict_types=1);

use Cake\Core\Configure;

// phpcs:disable Generic.Files.LineLength.TooLong

/**
 * @var \App\View\AppView $this
 * @var array<string, mixed> $tenant
 * @var bool $lifecycleBlocked
 * @var string|null $reactivationBlock
 * @var string $lifecycleNonce
 */
$actions = match ($tenant['status']) {
    'active' => ['suspend'],
    'suspended' => ['reactivate', 'archive'],
    'provisioning' => ['archive'],
    default => [],
};
if (!$actions) {
    return;
}
$labels = [
    'suspend' => [__('Suspend tenant'), __('Stop tenant access. Suspension is required before restoring a backup.'), __('Operator reason'), __('MFA code')],
    'reactivate' => [__('Reactivate tenant'), __('Allow users to access this tenant again.'), __('Reactivation reason'), __('Reactivation MFA code')],
    'archive' => [__('Archive tenant'), __('Archived tenants cannot be reactivated from this portal.'), __('Archival reason'), __('Archival MFA code')],
];
$digits = (int)Configure::read('Platform.adminMfa.digits', 6);
?>
<section class="card mb-3" aria-labelledby="lifecycle-heading">
    <h2 id="lifecycle-heading" class="card-header h5"><?= __('Change tenant status') ?></h2>
    <div class="card-body">
        <?php if ($lifecycleBlocked) : ?>
            <p class="mb-0"><?= __('Status changes require job information and must wait for any queued or running tenant operation to finish.') ?></p>
        <?php else : ?>
            <p><?= __('Each change requires a reason of at least 10 characters and a fresh authenticator code. The platform audit log records the change and your reason.') ?></p>
            <?php foreach ($actions as $action) : ?>
                <?php [$label, $description, $reason, $mfa] = $labels[$action]; ?>
                <?php if ($action === 'reactivate' && $reactivationBlock) : ?>
                    <p class="alert alert-warning"><?= h($reactivationBlock) ?></p>
                    <?php continue; ?>
                <?php endif; ?>
                <?= $this->Form->create(null, ['url' => ['action' => $action, $tenant['slug']], 'class' => 'border-top pt-3 mb-2']) ?>
                <?= $this->Form->hidden('nonce', ['id' => $action . '-nonce', 'value' => $lifecycleNonce]) ?>
                <fieldset>
                    <legend class="h6"><?= h($label) ?></legend>
                    <p><?= h($description) ?></p>
                    <div class="row align-items-end g-2">
                        <div class="col-12 col-lg-3">
                            <?= $this->Form->control('confirmation', ['id' => $action . '-confirm', 'label' => __('Type {0} {1}', strtoupper($action), $tenant['slug']), 'required' => true, 'autocomplete' => 'off']) ?>
                        </div>
                        <div class="col-12 col-lg">
                            <?= $this->Form->control('reason', ['id' => $action . '-reason', 'label' => $reason, 'minlength' => 10, 'required' => true]) ?>
                        </div>
                        <div class="col-12 col-lg-2">
                            <?= $this->Form->control('totp', ['id' => $action . '-totp', 'label' => $mfa, 'required' => true, 'inputmode' => 'numeric', 'pattern' => '[0-9]{' . $digits . '}', 'autocomplete' => 'one-time-code']) ?>
                        </div>
                        <div class="col-12 col-lg-auto mb-3">
                            <?= $this->Form->button($label, ['class' => $action === 'reactivate' ? 'btn btn-success' : 'btn btn-outline-danger']) ?>
                        </div>
                    </div>
                </fieldset>
                <?= $this->Form->end() ?>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</section>
