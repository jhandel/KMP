<?php

/**
 * Global search suggestions: the options of the search box listbox.
 *
 * The wrapper carries the message the search box announces; its children are moved into the
 * listbox by `global-search-controller.js`.
 *
 * @var \App\View\AppView $this
 * @var string|null $term Search text, or null when too short
 * @var list<\App\Services\Search\SearchGroup> $groups
 * @var bool $truncated True when the suggestions budget skipped kinds of records
 * @var list<string> $resultsPageOnly Kinds searched only on the full results page
 * @var string|null $onlyKey Kind the member picked in the search box, or null for any
 * @var string|null $onlyLabel Heading of that kind
 * @var bool $limited
 * @var int $minLength
 *
 * `UrlHelper::build()` escapes for HTML attributes itself; do not wrap it in `h()`.
 */

$resultCount = 0;
$alsoOnPage = $resultsPageOnly === [] ? null : __('Also searches {0}', implode(', ', $resultsPageOnly));
foreach ($groups as $group) {
    $resultCount += count($group->hits);
}

if ($limited) {
    $message = __('Too many searches. Wait a moment and try again.');
} elseif ($term === null) {
    $message = __('Type at least {0} characters to search.', $minLength);
} elseif ($resultCount === 0 && $onlyLabel !== null) {
    $message = __('No {0} for "{1}".', $onlyLabel, $term);
} elseif ($resultCount === 0 && !$truncated && $alsoOnPage === null) {
    $message = __('No results for "{0}".', $term);
} elseif ($resultCount === 0) {
    $message = __('No quick results for "{0}". Choose See all results to search everything.', $term);
} elseif ($truncated) {
    $message = __n(
        'First {0} result shown; more may match. Use the up and down arrow keys to review.',
        'First {0} results shown; more may match. Use the up and down arrow keys to review.',
        $resultCount,
        $resultCount,
    );
} else {
    $message = __n(
        '{0} result. Use the up and down arrow keys to review.',
        '{0} results. Use the up and down arrow keys to review.',
        $resultCount,
        $resultCount,
    );
}
?>
<div data-global-search-results data-message="<?= h($message) ?>">
    <?php foreach ($groups as $group) :
        $headingId = 'global-search-group-' . $group->key;
        ?>
        <div role="group" aria-labelledby="<?= h($headingId) ?>">
            <div class="dropdown-header" id="<?= h($headingId) ?>" role="presentation">
                <kmp-icon name="<?= h($group->icon) ?>" aria-hidden="true"></kmp-icon>
                <?= h($group->label) ?>
            </div>
            <?php if ($group->failed) : ?>
                <div class="dropdown-item-text text-danger-emphasis" role="option" aria-disabled="true"
                    aria-selected="false" id="<?= h('global-search-option-' . $group->key . '-failed') ?>">
                    <?= h(__('{0} could not be searched. Try again.', $group->label)) ?>
                </div>
            <?php endif; ?>
            <?php foreach ($group->hits as $index => $hit) :
                $optionId = 'global-search-option-' . $group->key . '-' . $index;
                ?>
                <?php if ($hit->url !== null) : ?>
                    <a class="dropdown-item global-search-option" role="option" aria-selected="false"
                        id="<?= h($optionId) ?>" href="<?= $this->Url->build($hit->url) ?>">
                        <span class="global-search-title"><?= h($hit->title) ?></span>
                        <?php if ($hit->subtitle !== null) : ?>
                            <span class="global-search-subtitle"><?= h($hit->subtitle) ?></span>
                        <?php endif; ?>
                    </a>
                <?php else : ?>
                    <div class="dropdown-item-text global-search-option" role="option" aria-disabled="true"
                        aria-selected="false" id="<?= h($optionId) ?>">
                        <span class="global-search-title"><?= h($hit->title) ?></span>
                        <?php if ($hit->subtitle !== null) : ?>
                            <span class="global-search-subtitle"><?= h($hit->subtitle) ?></span>
                        <?php endif; ?>
                        <span class="visually-hidden"><?= h(__('No page you can open')) ?></span>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php if ($group->hasMore) : ?>
                <a class="dropdown-item global-search-option small" role="option" aria-selected="false"
                    id="<?= h('global-search-option-' . $group->key . '-more') ?>"
                    href="<?= $this->Url->build([
                        'controller' => 'Search', 'action' => 'index', 'plugin' => null,
                        '?' => ['q' => $term, 'type' => $group->key],
                        '#' => 'search-results-' . $group->key,
                    ]) ?>">
                    <?= h(__('More {0}', $group->label)) ?>
                </a>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    <?php if ($term !== null && !$limited && ($groups !== [] || $truncated || $alsoOnPage !== null)) : ?>
        <a class="dropdown-item global-search-option border-top" role="option" aria-selected="false"
            id="global-search-option-all"
            href="<?= $this->Url->build([
                'controller' => 'Search', 'action' => 'index', 'plugin' => null,
                '?' => array_filter(['q' => $term, 'type' => $onlyKey]),
            ]) ?>">
            <?= h($onlyLabel === null
                ? __('See all results for "{0}"', $term)
                : __('See all {0} for "{1}"', $onlyLabel, $term)) ?>
            <?php if ($truncated) : ?>
                <span class="global-search-subtitle"><?= h(__('More kinds of records may match')) ?></span>
            <?php elseif ($alsoOnPage !== null) : ?>
                <span class="global-search-subtitle"><?= h($alsoOnPage) ?></span>
            <?php endif; ?>
        </a>
    <?php endif; ?>
</div>
