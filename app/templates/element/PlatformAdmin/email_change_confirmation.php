<?php
declare(strict_types=1);

use Cake\Core\Configure;

$totpDigits = (int)Configure::read('Platform.adminMfa.digits', 6);
?>
<details data-tenant-email-target="confirmation" class="card mb-4"<?= !empty($errors) ? ' open' : '' ?>>
    <summary class="card-header fw-semibold"><?= __('Confirm email delivery changes') ?></summary>
    <div class="card-body">
        <p id="email-change-help" class="text-muted">
            <?= __(
                'Complete this section only when changing email delivery. '
                . 'Each authenticator code works only once. '
                . 'Other tenant edits do not require this confirmation.',
            ) ?>
        </p>
        <?= $this->Form->control('confirmation', [
            'label' => __('Email change confirmation'),
            'help' => isset($tenant['slug'])
                ? __('Type EMAIL {0} to confirm.', $tenant['slug'])
                : __('Type EMAIL followed by a space and the new tenant slug, for example EMAIL example.'),
            'autocomplete' => 'off',
        ]) ?>
        <?= $this->Form->control('reason', [
            'type' => 'textarea',
            'label' => __('Reason for email delivery change'),
            'help' => __('Enter at least 10 characters. The reason is recorded in the platform audit log.'),
            'maxlength' => 1000,
        ]) ?>
        <?= $this->Form->control('totp', [
            'type' => 'text',
            'label' => __('Fresh authenticator code for email changes'),
            'value' => '',
            'inputmode' => 'numeric',
            'autocomplete' => 'one-time-code',
            'maxlength' => $totpDigits,
            'pattern' => '[0-9]{' . $totpDigits . '}',
        ]) ?>
    </div>
</details>
