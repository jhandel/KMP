<?php
declare(strict_types=1);

use Cake\I18n\Date;

$this->extend('/layout/TwitterBootstrap/dashboard');
echo $this->KMP->startBlock('title');
echo h($this->KMP->getAppSetting('KMP.ShortSiteTitle')) . ': Role Assignments Report';
$this->KMP->endBlock();
$day = new Date($validOn);
?>
<h2><?= __('Role Assignments') ?></h2>
<div class="row mb-4">
    <?= $this->Form->create(null, [
        'align' => 'inline',
        'type' => 'get',
        'url' => ['controller' => 'Analytics', 'action' => 'rolesList'],
    ]) ?>
    <?= $this->Form->control('validOn', ['default' => $validOn, 'type' => 'date', 'label' => __('Valid On')]) ?>
    <?= $this->Form->button(__('Submit'), ['class' => 'btn-primary']) ?>
    <?= $this->Form->end() ?>
</div>
<?php foreach ($roles as $role) : ?>
    <h3><?= h($role->name) ?></h3>
    <?php if (!$role->member_roles) : ?>
        <p><?= __('No members assigned to this role.') ?></p>
        <?php continue; ?>
    <?php endif; ?>
    <div class="table-responsive" role="region" tabindex="0" aria-label="<?= h($role->name) ?>">
        <table class="table table-striped table-sm">
            <thead>
                <tr>
                    <th scope="col"><?= __('Branch') ?></th>
                    <th scope="col"><?= __('SCA Name') ?></th>
                    <th scope="col"><?= __('Membership #') ?></th>
                    <th scope="col"><?= __('Membership expiry') ?></th>
                    <th scope="col"><?= __('Started on') ?></th>
                    <th scope="col"><?= __('Expires on') ?></th>
                    <th scope="col"><?= __('Approved by') ?></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($role->member_roles as $assignment) :
                $member = $assignment->member;
                $expiry = $member->membership_expires_on;
                $expired = $expiry !== null && $expiry < $day;
                ?>
                <tr class="<?= $expired ? 'table-danger' : '' ?>">
                    <td><?= h($member->branch['name'] ?? '') ?></td>
                    <th scope="row"><?= h($member->sca_name) ?></th>
                    <?php if ($member->has('membership_expires_on')) : ?>
                        <td><?= h($member->membership_number) ?></td>
                        <td>
                            <?= h($this->Timezone->format($expiry, IntlDateFormatter::SHORT)) ?>
                            <?= $expired ? __('Expired') : '' ?>
                        </td>
                    <?php else : ?>
                        <td colspan="2"><?= __('Hidden') ?></td>
                    <?php endif; ?>
                    <td><?= h($this->Timezone->format($assignment->start_on, IntlDateFormatter::SHORT)) ?></td>
                    <td><?= h($this->Timezone->format($assignment->expires_on, IntlDateFormatter::SHORT)) ?></td>
                    <td><?= h($assignment->approved_by->sca_name) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endforeach; ?>
