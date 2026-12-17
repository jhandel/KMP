<?php
declare(strict_types=1);

use App\Services\ModuleAvailability;
use App\Services\Platform\TenantConfigSchema;

// phpcs:disable Generic.Files.LineLength.TooLong

/**
 * @var \App\View\AppView $this
 * @var array<string, mixed> $tenant
 * @var array<string, string> $formData
 * @var list<string> $errors
 */
$this->assign('title', __('Tenant Config: {0}', $tenant['slug']));
?>
<?= $this->element('PlatformAdmin/tenant_header') ?>
<h2 class="h4 mb-3"><?= __('Tenant Configuration') ?></h2>

<?php if ($errors !== []) : ?>
    <div class="alert alert-danger" role="alert">
        <h2 class="h6"><?= __('Configuration was not saved') ?></h2>
        <ul class="mb-0">
            <?php foreach ($errors as $error) : ?>
                <li><?= h($error) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<div class="alert alert-info" role="note">
    <?= __('Use secret reference names only. Never enter a password, API key or token here.') ?>
</div>

<?= $this->element('PlatformAdmin/tenant_config_docs', ['section' => 'overview']) ?>

<?= $this->Form->create(null, ['url' => ['prefix' => 'PlatformAdmin', 'controller' => 'Tenants', 'action' => 'config', $tenant['slug']]]) ?>
<section class="card mb-4" aria-labelledby="modules-config-heading">
    <div class="card-body">
        <h2 id="modules-config-heading" class="h5"><?= __('Modules') ?></h2>
        <p id="modules-config-help" class="text-body-secondary">
            <?= __('Disabling a module hides its pages and blocks API access while keeping its data. Inherit uses the kingdom’s setting. Reports starts disabled.') ?>
        </p>
        <div class="row g-3">
            <?php foreach (ModuleAvailability::MODULES as $module) : ?>
                <?php $field = 'module_' . ModuleAvailability::configKey($module); ?>
                <div class="col-12 col-md-6 col-lg-3">
                    <?= $this->Form->control($field, [
                        'type' => 'select',
                        'label' => __($module),
                        'options' => [
                            TenantConfigSchema::MODULE_INHERIT => ModuleAvailability::isDefaultOff($module)
                                ? __('Default (disabled)')
                                : __('Inherit kingdom setting'),
                            TenantConfigSchema::MODULE_ENABLED => __('Enabled'),
                            TenantConfigSchema::MODULE_DISABLED => __('Disabled'),
                        ],
                        'value' => $formData[$field] ?? '',
                        'aria-describedby' => 'modules-config-help',
                    ]) ?>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<?= $this->element('PlatformAdmin/tenant_settings', ['creating' => false]) ?>

<div class="d-flex gap-2">
    <?= $this->Form->button(__('Save configuration'), ['class' => 'btn btn-primary']) ?>
    <?= $this->Html->link(__('Cancel'), ['prefix' => 'PlatformAdmin', 'controller' => 'Tenants', 'action' => 'view', $tenant['slug']], ['class' => 'btn btn-outline-secondary']) ?>
</div>
<?= $this->Form->end() ?>
