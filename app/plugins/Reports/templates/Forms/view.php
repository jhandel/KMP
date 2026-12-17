<?php
declare(strict_types=1);

/**
 * Report form designer: Fields, Logic, Data blocks, Preview, When it's due, Who files and who receives,
 * Confirmation, Retention and Versions tabs.
 *
 * @var \App\View\AppView $this
 * @var \Reports\Model\Entity\Form $form
 * @var \Reports\Model\Entity\FormVersion|null $draft
 * @var array<string, mixed> $schema
 * @var list<string> $lockedKeys
 * @var list<\Reports\Model\Entity\FormVersion> $versionList
 * @var bool $canEdit
 * @var bool $canPublish
 * @var bool $canRetire
 * @var bool $canDelete
 * @var array<string, string> $typeLabels
 * @var array<string, mixed> $designerChoices Departments, branch types and activity groups for picker limits.
 * @var list<array<string, mixed>> $schedules Schedules with the report each would open now.
 * @var array<string, mixed> $dataSources Data block sources and their settings.
 * @var array<int, string> $sampleBranches Branches to fill a data block sample for.
 * @var array<string, string> $retentionSections Section key => title, for the Retention tab.
 * @var bool $canChangeRetention
 * @var array<string, mixed> $catalogSettings Saved catalog settings.
 * @var array<string, mixed> $catalogChoices Choices and questions for the catalog settings editor.
 * @var array{id: string, from: int|null, newest: int|null}|null $templateSource The template it started from.
 * @var string $designerState The form's versions as the page was opened (`FormVersionService::stateToken`).
 */

$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . __('Report Form') . ' - ' . h($form->name);
$this->KMP->endBlock();

$jsonAttr = fn(mixed $value): string => h((string)json_encode($value, JSON_UNESCAPED_UNICODE));
$pairs = fn(array $list): array => array_map(null, array_keys($list), array_values($list));
$choices = [
    'departments' => $pairs($designerChoices['departments']),
    'branch_types' => $designerChoices['branch_types'],
    'activity_groups' => $pairs($designerChoices['activity_groups']),
];
$tabs = [
    'fields' => __('Fields'),
    'logic' => __('Logic'),
    'blocks' => __('Data blocks'),
    'preview' => __('Preview'),
    'schedules' => __('When it\'s due'),
    'triggers' => __('After gatherings'),
    'catalog' => __('Who files and who receives'),
    'confirmation' => __('Confirmation'),
    'retention' => __('Retention'),
    'versions' => __('Versions'),
];
?>

<div class="row align-items-start mb-2">
    <div class="col">
        <h3><?= $this->element('backButton') ?> <?= h($form->name) ?></h3>
        <p class="mb-1 text-body-secondary">
            <?= h($form->department?->name ?? __('No owning department')) ?>
            <?php if ($form->category) :
                ?> · <?= h($form->category) ?><?php
            endif; ?>
            · <span class="badge <?= $form->isRetired() ? 'text-bg-secondary' : ($form->hasPublishedVersion()
                ? 'text-bg-success' : 'text-bg-warning') ?>"><?= h($form->status_label) ?></span>
            <?php if ($draft !== null && $form->hasPublishedVersion()) : ?>
                <span class="badge text-bg-info"><?= __('Unpublished changes') ?></span>
            <?php endif; ?>
        </p>
        <?php if ($form->description) : ?>
            <p class="mb-0"><?= nl2br(h($form->description)) ?></p>
        <?php endif; ?>
    </div>
    <div class="col-auto text-end">
        <?php if ($canEdit) : ?>
            <?= $this->Html->link(__('Edit details'), ['action' => 'edit', $form->id], [
                'class' => 'btn btn-outline-secondary btn-sm',
            ]) ?>
        <?php endif; ?>
        <?= $this->Html->link(__('Export'), ['controller' => 'Sharing', 'action' => 'export', $form->id], [
            'class' => 'btn btn-outline-secondary btn-sm',
        ]) ?>
        <?php if ($canPublish && $form->hasPublishedVersion() && !$form->isRetired()) : ?>
            <?= $this->Html->link(
                __('Share with other kingdoms'),
                ['controller' => 'Sharing', 'action' => 'share', $form->id],
                ['class' => 'btn btn-outline-secondary btn-sm'],
            ) ?>
        <?php endif; ?>
    </div>
</div>

<?php
$newerTemplate = $templateSource !== null && $templateSource['newest'] !== null
    && $templateSource['newest'] > (int)$templateSource['from'];
?>
<?php if ($newerTemplate) : ?>
    <div class="alert alert-info" role="status">
        <?= __(
            'The template this form started from has a newer version ({0}; this form started from version {1}). '
                . 'Your form doesn\'t change on its own.',
            $templateSource['newest'],
            $templateSource['from'] ?? '?',
        ) ?>
        <?= $this->Html->link(
            __('See what the template asks now'),
            ['controller' => 'Sharing', 'action' => 'template', $templateSource['id']],
            ['class' => 'alert-link'],
        ) ?>
    </div>
<?php endif; ?>

<?php if ($form->isRetired()) : ?>
    <div class="alert alert-secondary" role="status">
        <?= __('This form is retired: no new reports can be started and it can\'t be edited. '
            . 'Its versions and history are kept. Restore it on the Versions tab.') ?>
    </div>
<?php elseif (!$canEdit) : ?>
    <div class="alert alert-info" role="status">
        <?= __('You can view this form but not change it: it belongs to a department you don\'t head.') ?>
    </div>
<?php endif; ?>

<div data-controller="detail-tabs reports-form-designer"
    data-reports-form-designer-schema-value="<?= $jsonAttr($schema) ?>"
    data-reports-form-designer-locked-keys-value="<?= $jsonAttr($lockedKeys) ?>"
    data-reports-form-designer-type-labels-value="<?= $jsonAttr($typeLabels) ?>"
    data-reports-form-designer-choices-value="<?= $jsonAttr($choices) ?>"
    data-reports-form-designer-editable-value="<?= $canEdit ? 'true' : 'false' ?>"
    data-reports-form-designer-state-value="<?= h($designerState) ?>"
    data-reports-form-designer-save-url-value="<?= h($this->Url->build(['action' => 'saveDraft', $form->id])) ?>"
    data-reports-form-designer-publish-url-value="<?= h($this->Url->build(['action' => 'publish', $form->id])) ?>"
    data-reports-form-designer-preview-url-value="<?= h($this->Url->build(['action' => 'preview', $form->id])) ?>"
    data-reports-form-designer-sample-url-value="<?= h($this->Url->build(['action' => 'blockSample', $form->id])) ?>"
    data-reports-form-designer-data-sources-value="<?= $jsonAttr($dataSources) ?>">

    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <?php if ($canEdit) : ?>
            <button type="button" class="btn btn-primary btn-sm" data-action="reports-form-designer#save"
                data-reports-form-designer-target="saveButton"><?= __('Save draft') ?></button>
        <?php endif; ?>
        <?php if ($canPublish && $canEdit) : ?>
            <button type="button" class="btn btn-outline-primary btn-sm"
                data-action="reports-form-designer#startPublish"><?= __('Publish…') ?></button>
        <?php endif; ?>
        <span class="small text-body-secondary" role="status" aria-live="polite"
            data-reports-form-designer-target="status"><?= $draft !== null
                ? __('Draft version {0}.', $draft->version) : __('No draft: changes start a new one.') ?></span>
    </div>

    <div class="alert alert-danger" role="alert" tabindex="-1" hidden
        data-reports-form-designer-target="errors"></div>

    <nav>
        <div class="nav nav-tabs" role="tablist">
            <?php $order = 1;
            foreach ($tabs as $tabId => $tabLabel) : ?>
                <button class="nav-link<?= $order === 1 ? ' active' : '' ?>" id="nav-<?= $tabId ?>-tab"
                    data-bs-toggle="tab" data-bs-target="#nav-<?= $tabId ?>" type="button" role="tab"
                    aria-controls="nav-<?= $tabId ?>" aria-selected="<?= $order === 1 ? 'true' : 'false' ?>"
                    data-tab-order="<?= $order ?>" style="order: <?= $order ?>;"
                    data-detail-tabs-target="tabBtn"
                    data-reports-form-designer-target="<?= $tabId ?>Tab"
                    <?= $tabId === 'preview' ? 'data-action="shown.bs.tab->reports-form-designer#loadPreview"' : '' ?>
                    <?= $tabId === 'logic' ? 'data-action="shown.bs.tab->reports-form-designer#renderLogic"' : '' ?>>
                    <?= h($tabLabel) ?>
                </button>
                <?php $order++;
            endforeach; ?>
        </div>
    </nav>

    <div class="tab-content pt-3">
        <div class="tab-pane fade show active" id="nav-fields" role="tabpanel" aria-labelledby="nav-fields-tab"
            data-detail-tabs-target="tabContent">
            <div class="row g-4">
                <div class="col-lg-5">
                    <h2 class="h5"><?= __('Sections and questions') ?></h2>
                    <div data-reports-form-designer-target="outline"></div>
                </div>
                <div class="col-lg-7">
                    <h2 class="h5"><?= __('Properties') ?></h2>
                    <div data-reports-form-designer-target="properties"></div>
                </div>
            </div>
        </div>

        <div class="tab-pane fade" id="nav-logic" role="tabpanel" aria-labelledby="nav-logic-tab"
            data-detail-tabs-target="tabContent">
            <h2 class="h5"><?= __('Show rules') ?></h2>
            <p class="text-body-secondary">
                <?= __('Questions and sections are always shown unless they have a rule. A rule can only use '
                    . 'questions that come before it. Hidden questions are not checked or saved.') ?>
            </p>
            <div data-reports-form-designer-target="logic"></div>
        </div>

        <div class="tab-pane fade" id="nav-blocks" role="tabpanel" aria-labelledby="nav-blocks-tab"
            data-detail-tabs-target="tabContent">
            <h2 class="h5"><?= __('Data blocks on this form') ?></h2>
            <p class="text-body-secondary">
                <?= __('A data block fills part of the report from KMP records, so officers don\'t retype what KMP '
                    . 'knows. Filers can\'t change it; what it shows is saved with the report when it is submitted.') ?>
            </p>
            <div data-reports-form-designer-target="blocks"></div>
            <h3 class="h6 mt-4"><?= __('Sample') ?></h3>
            <div class="d-flex flex-wrap align-items-end gap-2 mb-3">
                <div>
                    <label class="form-label" for="reports-sample-branch"><?= __('Show the blocks for') ?></label>
                    <select class="form-select form-select-sm" id="reports-sample-branch"
                        data-reports-form-designer-target="sampleBranch">
                        <option value=""><?= __('Choose a branch') ?></option>
                        <?php foreach ($sampleBranches as $branchId => $branchName) : ?>
                            <option value="<?= (int)$branchId ?>"><?= h($branchName) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="button" class="btn btn-outline-secondary btn-sm"
                    data-action="reports-form-designer#loadBlockSample"><?= __('Show sample') ?></button>
            </div>
            <div class="border rounded p-3" data-reports-form-designer-target="blockSample" aria-live="polite"
                aria-busy="false">
                <p class="text-body-secondary mb-0"><?= __('Choose a branch to see a sample.') ?></p>
            </div>
        </div>

        <div class="tab-pane fade" id="nav-preview" role="tabpanel" aria-labelledby="nav-preview-tab"
            data-detail-tabs-target="tabContent">
            <div class="d-flex flex-wrap align-items-center gap-3 mb-3">
                <div class="form-check form-switch mb-0">
                    <input class="form-check-input" type="checkbox" role="switch" id="reports-preview-phone"
                        data-action="reports-form-designer#togglePhoneWidth">
                    <label class="form-check-label" for="reports-preview-phone"><?= __('Phone width') ?></label>
                </div>
                <button type="button" class="btn btn-outline-secondary btn-sm"
                    data-action="reports-form-designer#loadPreview"><?= __('Refresh preview') ?></button>
                <span class="small text-body-secondary">
                    <?= __('The preview shows unsaved changes. Nothing you enter here is saved or sent.') ?>
                </span>
            </div>
            <div class="reports-preview border rounded p-3" data-reports-form-designer-target="preview"
                aria-busy="false"></div>
        </div>

        <div class="tab-pane fade" id="nav-schedules" role="tabpanel" aria-labelledby="nav-schedules-tab"
            data-detail-tabs-target="tabContent">
            <?= $this->element('Reports.form_schedules', compact('form', 'schedules', 'canEdit', 'sampleBranches')) ?>
        </div>

        <div class="tab-pane fade" id="nav-triggers" role="tabpanel" aria-labelledby="nav-triggers-tab"
            data-detail-tabs-target="tabContent">
            <?= $this->element('Reports.form_triggers', compact('form', 'triggers', 'canEdit')) ?>
        </div>

        <div class="tab-pane fade" id="nav-catalog" role="tabpanel" aria-labelledby="nav-catalog-tab"
            data-detail-tabs-target="tabContent">
            <?= $this->element(
                'Reports.form_catalog',
                compact('form', 'catalogSettings', 'catalogChoices', 'canEdit'),
            ) ?>
        </div>

        <div class="tab-pane fade" id="nav-confirmation" role="tabpanel" aria-labelledby="nav-confirmation-tab"
            data-detail-tabs-target="tabContent">
            <?= $this->element('Reports.form_confirmation', compact('form', 'canEdit')) ?>
        </div>

        <div class="tab-pane fade" id="nav-retention" role="tabpanel" aria-labelledby="nav-retention-tab"
            data-detail-tabs-target="tabContent">
            <?= $this->element('Reports.form_retention', compact('form', 'retentionSections', 'canChangeRetention')) ?>
        </div>

        <div class="tab-pane fade" id="nav-versions" role="tabpanel" aria-labelledby="nav-versions-tab"
            data-detail-tabs-target="tabContent">
            <?= $this->element('Reports.form_versions', compact(
                'form',
                'draft',
                'versionList',
                'designerState',
                'canEdit',
                'canPublish',
                'canRetire',
                'canDelete',
            )) ?>
        </div>
    </div>
</div>
