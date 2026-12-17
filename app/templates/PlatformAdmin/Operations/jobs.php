<?php
declare(strict_types=1);

/** @var list<array<string, mixed>> $jobs */
$this->assign('title', __('Platform jobs'));
?>
<h1 class="h2"><?= __('Platform jobs') ?></h1>
<p><?= __('Open one of the latest 100 jobs to see its progress or retry a failed operation.') ?></p>
<section class="card" aria-label="<?= __('Job history') ?>">
    <?= $this->element('PlatformAdmin/jobs', ['jobs' => $jobs, 'showTenant' => true]) ?>
</section>
