<?php
declare(strict_types=1);

/**
 * Who a report goes to, worked out from the answers so far (filing page and the designer's routing tester).
 *
 * @var \App\View\AppView $this
 * @var array{office_id: int, branch_id: int}|null $owner
 * @var list<array<string, mixed>> $recipients
 * @var bool|null $forDesigner Whether the designer's routing tester is showing it (adds addresses).
 * @var list<array{message: string}>|null $settingErrors Problems with the settings being tested.
 */

$forDesigner ??= false;
$siteTitle = (string)$this->KMP->getAppSetting('KMP.ShortSiteTitle');
$settingErrors ??= [];
$notes = [
    'owning' => __('receives the report'),
    'upline' => __('the office above'),
    'extra' => __('copy'),
    'conditional' => __('copy, because of the answers'),
];
?>
<?php if ($settingErrors !== []) : ?>
    <div class="alert alert-warning">
        <p class="mb-1"><?= __('Fix these before saving:') ?></p>
        <ul class="mb-0">
            <?php foreach ($settingErrors as $problem) : ?>
                <li><?= h($problem['message']) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>
<?php if ($owner === null || $recipients === []) : ?>
    <p class="mb-0">
        <?= $forDesigner
            ? __('No office receives the report with this branch and these answers. '
                . 'Add an office for it, or a fallback office.')
            : __('Answer the questions above to see who receives this report.') ?>
    </p>
<?php else : ?>
    <p class="mb-1"><?= $forDesigner ? __('The report goes to:') : __('When you submit, it goes to:') ?></p>
    <ul class="mb-1">
        <?php foreach ($recipients as $recipient) : ?>
            <li>
                <?= h((string)$recipient['label']) ?>
                <?php $note = $notes[$recipient['reason']] ?? $recipient['reason']; ?>
                <span class="text-body-secondary">(<?= h($note) ?>)</span>
                <?php if ($forDesigner) : ?>
                    <span class="small text-body-secondary">
                        — <?= $recipient['address'] !== null
                            ? h((string)$recipient['address'])
                            : h(__('no email address; they read it in {0}', $siteTitle)) ?>
                    </span>
                <?php elseif ($recipient['address'] === null) : ?>
                    <span class="small text-body-secondary">
                        — <?= h(__('no email address there now, so no email is sent')) ?>
                    </span>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
    <p class="small text-body-secondary mb-0">
        <?= h(__('Offices further up read it in {0} and get it in their daily summary.', $siteTitle)) ?>
    </p>
<?php endif; ?>
