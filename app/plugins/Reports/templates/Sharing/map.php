<?php
declare(strict_types=1);

/**
 * Import a report form: the mapping step. Each name the form refers to gets one of this kingdom's records,
 * or is left out.
 *
 * @var \App\View\AppView $this
 * @var array<string, mixed> $document The shared form document.
 * @var string|null $documentJson The document to post back; null for a library template.
 * @var array<string, mixed>|null $template The library template it came from.
 * @var array<string, list<array{index: int, name: string, matched: int|null, selected: string}>> $rows
 * @var array<string, array<int, string>> $choices This kingdom's records by kind.
 * @var array<string, array{table: string, label: string}> $kinds
 * @var array<int, string> $departments Departments the designer may give the form.
 * @var string|int|null $departmentId
 * @var \Reports\Model\Entity\Form $form
 * @var bool $hasSettings
 * @var bool $withSettings
 * @var list<array{where: string, kind: string, limit: string, names: list<string>, message: string}> $lostLimits
 *   Limits the form would lose with the records chosen now.
 * @var string $limitsToken Names the limits listed, so the choice to go without them covers only those.
 * @var bool $allowBroader Whether the designer already chose to import without those limits.
 * @var list<array{title: string, questions: list<string>}> $outline
 */

$this->extend('/layout/TwitterBootstrap/dashboard');

$title = $template === null ? __('Import a Report Form') : __('Start from a template');
echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . $title;
$this->KMP->endBlock();

$unmatched = 0;
foreach ($rows as $list) {
    foreach ($list as $row) {
        $unmatched += $row['matched'] === null ? 1 : 0;
    }
}
$questionCount = array_sum(array_map(fn($s) => count($s['questions']), $outline));
?>

<div class="reports form content">
    <h3><?= $this->element('backButton') ?> <?= h($title) ?></h3>
    <p class="mb-1">
        <strong><?= h((string)$document['name']) ?></strong>
        <?php if ($template !== null) : ?>
            <span class="badge text-bg-secondary"><?= __('Template version {0}', (int)$template['version']) ?></span>
        <?php endif; ?>
    </p>
    <p class="text-body-secondary">
        <?= __n('{0} section', '{0} sections', count($outline), count($outline)) ?>,
        <?= __n('{0} question', '{0} questions', $questionCount, $questionCount) ?>.
        <?php if (!empty($document['description'])) : ?>
            <?= h((string)$document['description']) ?>
        <?php endif; ?>
    </p>

    <?php if ($departments === []) : ?>
        <div class="alert alert-info" role="status">
            <?= __('You can add forms for departments you head at the kingdom. You don\'t currently head '
                . 'a department, so ask someone with a kingdom-wide grant to import the form.') ?>
        </div>
    <?php else : ?>
        <?= $this->Form->create($form, ['url' => ['action' => 'import']]) ?>
        <?= $this->Form->hidden('step', ['value' => 'confirm']) ?>
        <?php if ($template !== null) : ?>
            <?= $this->Form->hidden('template_id', ['value' => (string)$template['id']]) ?>
        <?php else : ?>
            <?= $this->Form->hidden('document', ['value' => (string)$documentJson]) ?>
        <?php endif; ?>

        <fieldset class="mb-3">
            <legend class="h5"><?= __('The new form') ?></legend>
            <?= $this->Form->control('name', ['label' => __('Name'), 'required' => true]) ?>
            <?= $this->Form->control('department_id', [
                'type' => 'select',
                'label' => __('Owning department'),
                'options' => $departments,
                'empty' => __('Choose a department'),
                'value' => $departmentId,
                'required' => true,
            ]) ?>
            <?php if ($hasSettings) : ?>
                <?= $this->Form->control('with_settings', [
                    'type' => 'checkbox',
                    'label' => __('Also bring who files it, who receives it, its schedules and its gathering '
                        . 'triggers (schedules and triggers arrive switched off)'),
                    'checked' => $withSettings,
                ]) ?>
            <?php endif; ?>
        </fieldset>

        <fieldset class="mb-3">
            <legend class="h5"><?= __('Match this kingdom\'s records') ?></legend>
            <?php if ($rows === []) : ?>
                <p><?= __('The form doesn\'t name any offices, departments or activities.') ?></p>
            <?php else : ?>
                <p id="reports-map-help">
                    <?= $unmatched === 0
                        ? __('Everything the form names was found here by name. Change any match that isn\'t right.')
                        : __n(
                            '{0} name wasn\'t found here. Choose the record this kingdom uses instead, '
                                . 'or leave it out.',
                            '{0} names weren\'t found here. Choose the record this kingdom uses instead, '
                                . 'or leave them out.',
                            $unmatched,
                            $unmatched,
                        ) ?>
                </p>
                <?php foreach ($rows as $kind => $list) : ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle">
                            <caption class="caption-top fw-semibold text-body">
                                <?= h(__($kinds[$kind]['label'])) ?>
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col"><?= __('In the form') ?></th>
                                    <th scope="col"><?= __('In this kingdom') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($list as $row) :
                                    $selectId = 'map-' . $kind . '-' . $row['index'];
                                    ?>
                                    <tr>
                                        <th scope="row" class="fw-normal">
                                            <label for="<?= h($selectId) ?>"><?= h($row['name']) ?></label>
                                            <?php if ($row['matched'] === null) : ?>
                                                <span class="badge text-bg-warning ms-1"><?= __('Not found') ?></span>
                                            <?php endif; ?>
                                        </th>
                                        <td>
                                            <?= $this->Form->select(
                                                "map.$kind.{$row['index']}",
                                                $choices[$kind],
                                                [
                                                    'id' => $selectId,
                                                    'class' => 'form-select form-select-sm',
                                                    'empty' => __('Leave it out'),
                                                    'value' => $row['selected'],
                                                    'aria-describedby' => 'reports-map-help',
                                                ],
                                            ) ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </fieldset>

        <?php if ($lostLimits !== []) : ?>
            <fieldset class="alert alert-warning mb-3" aria-describedby="reports-limits-help">
                <legend class="h5"><?= __('Limits that would be lost') ?></legend>
                <p id="reports-limits-help">
                    <?= __('The form limits these to records that have no match chosen above. Choose a match '
                        . 'for them to keep the limit. If you leave them out, the limit goes with them and '
                        . 'the form covers more than its author meant.') ?>
                </p>
                <ul>
                    <?php foreach ($lostLimits as $limit) : ?>
                        <li><?= h($limit['message']) ?></li>
                    <?php endforeach; ?>
                </ul>
                <?= $this->Form->hidden('limits_shown', ['value' => $limitsToken]) ?>
                <?= $this->Form->control('allow_broader', [
                    'type' => 'checkbox',
                    'label' => __('Import it without these limits. I will check the wider scope before I publish.'),
                    'checked' => $allowBroader,
                    'id' => 'reports-allow-broader',
                ]) ?>
            </fieldset>
        <?php endif; ?>

        <div class="text-end">
            <?= $this->Form->button(__('Create the draft form'), ['class' => 'btn-primary']) ?>
        </div>
        <?= $this->Form->end() ?>
    <?php endif; ?>
</div>
