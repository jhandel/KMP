<?php

use App\Services\ModuleTabs;

if (!empty($pluginViewCells[ModuleTabs::TYPE_DETAIL])) : ?>
    <?php foreach ($pluginViewCells[ModuleTabs::TYPE_DETAIL] as $details) : ?>
        <?php $cellOutput = $this->cell($details['cell'], [$id]);
        echo $cellOutput;
        ?>
        <?php
    endforeach;
endif;
