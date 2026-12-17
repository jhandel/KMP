<?php
declare(strict_types=1);

/**
 * @var \App\View\AppView $this
 * @var array<string, mixed> $tenant
 * @var array<string, string> $tenantForm
 * @var list<string> $errors
 */
$this->assign('title', __('Edit Tenant: {0}', $tenant['slug']));
?>
<?= $this->element('PlatformAdmin/tenant_header') ?>
<h2 class="h4 mb-3"><?= __('Edit Tenant') ?></h2>

<?php if ($errors !== []) : ?>
    <div class="alert alert-danger" role="alert">
        <h2 class="h6"><?= __('Tenant was not saved') ?></h2>
        <ul class="mb-0">
            <?php foreach ($errors as $error) : ?>
                <li><?= h($error) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?= $this->Form->create(null, [
    'url' => ['prefix' => 'PlatformAdmin', 'controller' => 'Tenants', 'action' => 'edit', $tenant['slug']],
]) ?>
<?= $this->element('PlatformAdmin/tenant_form', [
    'tenantForm' => $tenantForm,
    'isEdit' => true,
]) ?>
<div class="d-flex gap-2">
    <?= $this->Form->button(__('Save tenant'), ['class' => 'btn btn-primary']) ?>
    <?= $this->Html->link(
        __('Cancel'),
        ['prefix' => 'PlatformAdmin', 'controller' => 'Tenants', 'action' => 'view', $tenant['slug']],
        ['class' => 'btn btn-outline-secondary'],
    ) ?>
</div>
<?= $this->Form->end() ?>
