<?php
declare(strict_types=1);

use Cake\I18n\Date;

$this->extend('/layout/TwitterBootstrap/dashboard');
echo $this->KMP->startBlock('title');
echo h($this->KMP->getAppSetting('KMP.ShortSiteTitle')) . ': Permissions Warrant Roster Report';
$this->KMP->endBlock();
$day = new Date($validOn);
?>
<h2><?= __('Permissions Warrant Roster') ?></h2>
<div class="row mb-4">
    <?= $this->Form->create(null, [
        'align' => 'inline',
        'type' => 'get',
        'url' => ['controller' => 'Analytics', 'action' => 'permissionsWarrantsRoster'],
    ]) ?>
    <?= $this->Form->control('validOn', ['default' => $validOn, 'type' => 'date', 'label' => __('Valid On')]) ?>
    <?= $this->Form->control('hide', [
        'type' => 'checkbox',
        'checked' => $hide,
        'switch' => true,
        'label' => __('Hide expired memberships'),
        'help' => __('Members with a hidden or unknown expiry date stay on the list.'),
    ]) ?>
    <?= $this->Form->button(__('Submit'), ['class' => 'btn-primary']) ?>
    <?= $this->Form->end() ?>
</div>
<?php foreach ($permissionsRoster as $permissionName => $users) : ?>
    <h3><?= h($permissionName) ?></h3>
    <?php if (!$users) : ?>
        <p><?= __('No matching members.') ?></p>
        <?php continue; ?>
    <?php endif; ?>
    <div class="table-responsive" role="region" tabindex="0" aria-label="<?= h($permissionName) ?>">
        <table class="table table-striped table-sm">
            <thead>
                <tr>
                    <th scope="col"><?= __('Branch') ?></th>
                    <th scope="col"><?= __('SCA Name') ?></th>
                    <th scope="col"><?= __('Name') ?></th>
                    <th scope="col"><?= __('Email Address') ?></th>
                    <th scope="col"><?= __('Phone Number') ?></th>
                    <th scope="col"><?= __('Address') ?></th>
                    <th scope="col"><?= __('Membership #') ?></th>
                    <th scope="col"><?= __('Membership expiry') ?></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($users as $member) :
                $expiry = $member->membership_expires_on;
                $expired = $expiry !== null && $expiry < $day;
                ?>
                <tr class="<?= $expired ? 'table-danger' : '' ?>">
                    <td><?= h($member->branch['name'] ?? '') ?></td>
                    <th scope="row"><?= h($member->sca_name) ?></th>
                    <?php if ($member->has('membership_expires_on')) : ?>
                        <td><?= h($member->first_name) ?> <?= h($member->last_name) ?></td>
                        <td><?= h($member->email_address) ?></td>
                        <td><?= h($member->phone_number) ?></td>
                        <td>
                            <?= h($member->street_address) ?>, <?= h($member->city) ?>,
                            <?= h($member->state) ?> <?= h($member->zip) ?>
                        </td>
                        <td><?= h($member->membership_number) ?></td>
                        <td>
                            <?= h($this->Timezone->format($expiry, IntlDateFormatter::SHORT)) ?>
                            <?= $expired ? __('Expired') : '' ?>
                        </td>
                    <?php else : ?>
                        <td colspan="6"><?= __('Hidden') ?></td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endforeach; ?>
