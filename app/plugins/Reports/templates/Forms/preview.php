<?php
declare(strict_types=1);

/**
 * Preview fragment loaded into the designer's Preview tab. Nothing in it is saved or sent.
 *
 * @var \App\View\AppView $this
 * @var \Reports\Model\Entity\Form $form
 * @var array<string, mixed> $schema
 * @var list<array{path: string, key: string|null, message: string}> $problems
 * @var array<string, array<int, string>> $pickerChoices
 */
?>
<?php if ($problems !== []) : ?>
    <div class="alert alert-warning" role="status">
        <p class="mb-1"><?= __('The preview can\'t be shown until these problems are fixed:') ?></p>
        <ul class="mb-0">
            <?php foreach ($problems as $problem) : ?>
                <li><?= h($problem['message']) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php else : ?>
    <form class="reports-preview-form" action="#" data-reports-preview-form
        aria-label="<?= h(__('Preview of {0}', $form->name)) ?>">
        <p class="h4"><?= h($form->name) ?></p>
        <?php if ($form->description) : ?>
            <p class="text-body-secondary"><?= nl2br(h($form->description)) ?></p>
        <?php endif; ?>
        <?= $this->element('Reports.form_renderer', [
            'schema' => $schema,
            'pickerChoices' => $pickerChoices,
            'gatheringSearchUrl' => $this->Url->build(['action' => 'gatherings', $form->id]),
            'idPrefix' => 'preview',
        ]) ?>
        <div class="d-flex flex-wrap gap-2 align-items-center">
            <button type="submit" class="btn btn-primary"><?= __('Check answers') ?></button>
            <span class="small text-body-secondary">
                <?= __('Preview only: checking answers never submits the report.') ?>
            </span>
        </div>
    </form>
<?php endif; ?>
