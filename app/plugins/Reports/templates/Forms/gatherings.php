<?php
declare(strict_types=1);

/**
 * Gathering picker suggestions (auto-complete list items).
 *
 * @var \App\View\AppView $this
 * @var list<array{id: int, name: string, start: \Cake\I18n\DateTime|null}> $gatherings
 */

foreach ($gatherings as $gathering) : ?>
    <li class="list-group-item" role="option" data-ac-value="<?= (int)$gathering['id'] ?>">
        <?= h($gathering['name']) ?><?php if ($gathering['start'] !== null) : ?>
            <span class="text-body-secondary">
                (<?= h($this->Timezone->format($gathering['start'], null, 'Y-m-d')) ?>)
            </span>
        <?php endif; ?>
    </li>
<?php endforeach;
