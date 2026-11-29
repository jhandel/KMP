<?php

use App\Services\ModuleTabs;

if (!empty($pluginViewCells[ModuleTabs::TYPE_TAB])) : ?>
    <?php foreach ($pluginViewCells[ModuleTabs::TYPE_TAB] as $tab) : ?>
        <div class="related tab-pane fade m-3 <?= ($activateFirst ? ' active show ' : '') ?>"
            id="nav-<?= $tab['id'] ?>"
            role="tabpanel"
            aria-labelledby="nav-<?= $tab['id'] ?>-tab"
            data-detail-tabs-target="tabContent"
            data-tab-order="<?= $tab['order'] ?? 999 ?>"
            style="order: <?= $tab['order'] ?? 999 ?>;">
            <?= $this->cell($tab['cell'], [$id, $model, $tab['entity'] ?? null]) ?>
        </div>
        <?php
        $activateFirst = false;
    endforeach; ?>
    <?php
endif; ?>