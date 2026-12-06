<?php
declare(strict_types=1);

/**
 * One data block: KMP records shown read-only on a report (see `Reports\Services\DataBlocks`).
 *
 * @var \App\View\AppView $this
 * @var array<string, mixed> $field Data block field from the schema.
 * @var array<string, mixed>|null $block Resolved block, or null where there is no report context (preview).
 */

use Reports\Services\ReportDataSources;

$key = (string)($field['key'] ?? '');
$source = ReportDataSources::SOURCES[$field['source'] ?? ''] ?? null;
$title = (string)($field['label'] ?? ($source['label'] ?? __('Data block')));
$headingId = 'block-' . str_replace('_', '-', $key);
$help = trim((string)($field['help'] ?? ''));
?>
<section class="reports-data-block card mb-3" aria-labelledby="<?= h($headingId) ?>" data-field-key="<?= h($key) ?>"
    data-field-type="data_block">
    <div class="card-body">
        <h3 class="h5 card-title" id="<?= h($headingId) ?>">
            <?= h($title) ?>
            <?php if ($block !== null && $block['as_filed']) : ?>
                <span class="badge text-bg-secondary"><?= __('As filed') ?></span>
            <?php endif; ?>
        </h3>
        <?php if ($help !== '') : ?>
            <p class="small text-body-secondary"><?= nl2br(h($help)) ?></p>
        <?php endif; ?>

        <?php if ($block === null) : ?>
            <p class="mb-0 text-body-secondary">
                <?= __('Filled in from KMP records ({0}) when the report is filed.', h($source['label'] ?? '')) ?>
            </p>
        <?php elseif (!$block['available']) : ?>
            <p class="mb-0"><?= __('This information is not available in this kingdom.') ?></p>
        <?php else : ?>
            <?php if (!$block['as_filed']) : ?>
                <p class="small text-body-secondary">
                    <?= __('From KMP records, as they are now. If something is wrong, fix it where it is kept; '
                        . 'it updates here when you reopen the report. What is shown is saved when you submit.') ?>
                </p>
            <?php endif; ?>
            <?php if ($block['pii_hidden']) : ?>
                <p class="small text-body-secondary"><?= __('Some personal details are hidden from you.') ?></p>
            <?php endif; ?>

            <?php if ($block['summary'] !== [] && $block['mode'] !== 'table') : ?>
                <dl class="row mb-2">
                    <?php foreach ($block['summary'] as $item) : ?>
                        <dt class="col-sm-4"><?= h($item['label']) ?></dt>
                        <dd class="col-sm-8 mb-1">
                            <?php if (is_array($item['value'])) : ?>
                                <?php if ($item['value'] === []) : ?>
                                    <?= __('None') ?>
                                <?php else : ?>
                                    <ul class="list-unstyled mb-0">
                                        <?php foreach ($item['value'] as $label => $count) : ?>
                                            <?php $name = $label === '' ? __('(blank)') : $label; ?>
                                            <li><?= h($name) ?>: <?= (int)$count ?></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                            <?php else : ?>
                                <?= h((string)$item['value']) ?>
                            <?php endif; ?>
                        </dd>
                    <?php endforeach; ?>
                </dl>
            <?php endif; ?>

            <?php if ($block['mode'] !== 'summary') : ?>
                <?php if ($block['rows'] === []) : ?>
                    <p class="mb-0"><?= h($block['empty']) ?></p>
                <?php else : ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <caption class="visually-hidden"><?= h($title) ?></caption>
                            <thead>
                                <tr>
                                    <?php foreach ($block['columns'] as $label) : ?>
                                        <th scope="col"><?= h($label) ?></th>
                                    <?php endforeach; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($block['rows'] as $row) : ?>
                                    <tr<?= $row['removed'] ? ' class="text-body-secondary"' : '' ?>>
                                        <?php $first = true;
                                        foreach ($row['cells'] as $column => $text) :
                                            [$open, $close] = $first ? ['th scope="row"', 'th'] : ['td', 'td'];
                                            $first = false; ?>
                                            <<?= $open ?>>
                                                <?= h($text) ?>
                                                <?php if (isset($row['now'][$column])) : ?>
                                                    <div class="small text-body-secondary">
                                                        <?= h(__('Now: {0}', $row['now'][$column] === ''
                                                            ? __('blank') : $row['now'][$column])) ?>
                                                    </div>
                                                <?php endif; ?>
                                            </<?= $close ?>>
                                        <?php endforeach; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
