<?php
declare(strict_types=1);

namespace App\Services\Search;

use Activities\Services\ActivityGroupSearchProvider;
use Activities\Services\ActivitySearchProvider;
use App\Model\Entity\Member;
use App\Services\ModuleAvailability;
use Awards\Services\ApprovalProcessSearchProvider;
use Awards\Services\AwardSearchProvider;
use Awards\Services\BestowalSearchProvider;
use Awards\Services\BestowalTodoTemplateSearchProvider;
use Awards\Services\DomainSearchProvider;
use Awards\Services\LevelSearchProvider;
use Awards\Services\RecommendationSearchProvider;
use Awards\Services\SubmittedRecommendationSearchProvider;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\Log\Log;
use Closure;
use Officers\Services\DepartmentSearchProvider;
use Officers\Services\OfficerSearchProvider;
use Officers\Services\OfficeSearchProvider;
use Reports\Services\ReportFormSearchProvider;
use Reports\Services\SubmissionSearchProvider;
use Throwable;
use Waivers\Services\WaiverTypeSearchProvider;

/**
 * Runs one search across every kind of record and returns the results grouped by kind.
 *
 * The provider list is fixed here, in display order. To make a new kind of record
 * searchable, add its provider class to {@see self::providers()}; a module's provider lives
 * in that module and names it in `module()`, and this service decides once whether the
 * module is on for the kingdom. See `app/docs/global-search.md`.
 */
final class GlobalSearchService
{
    public const MIN_TERM_LENGTH = 2;
    public const MAX_TERM_LENGTH = 100;

    /** Results per group in the search box suggestions. */
    public const SUGGEST_LIMIT = 5;

    /** Results per group on the full results page. */
    public const PAGE_LIMIT = 25;

    /** Longest any one search query may run before PostgreSQL cancels it. */
    public const STATEMENT_TIMEOUT_MS = 1500;

    /**
     * @var list<\App\Services\Search\SearchProviderInterface>
     */
    private array $providers;

    /**
     * @var \Closure(): float
     */
    private Closure $clock;

    /**
     * @param list<\App\Services\Search\SearchProviderInterface>|null $providers Providers in display order.
     * @param \Closure(): float|null $clock Current time in milliseconds, for tests.
     * @param \Cake\Database\Connection|null $connection Connection the statement timeout applies to.
     */
    public function __construct(
        ?array $providers = null,
        ?Closure $clock = null,
        private ?Connection $connection = null,
    ) {
        $this->providers = $providers ?? self::providers();
        $this->clock = $clock ?? static fn(): float => hrtime(true) / 1e6;
    }

    /**
     * Every searchable kind of record, in display order. The order is also the priority
     * the suggestions budget follows, so everyday records come first.
     *
     * @return list<\App\Services\Search\SearchProviderInterface>
     */
    public static function providers(): array
    {
        return [
            new MemberSearchProvider(),
            new OfficerSearchProvider(),
            new GatheringSearchProvider(),
            new GatheringSearchProvider(past: true),
            new BranchSearchProvider(),
            new RecommendationSearchProvider(),
            new SubmittedRecommendationSearchProvider(),
            new BestowalSearchProvider(),
            new SubmissionSearchProvider(),
            new WarrantSearchProvider(),
            new WarrantRosterSearchProvider(),
            // Setup records, for members who manage them.
            new AwardSearchProvider(),
            new OfficeSearchProvider(),
            new ActivitySearchProvider(),
            new RoleSearchProvider(),
            new PermissionSearchProvider(),
            new GatheringTypeSearchProvider(),
            new GatheringActivitySearchProvider(),
            new ReportFormSearchProvider(),
            new WaiverTypeSearchProvider(),
            new DepartmentSearchProvider(),
            new ActivityGroupSearchProvider(),
            new DomainSearchProvider(),
            new LevelSearchProvider(),
            new ApprovalProcessSearchProvider(),
            new BestowalTodoTemplateSearchProvider(),
            new EmailTemplateSearchProvider(),
        ];
    }

    /**
     * Clean up typed search text, or return null when there is too little to search for.
     */
    public static function normalizeTerm(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $term = trim((string)preg_replace('/\s+/u', ' ', $raw));
        if (mb_strlen($term) < self::MIN_TERM_LENGTH) {
            return null;
        }

        return mb_substr($term, 0, self::MAX_TERM_LENGTH);
    }

    /**
     * Search every provider the kingdom has switched on and the viewer may use.
     *
     * Groups with no results are left out. A provider that fails is reported as a failed
     * group so the viewer is told that part of the search is missing.
     *
     * @param string $term Search text from {@see self::normalizeTerm()}.
     * @param \App\Model\Entity\Member $viewer Member the results are for.
     * @param int $limit Largest number of results per group.
     * @param string|null $onlyKey Search only the provider with this key.
     * @param \App\Services\Search\SearchBudget|null $budget Stop early once spent; null runs every provider.
     * @param bool $suggestions For the search box: skip kinds left to the full results page.
     */
    public function search(
        string $term,
        Member $viewer,
        int $limit,
        ?string $onlyKey = null,
        ?SearchBudget $budget = null,
        bool $suggestions = false,
    ): SearchOutcome {
        return $this->withStatementTimeout(fn(): SearchOutcome => $this->run(
            $term,
            $viewer,
            $limit,
            $onlyKey,
            $budget,
            $suggestions,
        ));
    }

    /**
     * The kinds of record this viewer may search, in display order, for the search box's type list.
     *
     * Asks no more than a search does: module availability and each provider's
     * `isAvailableTo()`, which must not query.
     *
     * @return list<array{key: string, label: string}>
     */
    public function kinds(Member $viewer): array
    {
        $kinds = [];
        foreach ($this->providers as $provider) {
            $module = $provider->module();
            if ($module !== null && !ModuleAvailability::enabled($module)) {
                continue;
            }
            if ($provider->isAvailableTo($viewer)) {
                $kinds[] = ['key' => $provider->key(), 'label' => $provider->label()];
            }
        }

        return $kinds;
    }

    /** Heading of the provider with this key, or null when there is none. */
    public function label(string $key): ?string
    {
        foreach ($this->providers as $provider) {
            if ($provider->key() === $key) {
                return $provider->label();
            }
        }

        return null;
    }

    /**
     * Whether a provider with this key exists, for validating a requested filter.
     */
    public function hasProvider(string $key): bool
    {
        foreach ($this->providers as $provider) {
            if ($provider->key() === $key) {
                return true;
            }
        }

        return false;
    }

    /**
     * Run the providers in order, within the budget.
     */
    private function run(
        string $term,
        Member $viewer,
        int $limit,
        ?string $onlyKey,
        ?SearchBudget $budget,
        bool $suggestions,
    ): SearchOutcome {
        $groups = [];
        $timings = [];
        $resultsPageOnly = [];
        $shown = 0;
        $started = ($this->clock)();
        foreach ($this->providers as $provider) {
            if ($onlyKey !== null && $provider->key() !== $onlyKey) {
                continue;
            }
            $module = $provider->module();
            if ($module !== null && !ModuleAvailability::enabled($module)) {
                continue;
            }
            if (!$provider->isAvailableTo($viewer)) {
                continue;
            }
            // A kind left to the results page still runs when the viewer picked it.
            if ($suggestions && $onlyKey === null && !$provider->inSuggestions()) {
                $resultsPageOnly[] = $provider->label();
                continue;
            }
            if (
                $budget !== null
                && ($shown >= $budget->maxResults || ($this->clock)() - $started >= $budget->maxMilliseconds)
            ) {
                return new SearchOutcome($groups, true, $timings, $resultsPageOnly);
            }

            $providerStarted = ($this->clock)();
            try {
                $hits = $provider->search($term, $viewer, $limit + 1);
            } catch (Throwable $exception) {
                // The search text can hold private values, so it is never logged.
                Log::error(sprintf(
                    'Global search provider "%s" failed: %s at %s:%d',
                    $provider->key(),
                    $exception::class,
                    $exception->getFile(),
                    $exception->getLine(),
                ));
                $groups[] = new SearchGroup($provider->key(), $provider->label(), $provider->icon(), failed: true);
                continue;
            } finally {
                $timings[$provider->key()] = ($this->clock)() - $providerStarted;
            }
            if ($hits === []) {
                continue;
            }

            $shownHits = array_slice($hits, 0, $limit);
            $shown += count($shownHits);
            $groups[] = new SearchGroup(
                $provider->key(),
                $provider->label(),
                $provider->icon(),
                $shownHits,
                count($hits) > $limit,
            );
        }

        return new SearchOutcome($groups, false, $timings, $resultsPageOnly);
    }

    /**
     * Cap each search query with a statement timeout, so one slow provider cannot hold a web
     * worker. A cancelled query fails only its own provider.
     *
     * Inside a transaction a cancelled query would abort the whole transaction, so the
     * timeout is applied only outside one, which is how search requests run.
     *
     * @template T
     * @param \Closure(): T $run Work to run under the timeout.
     * @return T
     */
    private function withStatementTimeout(Closure $run): mixed
    {
        $connection = $this->connection ?? ConnectionManager::get('default');
        if (!$connection instanceof Connection || $connection->inTransaction()) {
            return $run();
        }

        $previous = (string)$connection->execute('SHOW statement_timeout')->fetchColumn(0);
        $connection->execute(sprintf('SET statement_timeout = %d', self::STATEMENT_TIMEOUT_MS));
        try {
            return $run();
        } finally {
            $connection->execute("SELECT set_config('statement_timeout', ?, false)", [$previous]);
        }
    }
}
