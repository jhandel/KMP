<?php
declare(strict_types=1);

use App\Services\ModuleTabs;

// phpcs:disable Generic.Files.LineLength.TooLong
?>{
"member": <?= json_encode(!empty($mobileCardDto) ? $member->extract(['first_name', 'last_name', 'sca_name', 'membership_number', 'membership_expires_on', 'background_check_expires_on', 'branch', 'profile_photo_url', 'can_share_rsvp_with_kingdom']) : $member) ?>
<?php

if (isset($pluginViewCells[ModuleTabs::TYPE_JSON]) && !empty($pluginViewCells[ModuleTabs::TYPE_JSON])) :
    foreach ($pluginViewCells[ModuleTabs::TYPE_JSON] as $cell) : ?>
, "<?= $cell['id'] ?>": <?= $this->cell($cell['cell'], [$member->id]) ?>
    <?php endforeach;
endif; ?>
}