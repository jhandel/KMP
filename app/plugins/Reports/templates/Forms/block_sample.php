<?php
declare(strict_types=1);

/**
 * Data block sample loaded into the designer's Data blocks tab. Nothing in it is saved.
 *
 * @var \App\View\AppView $this
 * @var \Reports\Model\Entity\Form $form
 * @var list<array{path: string, key: string|null, message: string}> $problems
 * @var array<string, array<string, mixed>> $fields
 * @var array<string, array<string, mixed>> $blocks
 * @var int $branchId
 */
?>
<?php if ($problems !== []) : ?>
    <div class="alert alert-warning mb-0" role="status">
        <p class="mb-1"><?= __('The sample can\'t be shown until these problems are fixed:') ?></p>
        <ul class="mb-0">
            <?php foreach ($problems as $problem) : ?>
                <li><?= h($problem['message']) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php elseif ($fields === []) : ?>
    <p class="mb-0"><?= __('This form has no data blocks yet.') ?></p>
<?php else : ?>
    <p class="small text-body-secondary">
        <?= __(
            'Filled in as the report would be for the chosen branch and the period open now, with you as the filer.',
        ) ?>
    </p>
    <?php foreach ($fields as $key => $field) : ?>
        <?= $this->element('Reports.data_block', ['field' => $field, 'block' => $blocks[$key] ?? null]) ?>
    <?php endforeach; ?>
<?php endif; ?>
