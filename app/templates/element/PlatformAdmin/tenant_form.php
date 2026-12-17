<?php
declare(strict_types=1);

// phpcs:disable Generic.Files.LineLength.TooLong

/**
 * @var \App\View\AppView $this
 * @var array<string, string> $tenantForm
 * @var bool $isEdit
 */
?>
<section class="card mb-4" aria-labelledby="tenant-registry-heading">
    <div class="card-body">
        <h2 id="tenant-registry-heading" class="h5"><?= __('Name and routing') ?></h2>
        <div class="row g-3">
            <div class="col-12 col-lg-4">
                <?= $this->Form->control('slug', [
                    'label' => __('Tenant slug'),
                    'value' => $tenantForm['slug'],
                    'readonly' => $isEdit,
                    'required' => !$isEdit,
                    'maxlength' => 80,
                    'help' => __('Use 3–80 lowercase letters, numbers or hyphens. This identifier cannot be changed.'),
                ]) ?>
            </div>
            <div class="col-12 col-lg-6">
                <?= $this->Form->control('display_name', [
                    'label' => __('Display name'),
                    'maxlength' => 120,
                    'value' => $tenantForm['display_name'],
                    'required' => true,
                ]) ?>
            </div>
            <div class="col-12 col-lg-2">
                <?= $this->Form->control('region', [
                    'label' => __('Region'),
                    'value' => $tenantForm['region'],
                    'required' => true,
                ]) ?>
            </div>
            <div class="col-12 col-lg-6">
                <?= $this->Form->control('primary_host', [
                    'label' => __('Primary host'),
                    'value' => $tenantForm['primary_host'],
                    'required' => true,
                    'help' => __('Enter the hostname without https:// or a path.'),
                ]) ?>
            </div>
            <?php if (!$isEdit) : ?>
                <div class="col-12 col-lg-4">
                    <?= $this->Form->control('initial_super_user_email', [
                        'type' => 'email',
                        'label' => __('Tenant super user email'),
                        'value' => $tenantForm['initial_super_user_email'],
                        'required' => true,
                        'maxlength' => 50,
                        'help' => __('Provisioning creates this active tenant super-user account. The user sets their password through Forgot Password.'),
                    ]) ?>
                </div>
                <div class="col-12">
                    <?= $this->Form->control('training_tenant', [
                        'type' => 'checkbox',
                        'label' => __('Training tenant'),
                        'checked' => in_array((string)($tenantForm['training_tenant'] ?? '0'), ['1', 'on', 'true'], true),
                        'help' => __('Create this tenant for training. Its first training rebuild replaces everything in it with production configuration and fictional members. This cannot be added later.'),
                    ]) ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</section>
<?php if (!$isEdit) : ?>
    <section class="card mb-4" aria-labelledby="database-heading">
        <div class="card-body">
            <h2 class="h5" id="database-heading"><?= __('Database') ?></h2>
            <p><?= __('Check the server before creating the tenant. Leave the name and role blank to generate them from the slug. These settings cannot be changed later.') ?></p>
            <div class="row g-3">
                <?php foreach (['db_server' => __('Database server'), 'db_name' => __('Database name'), 'db_role' => __('Database role')] as $field => $label) : ?>
                    <div class="col-12 col-lg-4">
                        <?= $this->Form->control($field, ['label' => $label, 'value' => $tenantForm[$field], 'required' => $field === 'db_server']) ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
    <?= $this->element('PlatformAdmin/tenant_settings', ['creating' => true]) ?>
<?php else : ?>
    <p><?= $this->Html->link(__('Manage modules, storage and email in Configuration'), ['action' => 'config', $tenant['slug']]) ?></p>
<?php endif; ?>
