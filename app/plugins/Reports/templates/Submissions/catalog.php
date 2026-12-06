<?php
declare(strict_types=1);

/**
 * File a report: catalog forms the member may file, and catalog reports they started.
 *
 * @var \App\View\AppView $this
 * @var list<array{form: \Reports\Model\Entity\Form, capacity: string}> $catalog
 * @var array<int, string|null> $choices What each form asks before it starts.
 * @var list<\Reports\Model\Entity\Submission> $started
 */

use Reports\Model\Entity\Submission;

$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . __('File a Report');
$this->KMP->endBlock();

$byCategory = [];
foreach ($catalog as $row) {
    $byCategory[(string)($row['form']->category ?: __('Other reports'))][] = $row;
}
?>
<h3><?= __('File a Report') ?></h3>
<p class="text-body-secondary">
    <?= __('Reports you can file at any time, such as injury and incident reports and applications. '
        . 'Reports your office owes on a schedule are under {0}.', $this->Html->link(__('My Reports'), [
            'action' => 'mine',
        ])) ?>
</p>

<?php if ($started !== []) : ?>
    <section class="mb-4" aria-labelledby="catalog-started">
        <h4 id="catalog-started" class="h5"><?= __('Reports you started') ?></h4>
        <ul class="list-group">
            <?php foreach ($started as $submission) :
                $about = $submission->gathering->name ?? $submission->anchor_branch->name ?? null;
                ?>
                <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span>
                        <strong><?= h($submission->form->name) ?></strong>
                        <?php if ($about !== null) : ?>
                            · <?= h($about) ?>
                        <?php endif; ?>
                        <?php if ($submission->status === Submission::STATUS_RETURNED) : ?>
                            <span class="badge text-bg-warning"><?= __('Returned to you') ?></span>
                        <?php else : ?>
                            <span class="badge text-bg-info"><?= __('Draft') ?></span>
                        <?php endif; ?>
                        <span class="small text-body-secondary">
                            <?= __('Last saved {0}', h($this->Timezone->format($submission->modified, 'j M Y'))) ?>
                        </span>
                    </span>
                    <?= $this->Html->link(__('Continue'), ['action' => 'fill', $submission->id], [
                        'class' => 'btn btn-primary btn-sm',
                        'aria-label' => __('Continue {0}', $submission->form->name . ($about ? ', ' . $about : '')),
                    ]) ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>

<section aria-labelledby="catalog-forms">
    <h4 id="catalog-forms" class="h5"><?= __('Start a report') ?></h4>
    <?php if ($catalog === []) : ?>
        <p><?= __('There are no reports you can file this way right now.') ?></p>
    <?php endif; ?>
    <?php foreach ($byCategory as $category => $rows) : ?>
        <h5 class="h6 mt-3"><?= h($category) ?></h5>
        <div class="row row-cols-1 row-cols-md-2 g-3">
            <?php foreach ($rows as $row) :
                $form = $row['form'];
                $headingId = 'catalog-form-' . $form->id;
                ?>
                <div class="col">
                    <article class="card h-100" aria-labelledby="<?= h($headingId) ?>">
                        <div class="card-body d-flex flex-column">
                            <h6 class="card-title h5" id="<?= h($headingId) ?>"><?= h($form->name) ?></h6>
                            <?php if ($form->description) : ?>
                                <p class="card-text"><?= nl2br(h($form->description)) ?></p>
                            <?php endif; ?>
                            <div class="mt-auto">
                                <?php if ($choices[(int)$form->id] === null) : ?>
                                    <?= $this->Form->postButton(__('Start'), ['action' => 'start', $form->id], [
                                        'class' => 'btn btn-primary',
                                        'aria-label' => __('Start {0}', $form->name),
                                    ]) ?>
                                <?php else : ?>
                                    <?= $this->Html->link(__('Start'), ['action' => 'start', $form->id], [
                                        'class' => 'btn btn-primary',
                                        'aria-label' => __('Start {0}', $form->name),
                                    ]) ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </article>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>
</section>
