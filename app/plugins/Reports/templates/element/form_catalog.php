<?php
declare(strict_types=1);

/**
 * Designer tab "Who files and who receives": filing rules, anchor, owning office, extra recipients, steward
 * access and the routing tester. The `reports-catalog-settings` controller builds the editor from the saved
 * settings and saves them as JSON.
 *
 * @var \App\View\AppView $this
 * @var \Reports\Model\Entity\Form $form
 * @var array<string, mixed> $catalogSettings Saved settings.
 * @var array<string, mixed> $catalogChoices Offices, departments, activities, branches, questions.
 * @var bool $canEdit
 */

$jsonAttr = fn(mixed $value): string => h((string)json_encode($value, JSON_UNESCAPED_UNICODE));
$saveUrl = $this->Url->build(['action' => 'catalogSettings', $form->id]);
$testUrl = $this->Url->build(['action' => 'routingTest', $form->id]);
?>
<div data-controller="reports-catalog-settings"
    data-reports-catalog-settings-settings-value="<?= $jsonAttr($catalogSettings) ?>"
    data-reports-catalog-settings-choices-value="<?= $jsonAttr($catalogChoices) ?>"
    data-reports-catalog-settings-editable-value="<?= $canEdit ? 'true' : 'false' ?>"
    data-reports-catalog-settings-save-url-value="<?= h($saveUrl) ?>"
    data-reports-catalog-settings-test-url-value="<?= h($testUrl) ?>">
    <p>
        <?= __('Catalog forms are filed when something happens, such as an injury or an application, instead of '
            . 'on a schedule. Members who match a filing rule find the form under File a report.') ?>
    </p>
    <p class="small text-body-secondary">
        <?= __('These settings apply to reports filed from now on, without publishing. Questions come from the '
            . 'last saved draft, so save the Fields tab first when you add a question.') ?>
    </p>
    <div class="alert alert-danger" role="alert" tabindex="-1" hidden
        data-reports-catalog-settings-target="errors"></div>
    <div data-reports-catalog-settings-target="editor"></div>
    <?php if ($canEdit) : ?>
        <div class="d-flex flex-wrap align-items-center gap-2 border-top pt-3 mb-4">
            <button type="button" class="btn btn-primary" data-action="reports-catalog-settings#save">
                <?= __('Save who files and who receives') ?>
            </button>
            <span class="small text-body-secondary" role="status" aria-live="polite"
                data-reports-catalog-settings-target="status"></span>
        </div>
    <?php endif; ?>
    <section class="card" aria-labelledby="catalog-tester-heading">
        <div class="card-body">
            <h4 class="h5" id="catalog-tester-heading"><?= __('Routing tester') ?></h4>
            <p class="small text-body-secondary">
                <?= __('Choose a branch and sample answers to see which office owns the report and who receives '
                    . 'it today. It uses the settings above, saved or not. Nothing is saved or sent.') ?>
            </p>
            <div data-reports-catalog-settings-target="tester"></div>
            <div class="mt-3" aria-live="polite" aria-busy="false"
                data-reports-catalog-settings-target="testResult"></div>
        </div>
    </section>
</div>
