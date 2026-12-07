<?php
declare(strict_types=1);

/**
 * Render the questions of a report form version.
 *
 * Outputs fields only; the caller supplies the surrounding <form>. Answers post as
 * `answers[<key>]`. The `reports-form` Stimulus controller applies show rules (hidden questions are
 * disabled, so they are neither validated nor sent) and adds and removes table rows.
 *
 * @var \App\View\AppView $this
 * @var array<string, mixed> $schema Decoded version schema.
 * @var array<string, mixed>|null $answers Answers by field key, to fill the form again.
 * @var array<string, string>|null $selectedLabels Names of the members and gatherings already picked, by key.
 * @var array<string, list<string>>|null $errors Messages by field key.
 * @var array<string, array<int, string>>|null $pickerChoices Branch, office and activity choices by key.
 * @var string|null $gatheringSearchUrl Search endpoint for gathering pickers.
 * @var string|null $idPrefix Prefix that keeps control ids unique on the page.
 * @var array<string, array<string, mixed>>|null $blocks Resolved data blocks by field key (see `DataBlocks`).
 * @var list<string>|null $withheldKeys Sensitive questions whose saved answer the person filing can't see.
 * @var list<string>|null $dependentKeys Questions that depend on a withheld answer and can't be changed.
 * @var list<string>|null $removedSections Sections whose answers were removed; they are not asked again.
 * @var array<string, array<int, array<string, list<string>>>>|null $cellErrors Table cell messages by field
 *   key, row and column key.
 * @var int|null $reportBranchId Branch the report is about, for pickers limited to it.
 */

$answers ??= [];
$errors ??= [];
$pickerChoices ??= [];
$selectedLabels ??= [];
$gatheringSearchUrl ??= null;
$idPrefix ??= 'report';
$blocks ??= null;
$withheldKeys ??= [];
$dependentKeys ??= [];
$removedSections ??= [];
$cellErrors ??= [];
$reportBranchId ??= null;
$sections = array_values(array_filter((array)($schema['sections'] ?? []), 'is_array'));
?>
<div class="reports-form"
    data-controller="reports-form"
    data-action="input->reports-form#refresh change->reports-form#refresh">
    <?php foreach ($sections as $section) :
        $sectionKey = (string)($section['key'] ?? '');
        $headingId = $idPrefix . '-section-' . $sectionKey;
        $showIf = $section['show_if'] ?? null;
        if (in_array($sectionKey, $removedSections, true)) : ?>
            <section class="mb-4" aria-labelledby="<?= h($headingId) ?>">
                <h2 class="h4" id="<?= h($headingId) ?>"><?= h($section['title'] ?? '') ?></h2>
                <p class="text-body-secondary">
                    <?= __('The answers in this section were removed and can\'t be read or filled in again.') ?>
                </p>
            </section>
            <?php continue;
        endif;
        ?>
        <section class="mb-4" aria-labelledby="<?= h($headingId) ?>">
            <?php if ($showIf !== null) : ?>
            <fieldset role="none" class="reports-conditional" data-reports-form-target="conditional"
                data-show-if="<?= h(json_encode($showIf)) ?>">
            <?php endif; ?>
            <h2 class="h4" id="<?= h($headingId) ?>"><?= h($section['title'] ?? '') ?></h2>
            <?php if (!empty($section['description'])) : ?>
                <p class="text-body-secondary"><?= nl2br(h((string)$section['description'])) ?></p>
            <?php endif; ?>
            <?php foreach (array_values(array_filter((array)($section['fields'] ?? []), 'is_array')) as $field) :
                $key = (string)($field['key'] ?? '');
                $fieldHtml = ($field['type'] ?? null) === 'data_block'
                    ? $this->element('Reports.data_block', ['field' => $field, 'block' => $blocks[$key] ?? null])
                    : $this->element('Reports.form_field', [
                    'field' => $field,
                    'value' => $answers[$key] ?? null,
                    'messages' => $errors[$key] ?? [],
                    'choices' => $pickerChoices[$key] ?? [],
                    'selectedLabel' => $selectedLabels[$key] ?? null,
                    'gatheringSearchUrl' => $gatheringSearchUrl,
                    'idPrefix' => $idPrefix,
                    'withheld' => in_array($key, $withheldKeys, true),
                    'dependent' => in_array($key, $dependentKeys, true),
                    'cellMessages' => $cellErrors[$key] ?? [],
                    'reportBranchId' => $reportBranchId,
                ]);
                if (isset($field['show_if'])) : ?>
                    <fieldset role="none" class="reports-conditional" data-reports-form-target="conditional"
                        data-show-if="<?= h(json_encode($field['show_if'])) ?>"><?= $fieldHtml ?></fieldset>
                <?php else : ?>
                    <?= $fieldHtml ?>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php if ($showIf !== null) : ?>
            </fieldset>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
    <div class="visually-hidden" role="status" aria-live="polite" data-reports-form-target="status"></div>
</div>
