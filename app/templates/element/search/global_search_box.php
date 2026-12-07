<?php

/**
 * Global search box for the page header.
 *
 * An ARIA combobox: focus stays in the field while arrow keys move through the listbox of
 * suggestions. Without JavaScript the form still submits to the results page.
 *
 * @var \App\View\AppView $this
 * @var string|null $globalSearchTerm Search text to show in the field, set by the results page
 * @var string|null $globalSearchType Kind of record picked in the type list, set by the results page
 * @var list<array{key: string, label: string}>|null $globalSearchKinds Kinds the viewer may search, set by
 *   the results page. Elsewhere the list is loaded from `Search/kinds` when the member first uses the box.
 */

use App\Services\Search\GlobalSearchService;

if (!$this->request->getAttribute('identity')) {
    return;
}
$shownTerm = $this->get('globalSearchTerm');
$shownType = $this->get('globalSearchType');
$kinds = $this->get('globalSearchKinds');
?>
<form class="global-search col-12 col-md order-last order-md-0 px-3 pb-2 pb-md-0" role="search" method="get"
    action="<?= h($this->Url->build(['controller' => 'Search', 'action' => 'index', 'plugin' => null])) ?>"
    data-controller="global-search"
    data-global-search-url-value="<?= h($this->Url->build([
        'controller' => 'Search', 'action' => 'suggest', 'plugin' => null,
    ])) ?>"
    data-global-search-kinds-url-value="<?= $this->Url->build([
        'controller' => 'Search', 'action' => 'kinds', 'plugin' => null,
    ]) ?>"
    data-global-search-kinds-loaded-value="<?= is_array($kinds) ? 'true' : 'false' ?>"
    data-global-search-min-length-value="<?= GlobalSearchService::MIN_TERM_LENGTH ?>"
    data-global-search-error-message-value="<?= h(__('Search is not available right now. Try again.')) ?>">
    <label class="visually-hidden" for="global-search-type"><?= h(__('Kind of record to search')) ?></label>
    <label class="visually-hidden" for="global-search-input">
        <?= h(__('Search members, officers, gatherings, reports, and more')) ?>
    </label>
    <div class="position-relative">
        <div class="input-group">
            <select class="form-select global-search-type" id="global-search-type" name="type"
                data-global-search-target="kind"
                data-action="change->global-search#changeKind focus->global-search#loadKinds
                    mouseenter->global-search#loadKinds touchstart->global-search#loadKinds">
                <option value=""><?= h(__('Any')) ?></option>
                <?php foreach (is_array($kinds) ? $kinds : [] as $kind) : ?>
                    <option value="<?= h($kind['key']) ?>"<?= $kind['key'] === $shownType ? ' selected' : '' ?>>
                        <?= h($kind['label']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <input class="form-control form-control-dark global-search-input" type="search"
                id="global-search-input" name="q" value="<?= h(is_string($shownTerm) ? $shownTerm : '') ?>"
                maxlength="<?= GlobalSearchService::MAX_TERM_LENGTH ?>" autocomplete="off"
                placeholder="<?= h(__('Search')) ?>"
                role="combobox" aria-autocomplete="list" aria-haspopup="listbox" aria-expanded="false"
                aria-controls="global-search-listbox" aria-keyshortcuts="Control+K Meta+K"
                data-global-search-target="input"
                data-action="input->global-search#queue keydown->global-search#navigate
                    focus->global-search#reopen focus->global-search#loadKinds">
        </div>
        <div class="dropdown-menu global-search-panel" data-global-search-target="panel">
            <div role="listbox" id="global-search-listbox" aria-label="<?= h(__('Search results')) ?>"
                data-global-search-target="listbox"></div>
            <div class="dropdown-item-text" data-global-search-target="empty" hidden></div>
        </div>
    </div>
    <div class="visually-hidden" role="status" aria-live="polite" data-global-search-target="status"></div>
</form>
