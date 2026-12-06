<?php
declare(strict_types=1);

/**
 * Start a catalog report: choose the office, gathering or branch it is about.
 *
 * @var \App\View\AppView $this
 * @var \Reports\Model\Entity\Form $form
 * @var string|null $choice `office`, `gathering`, `branch` or null.
 * @var array<string, string> $seats Office seats the filer can file as, keyed "office:branch".
 * @var array<int, string> $branches Branch choices.
 * @var int|null $homeBranch The filer's home branch, chosen first.
 * @var string $capacity
 * @var string|null $error
 * @var string $gatheringSearchUrl
 */

use Reports\Model\Entity\Submission;

$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . h($form->name);
$this->KMP->endBlock();

$errorId = $error !== null ? 'start-error' : null;
?>
<div class="mb-3">
    <h3><?= $this->element('backButton') ?> <?= h($form->name) ?></h3>
    <p class="mb-1"><?= __('Filing as: {0}', h(Submission::CAPACITIES[$capacity] ?? $capacity)) ?></p>
    <?php if ($form->description) : ?>
        <p class="text-body-secondary mb-0"><?= nl2br(h($form->description)) ?></p>
    <?php endif; ?>
</div>

<?= $this->Form->create(null, ['url' => ['action' => 'start', $form->id]]) ?>
<?php if ($choice === 'office') : ?>
    <fieldset class="mb-3"<?= $errorId ? ' aria-describedby="' . $errorId . '"' : '' ?>>
        <legend class="h5"><?= __('Which office are you filing as?') ?></legend>
        <?php if ($seats === []) : ?>
            <p><?= __('You don\'t hold an office this report can be filed for.') ?></p>
        <?php endif; ?>
        <?php foreach ($seats as $value => $label) :
            $id = 'start-seat-' . str_replace(':', '-', $value);
            ?>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="seat" id="<?= h($id) ?>"
                    value="<?= h($value) ?>" required<?= count($seats) === 1 ? ' checked' : '' ?>>
                <label class="form-check-label" for="<?= h($id) ?>"><?= h($label) ?></label>
            </div>
        <?php endforeach; ?>
    </fieldset>
<?php elseif ($choice === 'gathering') : ?>
    <h4 class="h5"><?= __('Which gathering is the report about?') ?></h4>
    <?= $this->element('autoCompleteControl', [
        'Form' => $this->Form,
        'inputField' => 'gathering_name',
        'resultField' => 'gathering_id',
        'url' => $gatheringSearchUrl,
        'label' => __('Gathering (required)'),
        'required' => true,
        'allowOtherValues' => false,
        'minLength' => 2,
        'additionalAttrs' => ['id' => 'start-gathering'],
    ]) ?>
    <p class="form-text"><?= __('Type part of its name. Gatherings you are on the staff of are listed first.') ?></p>
<?php elseif ($choice === 'branch') : ?>
    <div class="mb-3">
        <label class="form-label" for="start-branch"><?= __('Which branch is the report about?') ?>
            <span class="reports-required"><?= __('(required)') ?></span></label>
        <select class="form-select" id="start-branch" name="branch_id" required
            <?= $errorId ? 'aria-describedby="' . $errorId . '" aria-invalid="true"' : '' ?>>
            <option value=""><?= __('Choose…') ?></option>
            <?php foreach ($branches as $branchId => $branchName) : ?>
                <option value="<?= (int)$branchId ?>"<?= $branchId === $homeBranch ? ' selected' : '' ?>>
                    <?= h($branchName) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
<?php else : ?>
    <p><?= __('Start the report, then answer its questions. You can save a draft and come back to it.') ?></p>
<?php endif; ?>
<?php if ($error !== null) : ?>
    <div class="invalid-feedback d-block mb-3" id="start-error"><?= h($error) ?></div>
<?php endif; ?>
<button type="submit" class="btn btn-primary"><?= __('Start the report') ?></button>
<?= $this->Form->end() ?>
