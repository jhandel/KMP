<?php
declare(strict_types=1);

/**
 * Designer Retention tab: how long reports of the form are kept, with shorter periods for chosen sections.
 *
 * @var \App\View\AppView $this
 * @var \Reports\Model\Entity\Form $form
 * @var array<string, string> $retentionSections Section key => title.
 * @var bool $canChangeRetention
 * @var array{report: string, sections: array<string, string>}|null $values Posted values to show again.
 * @var array<string, string> $errors Errors by input name.
 * @var array{report: int, sections: array<string, int>, total: int}|null $affected Reports that would lose data.
 * @var string|null $confirmationToken Policy and counts shown for confirmation.
 */

$saved = (array)($form->retention ?? []);
$values ??= [
    'report' => isset($saved['report']) ? (string)$saved['report'] : '',
    'sections' => array_map('strval', (array)($saved['sections'] ?? [])),
];
$errors ??= [];
$affected ??= null;
$canChangeRetention ??= false;
$inputId = fn(string $name): string => 'retention-' . preg_replace('/[^a-z0-9_-]/', '-', $name);
$describe = function (string $name, string $helpId) use ($errors, $inputId): string {
    $ids = [$helpId];
    if (isset($errors[$name])) {
        $ids[] = $inputId($name) . '-error';
    }

    return implode(' ', $ids);
};
?>
<h4 class="h5"><?= __('How long reports are kept') ?></h4>
<p>
    <?= __('Periods count from the date a report was submitted. When the whole report\'s period ends, its '
        . 'answers, history and saved values are removed; a bare record stays (form, office, branch, period, '
        . 'who filed and when) so compliance history still shows it was filed. A section\'s period removes '
        . 'only that section\'s answers.') ?>
</p>
<p class="text-body-secondary small">
    <?= __('Leave a period empty to keep the data until a period is set. Removed data can still exist in '
        . 'backups until they age out.') ?>
</p>

<?php if (!$canChangeRetention) : ?>
    <dl class="row">
        <dt class="col-sm-4"><?= __('Whole report') ?></dt>
        <dd class="col-sm-8"><?= empty($saved['report'])
            ? __('Kept until a period is set')
            : h(__n('{0} month', '{0} months', (int)$saved['report'], (int)$saved['report'])) ?></dd>
        <?php foreach ((array)($saved['sections'] ?? []) as $key => $months) : ?>
            <dt class="col-sm-4"><?= h($retentionSections[$key] ?? $key) ?></dt>
            <dd class="col-sm-8"><?= h(__n('{0} month', '{0} months', (int)$months, (int)$months)) ?></dd>
        <?php endforeach; ?>
    </dl>
    <p class="small text-body-secondary">
        <?= __('Changing how long reports are kept needs a kingdom-wide Manage Report Forms grant.') ?>
    </p>
<?php else : ?>
    <?php if ($affected !== null && $affected['total'] > 0) : ?>
        <div class="alert alert-warning" role="alert" tabindex="-1" id="retention-warning">
            <h5 class="alert-heading h6"><?= __('This change removes data from reports already filed') ?></h5>
            <ul class="mb-2">
                <?php if ($affected['report'] > 0) : ?>
                    <li><?= h(__n(
                        '{0} report would be removed, keeping only its bare record.',
                        '{0} reports would be removed, keeping only their bare records.',
                        $affected['report'],
                        $affected['report'],
                    )) ?></li>
                <?php endif; ?>
                <?php foreach ($affected['sections'] as $key => $count) : ?>
                    <?php if ($count > 0) : ?>
                        <li><?= h(__n(
                            '{0} report would lose its "{1}" section.',
                            '{0} reports would lose their "{1}" section.',
                            $count,
                            $count,
                            $retentionSections[$key] ?? $key,
                        )) ?></li>
                    <?php endif; ?>
                <?php endforeach; ?>
            </ul>
            <p class="mb-0"><?= __('This can\'t be undone. Save again to confirm.') ?></p>
        </div>
    <?php endif; ?>

    <?= $this->Form->create(null, [
        'url' => ['controller' => 'Forms', 'action' => 'retention', $form->id],
        'novalidate' => true,
    ]) ?>
    <?php if ($affected !== null && $affected['total'] > 0) : ?>
        <input type="hidden" name="confirmed" value="<?= h($confirmationToken) ?>">
    <?php endif; ?>
    <div class="mb-3">
        <label class="form-label" for="<?= $inputId('report') ?>"><?= __('Whole report, in months') ?></label>
        <input type="number" min="1" max="1200" step="1" inputmode="numeric" name="report"
            id="<?= $inputId('report') ?>" value="<?= h($values['report']) ?>"
            class="form-control<?= isset($errors['report']) ? ' is-invalid' : '' ?>" style="max-width: 12rem"
            aria-describedby="<?= $describe('report', 'retention-report-help') ?>"
            <?= isset($errors['report']) ? 'aria-invalid="true"' : '' ?>>
        <div class="form-text" id="retention-report-help"><?= __('For example 84 for seven years.') ?></div>
        <?php if (isset($errors['report'])) : ?>
            <div class="invalid-feedback" id="<?= $inputId('report') ?>-error"><?= h($errors['report']) ?></div>
        <?php endif; ?>
    </div>

    <?php if ($retentionSections !== []) : ?>
        <fieldset class="mb-3">
            <legend class="fs-6"><?= __('Shorter periods for sections, in months') ?></legend>
            <p class="form-text mt-0" id="retention-sections-help">
                <?= __('Each must be shorter than the whole report\'s period.') ?>
            </p>
            <?php foreach ($retentionSections as $key => $title) :
                $name = "sections.$key"; ?>
                <div class="mb-2">
                    <label class="form-label" for="<?= $inputId($name) ?>"><?= h($title) ?></label>
                    <input type="number" min="1" max="1200" step="1" inputmode="numeric"
                        name="sections[<?= h($key) ?>]" id="<?= $inputId($name) ?>"
                        value="<?= h((string)($values['sections'][$key] ?? '')) ?>"
                        class="form-control<?= isset($errors[$name]) ? ' is-invalid' : '' ?>" style="max-width: 12rem"
                        aria-describedby="<?= $describe($name, 'retention-sections-help') ?>"
                        <?= isset($errors[$name]) ? 'aria-invalid="true"' : '' ?>>
                    <?php if (isset($errors[$name])) : ?>
                        <div class="invalid-feedback" id="<?= $inputId($name) ?>-error"><?= h($errors[$name]) ?></div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </fieldset>
    <?php endif; ?>

    <?= $this->Form->button(
        $affected !== null && $affected['total'] > 0 ? __('Save and remove the data') : __('Save retention'),
        ['class' => $affected !== null && $affected['total'] > 0 ? 'btn btn-danger' : 'btn btn-primary'],
    ) ?>
    <?php if ($affected !== null) : ?>
        <?= $this->Html->link(
            __('Cancel'),
            ['controller' => 'Forms', 'action' => 'view', $form->id, '#' => 'nav-retention'],
            ['class' => 'btn btn-link'],
        ) ?>
    <?php endif; ?>
    <?= $this->Form->end() ?>
<?php endif; ?>
