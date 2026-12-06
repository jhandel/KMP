<?php
declare(strict_types=1);

/**
 * Designer tab "Confirmation": the message a filer sees after submitting, also put in their email.
 *
 * @var \App\View\AppView $this
 * @var \Reports\Model\Entity\Form $form
 * @var bool $canEdit
 */
?>
<p>
    <?= __('Shown to the filer after they submit, and included in the email that tells them their report '
        . 'arrived. Use it for next steps, for example "Email any supporting documents to the Office Application '
        . 'Coordinator."') ?>
</p>
<?= $this->Form->create(null, ['url' => ['action' => 'confirmation', $form->id]]) ?>
<div class="mb-3">
    <label class="form-label" for="confirmation-message"><?= __('Confirmation message') ?></label>
    <textarea class="form-control" id="confirmation-message" name="confirmation_message" rows="5"
        maxlength="5000" aria-describedby="confirmation-message-help"
        <?= $canEdit ? '' : 'disabled' ?>><?= h((string)$form->confirmation_message) ?></textarea>
    <div class="form-text" id="confirmation-message-help">
        <?= __('Plain text, up to 5,000 characters. Leave it empty for no message.') ?>
    </div>
</div>
<?php if ($canEdit) : ?>
    <button type="submit" class="btn btn-primary"><?= __('Save confirmation message') ?></button>
<?php endif; ?>
<?= $this->Form->end() ?>
