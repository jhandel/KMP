<?php
declare(strict_types=1);

/**
 * Add or change one gathering trigger of a report form.
 *
 * @var \App\View\AppView $this
 * @var \Reports\Model\Entity\Form $form
 * @var \Reports\Model\Entity\Trigger $trigger
 * @var list<array{activity_id: int|null, office_ids: list<int>}> $mapRows
 * @var array<int, string> $activities
 * @var list<string> $activityTypes
 * @var array<int, string> $gatheringTypes
 * @var array<int, string> $offices
 * @var array<string, string> $granularities
 * @var int $slots
 */

$this->extend('/layout/TwitterBootstrap/dashboard');

$title = $trigger->isNew() ? __('Expect a report after gatherings') : __('Edit gathering trigger');
echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . $title . ' - ' . h($form->name);
$this->KMP->endBlock();

$chosenActivities = $trigger->activityIds();
$chosenTypes = $trigger->activityTypes();
$excluded = $trigger->excludedGatheringTypeIds();
$defaults = $trigger->defaultOfficeIds();
$configErrors = array_values((array)$trigger->getError('config'));
$ordinal = fn(int $i): string => $i === 0 ? __('First choice') : __('Then');

/**
 * A row of office selects tried in order.
 *
 * @param string $name Input name prefix.
 * @param string $idPrefix Element id prefix.
 * @param list<int> $chosen Chosen offices.
 * @param string $legend Group label.
 */
$officeSlots = function (
    string $name,
    string $idPrefix,
    array $chosen,
    string $legend,
) use (
    $slots,
    $offices,
    $ordinal,
): string {
    $html = '<fieldset class="mb-2"><legend class="form-label fs-6">' . h($legend) . '</legend><div class="row g-2">';
    for ($i = 0; $i < $slots; $i++) {
        $id = $idPrefix . '-' . $i;
        $html .= '<div class="col-md-4"><label class="form-label small" for="' . h($id) . '">'
            . h($ordinal($i)) . '</label><select class="form-select" id="' . h($id) . '" name="' . h($name)
            . '[' . $i . ']"><option value="">' . h(__('No office')) . '</option>';
        foreach ($offices as $officeId => $officeName) {
            $html .= '<option value="' . (int)$officeId . '"' . (($chosen[$i] ?? null) === (int)$officeId
                ? ' selected' : '') . '>' . h($officeName) . '</option>';
        }
        $html .= '</select></div>';
    }

    return $html . '</div></fieldset>';
};
?>

<div class="reports form content">
    <?= $this->Form->create($trigger) ?>
    <h3>
        <?= $this->element('backButton') ?>
        <?= h($title) ?>: <?= h($form->name) ?>
    </h3>
    <p>
        <?= __(
            'Once a gathering with a matching activity ends, this report is expected from the office that owns it. '
                . 'The staff marked responsible for the activity get the to-do; with none, the office does.',
        ) ?>
    </p>

    <?php if ($configErrors !== []) : ?>
        <div class="alert alert-danger" role="alert">
            <ul class="mb-0">
                <?php foreach ($configErrors as $message) : ?>
                    <li><?= h($message) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <fieldset class="mb-3">
        <legend class="fs-5"><?= __('Which gatherings') ?></legend>
        <div class="row">
            <div class="col-md-6">
                <fieldset class="mb-2">
                    <legend class="form-label fs-6"><?= __('Gathering activities') ?></legend>
                    <?php foreach ($activities as $activityId => $activityName) : ?>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="activity_ids[]"
                                id="trigger-activity-<?= (int)$activityId ?>" value="<?= (int)$activityId ?>"
                                <?= in_array((int)$activityId, $chosenActivities, true) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="trigger-activity-<?= (int)$activityId ?>">
                                <?= h($activityName) ?>
                            </label>
                        </div>
                    <?php endforeach; ?>
                </fieldset>
            </div>
            <div class="col-md-6">
                <fieldset class="mb-2" aria-describedby="trigger-types-help">
                    <legend class="form-label fs-6"><?= __('Or any activity of these types') ?></legend>
                    <?php foreach ($activityTypes as $i => $type) : ?>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="activity_types[]"
                                id="trigger-type-<?= (int)$i ?>" value="<?= h($type) ?>"
                                <?= in_array($type, $chosenTypes, true) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="trigger-type-<?= (int)$i ?>"><?= h($type) ?></label>
                        </div>
                    <?php endforeach; ?>
                    <div class="form-text" id="trigger-types-help">
                        <?= __('Types are set on each gathering activity, so new activities of a type are included.') ?>
                    </div>
                </fieldset>
                <fieldset class="mb-2" aria-describedby="trigger-exclude-help">
                    <legend class="form-label fs-6"><?= __('Never for these gathering types') ?></legend>
                    <?php foreach ($gatheringTypes as $typeId => $typeName) : ?>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="exclude_gathering_type_ids[]"
                                id="trigger-exclude-<?= (int)$typeId ?>" value="<?= (int)$typeId ?>"
                                <?= in_array((int)$typeId, $excluded, true) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="trigger-exclude-<?= (int)$typeId ?>">
                                <?= h($typeName) ?>
                            </label>
                        </div>
                    <?php endforeach; ?>
                    <div class="form-text" id="trigger-exclude-help">
                        <?= __('For example practices, which a monthly report already covers.') ?>
                    </div>
                </fieldset>
            </div>
        </div>
    </fieldset>

    <fieldset class="mb-3">
        <legend class="fs-5"><?= __('How many reports') ?></legend>
        <?php foreach ($granularities as $value => $label) : ?>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="granularity"
                    id="trigger-granularity-<?= h($value) ?>"
                    value="<?= h($value) ?>" <?= $trigger->granularity === $value ? 'checked' : '' ?>>
                <label class="form-check-label" for="trigger-granularity-<?= h($value) ?>"><?= h(__($label)) ?></label>
            </div>
        <?php endforeach; ?>
        <?= $this->Form->control('due_offset_days', [
            'label' => __('Due this many days after it ends'),
            'type' => 'number',
            'min' => 0,
            'max' => 90,
            'help' => __(
                'A report opens when its gathering, or its scheduled entry, ends in the gathering\'s time zone.',
            ),
        ]) ?>
    </fieldset>

    <fieldset class="mb-3">
        <legend class="fs-5"><?= __('Office that owns each report') ?></legend>
        <p class="text-body-secondary">
            <?= __(
                'Offices are tried in order at the branch that runs the activity (its sponsor, or the host), then at '
                    . 'each branch above, so "Local, Regional, Kingdom Rapier Marshal" finds the nearest one.',
            ) ?>
        </p>
        <?= $officeSlots(
            'default_office_ids',
            'trigger-default-office',
            $defaults,
            __('Default offices: for activities without their own, and for one report per gathering'),
        ) ?>
        <?php foreach ($mapRows as $n => $row) : ?>
            <fieldset class="border rounded p-2 mb-2">
                <legend class="fs-6 float-none w-auto px-1 mb-0">
                    <?= __('Offices for one activity ({0})', $n + 1) ?>
                </legend>
                <div class="mb-2">
                    <label class="form-label" for="trigger-map-<?= (int)$n ?>-activity"><?= __('Activity') ?></label>
                    <select class="form-select" id="trigger-map-<?= (int)$n ?>-activity"
                        name="map[<?= (int)$n ?>][activity_id]">
                        <option value=""><?= __('Choose an activity') ?></option>
                        <?php foreach ($activities as $activityId => $activityName) : ?>
                            <option value="<?= (int)$activityId ?>"
                                <?= $row['activity_id'] === (int)$activityId ? 'selected' : '' ?>>
                                <?= h($activityName) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?= $officeSlots(
                    'map[' . $n . '][office_ids]',
                    'trigger-map-' . $n . '-office',
                    $row['office_ids'],
                    __('Its offices'),
                ) ?>
            </fieldset>
        <?php endforeach; ?>
        <p class="small text-body-secondary">
            <?= __('Save to get more rows. Leave a row blank to skip it.') ?>
        </p>
    </fieldset>

    <?= $this->Form->control('active', [
        'type' => 'checkbox',
        'label' => __('Active: expect reports after new and upcoming gatherings'),
    ]) ?>

    <div class="d-flex gap-2">
        <?= $this->Form->button(__('Save trigger'), ['class' => 'btn-primary']) ?>
        <?= $this->Html->link(
            __('Cancel'),
            ['controller' => 'Forms', 'action' => 'view', $form->id, '?' => ['tab' => 'triggers']],
            ['class' => 'btn btn-outline-secondary'],
        ) ?>
    </div>
    <?= $this->Form->end() ?>
</div>
