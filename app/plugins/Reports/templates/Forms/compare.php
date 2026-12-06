<?php
declare(strict_types=1);

/**
 * Field-by-field changes between two versions of a form.
 *
 * @var \App\View\AppView $this
 * @var \Reports\Model\Entity\Form $form
 * @var \Reports\Model\Entity\FormVersion|null $older
 * @var \Reports\Model\Entity\FormVersion|null $newer
 * @var list<array{key: string, label: string, change: string, details: list<string>}> $changes
 * @var array<int, \Reports\Model\Entity\FormVersion> $byNumber
 */

$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . __('Compare Versions') . ' - ' . h($form->name);
$this->KMP->endBlock();

$changeLabels = ['added' => __('Added'), 'changed' => __('Changed'), 'removed' => __('Removed')];
$changeClasses = ['added' => 'text-bg-success', 'changed' => 'text-bg-info', 'removed' => 'text-bg-danger'];
$versionName = fn($v) => $v === null ? __('nothing (new form)') : ($v->isDraft()
    ? __('draft version {0}', $v->version) : __('version {0}', $v->version));
?>

<h3>
    <?= $this->Html->link(
        __('Back to the form'),
        ['action' => 'view', $form->id, '?' => ['tab' => 'versions']],
        ['class' => 'btn btn-outline-secondary btn-sm me-2'],
    ) ?>
    <?= h($form->name) ?>
</h3>

<form method="get" class="row g-2 align-items-end mb-3">
    <div class="col-auto">
        <label class="form-label" for="compare-from"><?= __('From') ?></label>
        <select class="form-select" id="compare-from" name="from">
            <?php foreach ($byNumber as $number => $version) : ?>
                <option value="<?= (int)$number ?>"<?= $older?->version === $number ? ' selected' : '' ?>>
                    <?= h(ucfirst($versionName($version))) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-auto">
        <label class="form-label" for="compare-to"><?= __('To') ?></label>
        <select class="form-select" id="compare-to" name="to">
            <?php foreach ($byNumber as $number => $version) : ?>
                <option value="<?= (int)$number ?>"<?= $newer?->version === $number ? ' selected' : '' ?>>
                    <?= h(ucfirst($versionName($version))) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-auto">
        <button type="submit" class="btn btn-primary"><?= __('Compare') ?></button>
    </div>
</form>

<?php if ($newer === null) : ?>
    <p><?= __('Choose two versions to compare.') ?></p>
<?php else : ?>
    <h4 class="h5"><?= __('Changes from {0} to {1}', $versionName($older), $versionName($newer)) ?></h4>
    <?php if ($newer->change_summary) : ?>
        <p><strong><?= __('Change summary:') ?></strong> <?= h($newer->change_summary) ?></p>
    <?php endif; ?>
    <?php if ($changes === []) : ?>
        <p><?= __('No questions changed.') ?></p>
    <?php else : ?>
        <div class="table-responsive">
            <table class="table table-sm align-middle">
                <thead>
                    <tr>
                        <th scope="col"><?= __('Question') ?></th>
                        <th scope="col"><?= __('Key') ?></th>
                        <th scope="col"><?= __('Change') ?></th>
                        <th scope="col"><?= __('What changed') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($changes as $change) : ?>
                        <tr>
                            <th scope="row"><?= h($change['label']) ?></th>
                            <td><code><?= h($change['key']) ?></code></td>
                            <td>
                                <span class="badge <?= $changeClasses[$change['change']] ?? 'text-bg-light' ?>">
                                    <?= h($changeLabels[$change['change']] ?? $change['change']) ?>
                                </span>
                            </td>
                            <td><?= h(implode(', ', $change['details'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
<?php endif; ?>
