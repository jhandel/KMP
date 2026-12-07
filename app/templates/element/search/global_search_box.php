<?php

/**
 * Global search box for the page header.
 *
 * An ARIA combobox: focus stays in the field while arrow keys move through the listbox of
 * suggestions. Without JavaScript the form still submits to the results page.
 *
 * @var \App\View\AppView $this
 * @var string|null $globalSearchTerm Search text to show in the field, set by the results page
 */

use App\Services\Search\GlobalSearchService;

if (!$this->request->getAttribute('identity')) {
    return;
}
$shownTerm = $this->get('globalSearchTerm');
?>
<form class="global-search col-12 col-md order-last order-md-0 px-3 pb-2 pb-md-0" role="search" method="get"
    action="<?= h($this->Url->build(['controller' => 'Search', 'action' => 'index', 'plugin' => null])) ?>"
    data-controller="global-search"
    data-global-search-url-value="<?= h($this->Url->build([
        'controller' => 'Search', 'action' => 'suggest', 'plugin' => null,
    ])) ?>"
    data-global-search-min-length-value="<?= GlobalSearchService::MIN_TERM_LENGTH ?>"
    data-global-search-error-message-value="<?= h(__('Search is not available right now. Try again.')) ?>">
    <label class="visually-hidden" for="global-search-input">
        <?= h(__('Search members, officers, gatherings, reports, pages, and more')) ?>
    </label>
    <div class="position-relative">
        <input class="form-control form-control-dark global-search-input" type="search" id="global-search-input"
            name="q" value="<?= h(is_string($shownTerm) ? $shownTerm : '') ?>"
            maxlength="<?= GlobalSearchService::MAX_TERM_LENGTH ?>" autocomplete="off"
            placeholder="<?= h(__('Search')) ?>"
            role="combobox" aria-autocomplete="list" aria-haspopup="listbox" aria-expanded="false"
            aria-controls="global-search-listbox" aria-keyshortcuts="Control+K Meta+K"
            data-global-search-target="input"
            data-action="input->global-search#queue keydown->global-search#navigate focus->global-search#reopen">
        <div class="dropdown-menu global-search-panel" data-global-search-target="panel">
            <div role="listbox" id="global-search-listbox" aria-label="<?= h(__('Search results')) ?>"
                data-global-search-target="listbox"></div>
            <div class="dropdown-item-text" data-global-search-target="empty" hidden></div>
        </div>
    </div>
    <div class="visually-hidden" role="status" aria-live="polite" data-global-search-target="status"></div>
</form>
