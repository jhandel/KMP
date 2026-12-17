<?php
declare(strict_types=1);

/**
 * Versions tab of the form designer: publish, version history, discard, retire and delete.
 *
 * @var \App\View\AppView $this
 * @var \Reports\Model\Entity\Form $form
 * @var \Reports\Model\Entity\FormVersion|null $draft
 * @var list<\Reports\Model\Entity\FormVersion> $versionList
 * @var string $designerState
 * @var bool $canEdit
 * @var bool $canPublish
 * @var bool $canRetire
 * @var bool $canDelete
 */

$published = array_values(array_filter($versionList, fn($v) => !$v->isDraft()));
?>
<?php if ($canPublish && $canEdit) : ?>
    <section class="mb-4" aria-labelledby="reports-publish-heading">
        <h2 class="h5" id="reports-publish-heading"><?= __('Publish') ?></h2>
        <p class="text-body-secondary">
            <?= $form->hasPublishedVersion()
                ? __('Publishing freezes the current draft as a new version. '
                    . 'Reports already started keep the version they began with.')
                : __('Publishing makes the first version available. '
                    . 'Field keys are locked after the first publish, because answers are stored by key.') ?>
        </p>
        <div class="mb-3">
            <label class="form-label" for="reports-change-summary"><?= __('Change summary') ?></label>
            <textarea class="form-control" id="reports-change-summary" rows="2" maxlength="2000"
                aria-describedby="reports-change-summary-help"
                data-reports-form-designer-target="publishSummary"></textarea>
            <div class="form-text" id="reports-change-summary-help">
                <?= __('Optional. Tell other designers what changed, '
                    . 'for example "Added the demo readiness checklist".') ?>
            </div>
        </div>
        <button type="button" class="btn btn-primary" data-action="reports-form-designer#publish">
            <?= __('Save and publish') ?>
        </button>
    </section>
<?php endif; ?>

<section class="mb-4" aria-labelledby="reports-versions-heading">
    <h2 class="h5" id="reports-versions-heading"><?= __('Versions') ?></h2>
    <div class="table-responsive">
        <table class="table table-sm align-middle">
            <thead>
                <tr>
                    <th scope="col"><?= __('Version') ?></th>
                    <th scope="col"><?= __('Status') ?></th>
                    <th scope="col"><?= __('Published') ?></th>
                    <th scope="col"><?= __('Change summary') ?></th>
                    <th scope="col"><span class="visually-hidden"><?= __('Actions') ?></span></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($versionList as $version) :
                    $previous = null;
                    foreach ($published as $candidate) {
                        if ($candidate->version < $version->version) {
                            $previous = $candidate;
                            break;
                        }
                    }
                    ?>
                    <tr>
                        <th scope="row"><?= h((string)$version->version) ?></th>
                        <td>
                            <?php if ($version->isDraft()) : ?>
                                <span class="badge text-bg-warning"><?= __('Draft') ?></span>
                            <?php elseif ($version->id === $form->current_version_id) : ?>
                                <span class="badge text-bg-success"><?= __('Current') ?></span>
                            <?php else : ?>
                                <span class="badge text-bg-light border"><?= __('Earlier') ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($version->published_at !== null) : ?>
                                <?= h($this->Timezone->format($version->published_at, null, 'Y-m-d H:i')) ?>
                                <?php if ($version->published_by_member) : ?>
                                    <?= __('by {0}', h($version->published_by_member->sca_name)) ?>
                                <?php endif; ?>
                            <?php else : ?>
                                <span class="text-body-secondary"><?= __('Not published') ?></span>
                            <?php endif; ?>
                        </td>
                        <td><?= h($version->change_summary ?? '') ?></td>
                        <td class="text-end text-nowrap">
                            <?php if ($previous !== null || $version->isDraft() || count($versionList) > 1) : ?>
                                <?= $this->Html->link(
                                    $previous !== null
                                        ? __('Compare with version {0}', $previous->version)
                                        : __('Show the questions of version {0}', $version->version),
                                    [
                                        'action' => 'compare',
                                        $form->id,
                                        '?' => ['from' => $previous?->version ?? 0, 'to' => $version->version],
                                    ],
                                    ['class' => 'btn btn-outline-secondary btn-sm'],
                                ) ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<?php if ($canEdit && $draft !== null && $form->hasPublishedVersion()) : ?>
    <section class="mb-4" aria-labelledby="reports-discard-heading">
        <h2 class="h5" id="reports-discard-heading"><?= __('Discard the draft') ?></h2>
        <p class="text-body-secondary">
            <?= __('Throw away the unpublished changes and go back to the current version.') ?>
        </p>
        <?= $this->Form->postLink(__('Discard draft version {0}', $draft->version), [
            'action' => 'discardDraft',
            $form->id,
        ], [
            'class' => 'btn btn-outline-danger btn-sm',
            'data' => ['state' => $designerState],
            'confirm' => __('Discard the unpublished changes? This can\'t be undone.'),
        ]) ?>
    </section>
<?php endif; ?>

<?php if ($canRetire) : ?>
    <section class="mb-4" aria-labelledby="reports-retire-heading">
        <h2 class="h5" id="reports-retire-heading"><?= $form->isRetired() ? __('Restore') : __('Retire') ?></h2>
        <?php if ($form->isRetired()) : ?>
            <p class="text-body-secondary"><?= __('Allow new reports on this form again.') ?></p>
            <?= $this->Form->postLink(__('Restore form'), ['action' => 'restore', $form->id], [
                'class' => 'btn btn-outline-primary btn-sm',
            ]) ?>
        <?php else : ?>
            <p class="text-body-secondary">
                <?= __('Retiring stops new reports on this form. '
                    . 'Its versions and filed reports are kept, and it can be restored.') ?>
            </p>
            <?= $this->Form->postLink(__('Retire form'), ['action' => 'retire', $form->id], [
                'class' => 'btn btn-outline-danger btn-sm',
                'confirm' => __('Retire this form? No new reports can be started until it is restored.'),
            ]) ?>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php if ($canDelete) : ?>
    <section class="mb-4" aria-labelledby="reports-delete-heading">
        <h2 class="h5" id="reports-delete-heading"><?= __('Delete') ?></h2>
        <p class="text-body-secondary"><?= __('This form has never been published, so it can be deleted.') ?></p>
        <?= $this->Form->postLink(__('Delete form'), ['action' => 'delete', $form->id], [
            'class' => 'btn btn-outline-danger btn-sm',
            'data' => ['state' => $designerState],
            'confirm' => __('Delete this form and its draft? This can\'t be undone.'),
        ]) ?>
    </section>
<?php endif; ?>
