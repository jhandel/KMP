<?php
declare(strict_types=1);

/**
 * Choose again the office a catalog draft is filed as, after its filer left the office it was started as.
 *
 * @var \App\View\AppView $this
 * @var string $stateToken
 * @var \Reports\Model\Entity\Form $form
 * @var \Reports\Model\Entity\Submission $submission
 * @var array<string, string> $seats Offices the member can file this report as, by "office:branch".
 * @var string|null $error
 */

$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . h($form->name);
$this->KMP->endBlock();

$errorId = $error !== null ? 'seat-error' : null;
?>
<div class="mb-3">
    <h3><?= $this->element('backButton') ?> <?= h($form->name) ?></h3>
    <p class="mb-0">
        <?= __('You no longer hold the office this report was started as. Your saved answers are kept. '
            . 'Choose the office you are filing as to carry on.') ?>
    </p>
</div>

<?= $this->Form->create(null, ['url' => ['action' => 'seat', $submission->id]]) ?>
<input type="hidden" name="state" value="<?= h($stateToken) ?>">
<fieldset class="mb-3" role="radiogroup" aria-labelledby="seat-legend" aria-required="true"
    <?= $errorId ? ' aria-invalid="true" aria-describedby="' . $errorId . '"' : '' ?>>
    <legend class="h5" id="seat-legend"><?= __('Which office are you filing as?') ?></legend>
    <?php foreach ($seats as $value => $label) :
        $id = 'seat-' . str_replace(':', '-', $value);
        ?>
        <div class="form-check">
            <input class="form-check-input" type="radio" name="seat" id="<?= h($id) ?>"
                value="<?= h($value) ?>" required<?= count($seats) === 1 ? ' checked' : '' ?>
                <?= $errorId ? ' aria-describedby="' . $errorId . '"' : '' ?>>
            <label class="form-check-label" for="<?= h($id) ?>"><?= h($label) ?></label>
        </div>
    <?php endforeach; ?>
</fieldset>
<?php if ($error !== null) : ?>
    <div class="invalid-feedback d-block mb-3" id="seat-error"><?= h($error) ?></div>
<?php endif; ?>
<button type="submit" class="btn btn-primary"><?= __('Use this office') ?></button>
<?= $this->Html->link(__('Cancel'), ['action' => 'catalog'], ['class' => 'btn btn-outline-secondary ms-2']) ?>
<?= $this->Form->end() ?>
