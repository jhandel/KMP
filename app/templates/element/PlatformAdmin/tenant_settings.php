<?php
declare(strict_types=1);

// phpcs:disable Generic.Files.LineLength.TooLong

/**
 * @var \App\View\AppView $this
 * @var bool $creating
 * @var array<string, string> $formData
 */
?>
<section class="card mb-4" aria-labelledby="documents-config-heading">
    <div class="card-body">
        <h2 id="documents-config-heading" class="h5"><?= __('Document Storage') ?></h2>
        <?= $this->element('PlatformAdmin/tenant_config_docs', ['section' => 'documents']) ?>
        <div class="row g-3">
            <div class="col-12 col-lg-6">
                <?= $this->Form->control('documents_blob_container', [
                    'label' => __('Azure blob container'),
                    'value' => $formData['documents_blob_container'],
                    'help' => __('Lowercase Azure container name. Leave blank to use the platform default/prefix.'),
                ]) ?>
            </div>
            <div class="col-12 col-lg-6">
                <?= $this->Form->control('documents_blob_prefix', [
                    'label' => __('Blob object prefix'),
                    'value' => $formData['documents_blob_prefix'],
                    'help' => __('Safe relative prefix only, such as tenants/example.'),
                ]) ?>
            </div>
        </div>
    </div>
</section>

<div data-controller="tenant-email">
    <section class="card mb-3" aria-labelledby="email-config-heading" data-action="change->tenant-email#changed">
        <div class="card-body">
            <h2 id="email-config-heading" class="h5"><?= __('Email Integration') ?></h2>
            <?= $this->element('PlatformAdmin/tenant_config_docs', ['section' => 'email']) ?>
            <div class="row g-3">
                <div class="col-12 col-lg-4">
                    <?= $this->Form->control('email_mode', [
                        'type' => 'select',
                        'label' => __('Email mode'),
                        'value' => $formData['email_mode'],
                        'disabled' => $creating ? ['disabled'] : [],
                        'data-tenant-email-target' => 'mode',
                        'options' => [
                            'default' => __('Platform default'),
                            'disabled' => __('Disabled'),
                            'azure' => __('Azure Communication Services'),
                            'smtp' => __('SMTP'),
                            'sendgrid' => __('SendGrid'),
                            'resend' => __('Resend'),
                        ],
                        'help' => $creating
                            ? __('New tenants need email so the first administrator can claim access.')
                            : __('Choose how this tenant sends email.'),
                    ]) ?>
                </div>
                <div class="col-12 col-lg-4">
                    <?= $this->Form->control('email_from_address', [
                        'type' => 'email',
                        'label' => __('Sender email address'),
                        'value' => $formData['email_from_address'],
                        'help' => __('Address tenant mail is sent from. Must be a full address with a dotted domain, e.g. noreply@example.org.'),
                    ]) ?>
                </div>
                <div class="col-12 col-lg-4">
                    <?= $this->Form->control('email_from_name', [
                        'label' => __('Sender display name'),
                        'value' => $formData['email_from_name'],
                        'help' => __('Friendly name shown to recipients, up to 120 characters. Optional.'),
                    ]) ?>
                </div>
                <div class="col-12 col-lg-6" data-tenant-email-target="field" data-modes="sendgrid resend">
                    <?= $this->Form->control('email_endpoint_url', [
                        'label' => __('SendGrid or Resend endpoint URL'),
                        'value' => $formData['email_endpoint_url'],
                        'help' => __('Leave blank for the official provider endpoint.'),
                    ]) ?>
                </div>
                <div class="col-12 col-lg-6" data-tenant-email-target="field" data-modes="sendgrid resend">
                    <?= $this->Form->control('email_api_secret_ref', [
                        'label' => __('SendGrid or Resend API key secret reference'),
                        'value' => $formData['email_api_secret_ref'],
                        'help' => __('Reference/name only, never the secret value.'),
                    ]) ?>
                </div>
                <div class="col-12 col-lg-6" data-tenant-email-target="field" data-modes="azure">
                    <?= $this->Form->control('email_azure_connection_string_secret_ref', [
                        'label' => __('Azure Communication Services connection string secret reference'),
                        'value' => $formData['email_azure_connection_string_secret_ref'],
                        'help' => __('Reference/name only for the ACS connection string secret.'),
                    ]) ?>
                </div>
                <div class="col-12 col-lg-3" data-tenant-email-target="field" data-modes="azure">
                    <?= $this->Form->control('email_azure_api_version', [
                        'label' => __('Azure Communication Services API version'),
                        'value' => $formData['email_azure_api_version'],
                        'help' => __('Leave blank for the default API version.'),
                    ]) ?>
                </div>
                <div class="col-12 col-lg-3" data-tenant-email-target="field" data-modes="smtp">
                    <?= $this->Form->control('email_smtp_host', [
                        'label' => __('SMTP host'),
                        'value' => $formData['email_smtp_host'],
                        'help' => __('Hostname of the SMTP relay. Only used when email mode is SMTP.'),
                    ]) ?>
                </div>
                <div class="col-12 col-lg-2" data-tenant-email-target="field" data-modes="smtp">
                    <?= $this->Form->control('email_smtp_port', [
                        'label' => __('SMTP port'),
                        'value' => $formData['email_smtp_port'],
                        'help' => __('1-65535; commonly 587 (TLS) or 25.'),
                    ]) ?>
                </div>
                <div class="col-12 col-lg-4" data-tenant-email-target="field" data-modes="smtp">
                    <?= $this->Form->control('email_smtp_username', [
                        'label' => __('SMTP username'),
                        'value' => $formData['email_smtp_username'],
                        'help' => __('Login user for the relay. Leave blank for unauthenticated relays.'),
                    ]) ?>
                </div>
                <div class="col-12 col-lg-4" data-tenant-email-target="field" data-modes="smtp">
                    <?= $this->Form->control('email_smtp_password_secret_ref', [
                        'label' => __('SMTP password secret reference'),
                        'value' => $formData['email_smtp_password_secret_ref'],
                        'help' => __('Reference/name only, never the password — e.g. tenant.example.smtp-password. Leave blank for unauthenticated relays.'),
                    ]) ?>
                </div>
                <div class="col-12 col-lg-2 align-self-center" data-tenant-email-target="field" data-modes="smtp">
                    <?= $this->Form->control('email_smtp_tls', [
                        'type' => 'checkbox',
                        'label' => __('Use SMTP TLS'),
                        'checked' => $formData['email_smtp_tls'] === '1',
                    ]) ?>
                </div>
            </div>
        </div>
    </section>
    <?= $this->element('PlatformAdmin/email_change_confirmation') ?>
</div>
