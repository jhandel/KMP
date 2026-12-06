<?php

/**
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\Permission $permission
 * @var \Cake\Collection\CollectionInterface|array<\App\Model\Entity\Activity> $activities
 * @var \Cake\Collection\CollectionInterface|array<\App\Model\Entity\Role> $roles
 */
?>
<?php
$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': Add Office';
$this->KMP->endBlock();

?>

<div class="officer form content">
    <?= $this->Form->create($office, ['data-controller' => 'office-form',]) ?>
    <fieldset>
        <legend><?= $this->element('backButton') ?> <?= __('Add Office') ?></legend>
        <?php
        echo $this->Form->control('name');
        echo $this->Form->control('department_id', [
            'options' => $departments,
            'empty' => true,
        ]);
        echo $this->Form->control('branch_types', [
            'type' => 'select',
            'multiple' => 'checkbox',
            'options' => $branch_types,
            'switch' => true,
            'label' => [
                'class' => 'required',
            ],

        ]);
        echo $this->Form->control('term_length', [
            'label' => 'Term (Months)',
            'type' => 'number',
            'tooltip' => 'value of 0 will be treated as no term limit',
        ]);
        echo $this->Form->control('default_contact_address');
        echo $this->Form->control('required_office', ['switch' => true, 'label' => 'Required']);
        echo $this->Form->control('can_skip_report', ['switch' => true, 'label' => 'Skip Report']);
        echo $this->Form->control('requires_warrant', ['switch' => true, 'label' => 'Warrant']);
        echo $this->Form->control('only_one_per_branch', ['switch' => true, 'label' => 'One Per Branch']);
        echo $this->Form->control('allows_emergency_replacement', [
            'switch' => true,
            'label' => __('Allows Emergency Replacement'),
            'help' => __(
                'One Emergency Replacement (ER) per branch, with the officer\'s full access. '
                . 'Needs One Per Branch.',
            ),
        ]);
        echo $this->Form->control('is_deputy', [
            'type' => 'checkbox',
            'switch' => true,
            'label' => 'Is Deputy Office',
            'data-action' => 'office-form#toggleIsDeputy',
            'data-office-form-target' => 'isDeputy',
        ]);
        echo $this->element('officeHierarchyControls', compact(
            'office',
            'report_to_offices',
            'deputy_to_offices',
            'roles',
        ));
        ?>
    </fieldset>
    <div class='text-end'><?= $this->Form->button(__('Submit'), [
                                'class' => 'btn-primary',
                            ]) ?></div>
    <?= $this->Form->end() ?>
</div>
