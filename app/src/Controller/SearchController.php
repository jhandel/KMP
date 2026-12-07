<?php
declare(strict_types=1);

namespace App\Controller;

use App\Services\Search\GlobalSearchService;
use App\Services\Search\SearchBudget;
use App\Services\Search\SearchOutcome;
use App\Services\Security\RequestRateLimiter;
use Cake\Http\Response;
use Cake\Log\Log;

/**
 * Global search: one box that finds members, officers, gatherings, reports, pages, and more.
 *
 * Results are private to the signed-in member, so responses are never cached or shared.
 */
class SearchController extends AppController
{
    /** A search slower than this is logged, with provider timings but never the search text. */
    private const SLOW_SEARCH_MS = 500.0;

    /** Full results page. `type` narrows the page to one kind of record. */
    public function index(GlobalSearchService $search, RequestRateLimiter $rateLimiter): ?Response
    {
        $type = $this->request->getQuery('type');
        $onlyKey = is_string($type) && $search->hasProvider($type) ? $type : null;
        $this->runSearch($search, $rateLimiter, GlobalSearchService::PAGE_LIMIT, $onlyKey, null);
        $this->set('onlyKey', $onlyKey);
        // The header search box keeps the text, so the member can change it and search again.
        $this->set('globalSearchTerm', $this->viewBuilder()->getVar('typedTerm'));

        return null;
    }

    /** Suggestions for the search box, rendered as listbox options. */
    public function suggest(GlobalSearchService $search, RequestRateLimiter $rateLimiter): ?Response
    {
        $this->viewBuilder()->setLayout('ajax');
        $this->runSearch(
            $search,
            $rateLimiter,
            GlobalSearchService::SUGGEST_LIMIT,
            null,
            SearchBudget::suggestions(),
            true,
        );

        return null;
    }

    /**
     * Authorize, rate limit, search, and hand the outcome to the view.
     */
    private function runSearch(
        GlobalSearchService $search,
        RequestRateLimiter $rateLimiter,
        int $limit,
        ?string $onlyKey,
        ?SearchBudget $budget,
        bool $suggestions = false,
    ): void {
        $this->request->allowMethod(['get']);
        $this->authorizeCurrentUrl();
        $this->response = $this->response
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('Vary', 'Cookie');

        $rawTerm = $this->request->getQuery('q');
        $term = GlobalSearchService::normalizeTerm($rawTerm);
        $outcome = new SearchOutcome();
        $limited = false;
        if ($term !== null) {
            /** @var \App\Model\Entity\Member $viewer */
            $viewer = $this->request->getAttribute('identity');
            $attempt = $rateLimiter->attempt(
                RequestRateLimiter::BUCKET_GLOBAL_SEARCH,
                (string)$viewer->getIdentifier(),
            );
            if ($attempt->allowed) {
                $outcome = $search->search($term, $viewer, $limit, $onlyKey, $budget, $suggestions);
                $this->logIfSlow($outcome);
            } else {
                $limited = true;
                $this->response = $this->response
                    ->withStatus(429)
                    ->withHeader('Retry-After', (string)$attempt->retryAfterSeconds);
            }
        }

        $this->set([
            'term' => $term,
            'typedTerm' => is_string($rawTerm) ? trim($rawTerm) : '',
            'groups' => $outcome->groups,
            'truncated' => $outcome->truncated,
            'resultsPageOnly' => $outcome->resultsPageOnly,
            'limited' => $limited,
            'minLength' => GlobalSearchService::MIN_TERM_LENGTH,
        ]);
    }

    /**
     * Log a slow search with each provider's time, so a slow provider can be found.
     */
    private function logIfSlow(SearchOutcome $outcome): void
    {
        $elapsed = $outcome->elapsedMilliseconds();
        if ($elapsed < self::SLOW_SEARCH_MS) {
            return;
        }
        $timings = $outcome->timings;
        arsort($timings);
        $parts = [];
        foreach ($timings as $key => $milliseconds) {
            $parts[] = sprintf('%s=%.0fms', $key, $milliseconds);
        }
        Log::warning(sprintf('Slow global search: %.0fms (%s)', $elapsed, implode(', ', $parts)));
    }
}
