<?php

/**
 * Global search results page.
 *
 * @var \App\View\AppView $this
 * @var string|null $term Search text, or null when too short
 * @var string $typedTerm Text as typed, for the search field
 * @var list<\App\Services\Search\SearchGroup> $groups
 * @var bool $limited
 * @var int $minLength
 * @var string|null $onlyKey Kind of record the page is narrowed to
 */

$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo h($this->KMP->getAppSetting('KMP.ShortSiteTitle')) . ': ' . h(__('Search'));
$this->KMP->endBlock();

$helpText = __('Finds members, officers, gatherings, awards, reports, warrants, pages, and more that you can see.');
$resultCount = 0;
foreach ($groups as $group) {
    $resultCount += count($group->hits);
}
?>
<h1 class="h3"><?= h(__('Search')) ?></h1>

<form class="row g-2 mb-4" role="search" method="get" aria-label="<?= h(__('Search again')) ?>"
    action="<?= h($this->Url->build(['controller' => 'Search', 'action' => 'index', 'plugin' => null])) ?>">
    <div class="col-12 col-md-8 col-lg-6">
        <label class="form-label" for="search-page-term"><?= h(__('Search for')) ?></label>
        <input class="form-control" type="search" id="search-page-term" name="q" value="<?= h($typedTerm) ?>"
            maxlength="100" autocomplete="off" aria-describedby="search-page-help">
        <div class="form-text" id="search-page-help">
            <?= h($helpText) ?>
        </div>
    </div>
    <div class="col-12">
        <button class="btn btn-primary" type="submit"><?= h(__('Search')) ?></button>
    </div>
</form>

<div role="status">
    <?php if ($limited) : ?>
        <p class="alert alert-warning"><?= h(__('Too many searches. Wait a moment and try again.')) ?></p>
    <?php elseif ($term === null) : ?>
        <?php if ($typedTerm !== '') : ?>
            <p class="alert alert-info"><?= h(__('Type at least {0} characters to search.', $minLength)) ?></p>
        <?php endif; ?>
    <?php elseif ($resultCount === 0 && $groups === []) : ?>
        <p class="alert alert-info"><?= h(__('No results for "{0}".', $term)) ?></p>
    <?php else : ?>
        <p class="text-body-secondary">
            <?= h(__n('{0} result for "{1}"', '{0} results for "{1}"', $resultCount, $resultCount, $term)) ?>
        </p>
    <?php endif; ?>
</div>

<?php if ($onlyKey !== null && $term !== null) : ?>
    <p>
        <?= $this->Html->link(
            __('Search everything for "{0}"', $term),
            ['controller' => 'Search', 'action' => 'index', 'plugin' => null, '?' => ['q' => $term]],
        ) ?>
    </p>
<?php endif; ?>

<?php foreach ($groups as $group) :
    $headingId = 'search-results-' . $group->key;
    ?>
    <section class="mb-4" aria-labelledby="<?= h($headingId) ?>">
        <h2 class="h5" id="<?= h($headingId) ?>">
            <kmp-icon name="<?= h($group->icon) ?>" aria-hidden="true"></kmp-icon>
            <?= h($group->label) ?>
        </h2>
        <?php if ($group->failed) : ?>
            <p class="alert alert-danger" role="alert">
                <?= h(__('{0} could not be searched. Try again.', $group->label)) ?>
            </p>
        <?php endif; ?>
        <?php if ($group->hits !== []) : ?>
            <ul class="list-group">
                <?php foreach ($group->hits as $hit) : ?>
                    <li class="list-group-item">
                        <?php if ($hit->url !== null) : ?>
                            <?= $this->Html->link($hit->title, $hit->url, ['class' => 'fw-semibold']) ?>
                        <?php else : ?>
                            <span class="fw-semibold"><?= h($hit->title) ?></span>
                        <?php endif; ?>
                        <?php if ($hit->subtitle !== null) : ?>
                            <span class="text-body-secondary ms-2"><?= h($hit->subtitle) ?></span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if ($group->hasMore) : ?>
            <p class="mt-2 mb-0">
                <?php if ($onlyKey === null) : ?>
                    <?= $this->Html->link(
                        __('More {0}', $group->label),
                        [
                            'controller' => 'Search', 'action' => 'index', 'plugin' => null,
                            '?' => ['q' => $term, 'type' => $group->key],
                        ],
                    ) ?>
                <?php else : ?>
                    <?= h(__('Showing the first {0}. Add more to your search to narrow it.', count($group->hits))) ?>
                <?php endif; ?>
            </p>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
