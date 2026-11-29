<?php

use App\Services\ModuleTabs;

if (!empty($pluginViewCells[ModuleTabs::TYPE_TAB])) : ?>
    <?php foreach ($pluginViewCells[ModuleTabs::TYPE_TAB] as $tab) : ?>
        <button class="nav-link <?= ($activateFirst ? ' active ' : '') ?>"
            id="nav-<?= $tab['id'] ?>-tab"
            data-bs-toggle="tab"
            data-bs-target="#nav-<?= $tab['id'] ?>"
            type="button"
            role="tab"
            aria-controls="nav-<?= $tab['id'] ?>"
            aria-selected="<?= $activateFirst ? 'true' : 'false' ?>"
            data-detail-tabs-target='tabBtn'
            data-tab-order="<?= $tab['order'] ?? 999 ?>"
            style="order: <?= $tab['order'] ?? 999 ?>;"><?= __($tab['label']) ?>
        </button>
        <?php
        $activateFirst = false;
    endforeach; ?>
<?php endif; ?>