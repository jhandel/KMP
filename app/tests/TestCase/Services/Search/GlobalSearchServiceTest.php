<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services\Search;

use App\KMP\TenantContext;
use App\KMP\TenantMetadata;
use App\Model\Entity\Member;
use App\Services\Search\GlobalSearchService;
use App\Services\Search\SearchBudget;
use App\Services\Search\SearchHit;
use App\Services\Search\SearchProviderInterface;
use App\Test\TestCase\BaseTestCase;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Closure;
use RuntimeException;

class GlobalSearchServiceTest extends BaseTestCase
{
    private float $now = 0.0;

    public function testTypedTextIsTrimmedCollapsedAndCapped(): void
    {
        $this->assertSame('ada lovelace', GlobalSearchService::normalizeTerm("  ada \t  lovelace \n"));
        $this->assertNull(GlobalSearchService::normalizeTerm(' a '));
        $this->assertNull(GlobalSearchService::normalizeTerm(null));
        $this->assertNull(GlobalSearchService::normalizeTerm(['ada']));
        $this->assertSame(
            GlobalSearchService::MAX_TERM_LENGTH,
            mb_strlen((string)GlobalSearchService::normalizeTerm(str_repeat('é', 500))),
        );
    }

    public function testGroupsKeepProviderOrderAndLeaveOutEmptyOnes(): void
    {
        $service = new GlobalSearchService([
            $this->provider('first', ['One']),
            $this->provider('empty', []),
            $this->provider('second', ['Two']),
        ]);

        $outcome = $service->search('term', new Member(), 5);

        $this->assertSame(['first', 'second'], array_column($outcome->groups, 'key'));
        $this->assertSame('One', $outcome->groups[0]->hits[0]->title);
        $this->assertFalse($outcome->groups[0]->hasMore);
        $this->assertFalse($outcome->groups[0]->failed);
        $this->assertFalse($outcome->truncated);
        $this->assertSame(['first', 'empty', 'second'], array_keys($outcome->timings));
    }

    public function testAProviderIsAskedForOneExtraResultToDetectMore(): void
    {
        $provider = $this->provider('many', ['A', 'B', 'C', 'D']);
        $service = new GlobalSearchService([$provider]);

        $groups = $service->search('term', new Member(), 3)->groups;

        $this->assertSame(4, $provider->askedLimit);
        $this->assertCount(3, $groups[0]->hits);
        $this->assertTrue($groups[0]->hasMore);
    }

    public function testAFailingProviderIsReportedAndDoesNotStopTheOthers(): void
    {
        $service = new GlobalSearchService([
            $this->provider('broken', [], fails: true),
            $this->provider('working', ['Found']),
        ]);

        $groups = $service->search('term', new Member(), 5)->groups;

        $this->assertSame(['broken', 'working'], array_column($groups, 'key'));
        $this->assertTrue($groups[0]->failed);
        $this->assertSame([], $groups[0]->hits);
        $this->assertSame('Found', $groups[1]->hits[0]->title);
    }

    public function testAProviderTheViewerCannotUseIsNotSearched(): void
    {
        $hidden = $this->provider('hidden', ['Secret'], available: false);
        $service = new GlobalSearchService([$hidden, $this->provider('open', ['Visible'])]);

        $outcome = $service->search('term', new Member(), 5);

        $this->assertSame(['open'], array_column($outcome->groups, 'key'));
        $this->assertNull($hidden->askedLimit);
        $this->assertArrayNotHasKey('hidden', $outcome->timings);
    }

    public function testAModuleProviderIsSkippedWhileItsModuleIsOff(): void
    {
        $provider = $this->provider('reports', ['Quarterly report'], 'Reports');
        $service = new GlobalSearchService([$provider]);

        $off = TenantContext::with(
            $this->tenant(['modules' => ['reports' => false]]),
            fn(): array => $service->search('term', new Member(), 5)->groups,
        );
        $this->assertSame([], $off);
        $this->assertNull($provider->askedLimit, 'A switched-off module must not be searched at all.');

        $on = TenantContext::with(
            $this->tenant(['modules' => ['reports' => true]]),
            fn(): array => $service->search('term', new Member(), 5)->groups,
        );
        $this->assertSame(['reports'], array_column($on, 'key'));
    }

    public function testSearchCanBeNarrowedToOneProvider(): void
    {
        $service = new GlobalSearchService([
            $this->provider('first', ['One']),
            $this->provider('second', ['Two']),
        ]);

        $this->assertTrue($service->hasProvider('second'));
        $this->assertFalse($service->hasProvider('third'));
        $this->assertSame(
            ['second'],
            array_column($service->search('term', new Member(), 5, 'second')->groups, 'key'),
        );
    }

    public function testTheResultBudgetSkipsLaterProvidersAndSaysSo(): void
    {
        $last = $this->provider('third', ['E']);
        $service = new GlobalSearchService([
            $this->provider('first', ['A', 'B']),
            $this->provider('second', ['C', 'D']),
            $last,
        ]);

        $outcome = $service->search('term', new Member(), 5, budget: new SearchBudget(4, 1000.0));

        $this->assertSame(['first', 'second'], array_column($outcome->groups, 'key'));
        $this->assertTrue($outcome->truncated);
        $this->assertNull($last->askedLimit);
    }

    public function testTheTimeBudgetSkipsLaterProvidersAndSaysSo(): void
    {
        $last = $this->provider('third', ['C']);
        $service = new GlobalSearchService(
            [
                $this->provider('first', ['A'], takes: 60.0),
                $this->provider('second', ['B'], takes: 60.0),
                $last,
            ],
            $this->clock(),
        );

        $outcome = $service->search('term', new Member(), 5, budget: new SearchBudget(20, 100.0));

        $this->assertSame(['first', 'second'], array_column($outcome->groups, 'key'));
        $this->assertTrue($outcome->truncated);
        $this->assertNull($last->askedLimit);
        $this->assertEqualsWithDelta(120.0, $outcome->elapsedMilliseconds(), 0.001);
    }

    public function testProvidersTheViewerCannotUseDoNotCountAsSkipped(): void
    {
        $service = new GlobalSearchService([
            $this->provider('first', ['A', 'B']),
            $this->provider('admin-only', ['Setup'], available: false),
        ]);

        $outcome = $service->search('term', new Member(), 5, budget: new SearchBudget(2, 1000.0));

        $this->assertFalse($outcome->truncated, 'Nothing the viewer could see was skipped.');
    }

    public function testTheFullResultsPageRunsEveryProvider(): void
    {
        $service = new GlobalSearchService(
            [$this->provider('first', ['A'], takes: 500.0), $this->provider('second', ['B'])],
            $this->clock(),
        );

        $outcome = $service->search('term', new Member(), 25);

        $this->assertSame(['first', 'second'], array_column($outcome->groups, 'key'));
        $this->assertFalse($outcome->truncated);
    }

    public function testTheSearchBoxLeavesResultsPageKindsOutAndNamesThem(): void
    {
        $service = new GlobalSearchService([
            $this->provider('upcoming', ['Next practice']),
            $this->provider('past', ['Last coronation'], suggests: false),
            $this->provider('hidden', ['Setup'], available: false, suggests: false),
        ]);

        $box = $service->search('term', new Member(), 5, suggestions: true);
        $page = $service->search('term', new Member(), 25);

        $this->assertSame(['upcoming'], array_column($box->groups, 'key'));
        $this->assertSame(['Past'], $box->resultsPageOnly, 'Only kinds the viewer could use are named.');
        $this->assertFalse($box->truncated);
        $this->assertSame(['upcoming', 'past'], array_column($page->groups, 'key'));
        $this->assertSame([], $page->resultsPageOnly);
    }

    public function testAKindLeftToTheResultsPageRunsInTheBoxWhenPicked(): void
    {
        $service = new GlobalSearchService([
            $this->provider('upcoming', ['Next practice']),
            $this->provider('past', ['Last coronation'], suggests: false),
        ]);

        $outcome = $service->search('term', new Member(), 5, 'past', suggestions: true);

        $this->assertSame(['past'], array_column($outcome->groups, 'key'));
        $this->assertSame([], $outcome->resultsPageOnly);
    }

    public function testKindsListsWhatTheViewerMaySearchInOrder(): void
    {
        $service = new GlobalSearchService([
            $this->provider('first', []),
            $this->provider('admin-only', [], available: false),
            $this->provider('past', [], suggests: false),
        ]);

        $this->assertSame(
            [['key' => 'first', 'label' => 'First'], ['key' => 'past', 'label' => 'Past']],
            $service->kinds(new Member()),
        );
        $this->assertSame('First', $service->label('first'));
        $this->assertNull($service->label('missing'));
    }

    public function testQueriesRunUnderAStatementTimeoutThatIsRestoredAfterwards(): void
    {
        $connection = $this->separateConnection();
        $before = $this->statementTimeout($connection);
        $seen = null;
        $service = new GlobalSearchService(
            [
                $this->provider('watcher', ['A'], onSearch: function () use ($connection, &$seen): void {
                    $seen = $this->statementTimeout($connection);
                }),
                $this->provider('broken', [], fails: true),
            ],
            null,
            $connection,
        );

        $service->search('term', new Member(), 5);

        $this->assertSame(GlobalSearchService::STATEMENT_TIMEOUT_MS . 'ms', $seen);
        $this->assertSame($before, $this->statementTimeout($connection));
        $connection->getDriver()->disconnect();
    }

    public function testNoTimeoutIsSetInsideATransaction(): void
    {
        $connection = ConnectionManager::get('test');
        $this->assertInstanceOf(Connection::class, $connection);
        $this->assertTrue($connection->inTransaction(), 'The test case wraps each test in a transaction.');
        $before = $this->statementTimeout($connection);
        $seen = null;
        $service = new GlobalSearchService(
            [$this->provider('watcher', ['A'], onSearch: function () use ($connection, &$seen): void {
                $seen = $this->statementTimeout($connection);
            })],
            null,
            $connection,
        );

        $service->search('term', new Member(), 5);

        $this->assertSame($before, $seen);
    }

    public function testTheBuiltInProvidersHaveDistinctKeys(): void
    {
        $keys = array_map(
            fn(SearchProviderInterface $provider): string => $provider->key(),
            GlobalSearchService::providers(),
        );

        $this->assertSame(array_values(array_unique($keys)), $keys);
        foreach (['members', 'officers', 'recommendations', 'submitted-reports', 'roles'] as $key) {
            $this->assertContains($key, $keys);
        }
    }

    /**
     * @param list<string> $titles Titles the provider returns.
     * @param float $takes Milliseconds the provider advances the test clock by.
     * @param (\Closure(): void)|null $onSearch Called while the provider searches.
     */
    private function provider(
        string $key,
        array $titles,
        ?string $module = null,
        bool $fails = false,
        bool $available = true,
        float $takes = 0.0,
        ?Closure $onSearch = null,
        bool $suggests = true,
    ): SearchProviderInterface {
        $advance = function () use ($takes): void {
            $this->now += $takes;
        };

        return new class ($key, $titles, $module, $fails, $available, $advance, $onSearch, $suggests) implements
            SearchProviderInterface
        {
            public ?int $askedLimit = null;

            /**
             * @param list<string> $titles
             */
            public function __construct(
                private string $key,
                private array $titles,
                private ?string $module,
                private bool $fails,
                private bool $available,
                private Closure $advance,
                private ?Closure $onSearch,
                private bool $suggests,
            ) {
            }

            public function key(): string
            {
                return $this->key;
            }

            public function label(): string
            {
                return ucfirst($this->key);
            }

            public function icon(): string
            {
                return 'search';
            }

            public function module(): ?string
            {
                return $this->module;
            }

            public function isAvailableTo(Member $viewer): bool
            {
                return $this->available;
            }

            public function inSuggestions(): bool
            {
                return $this->suggests;
            }

            public function search(string $term, Member $viewer, int $limit): array
            {
                $this->askedLimit = $limit;
                ($this->advance)();
                if ($this->onSearch !== null) {
                    ($this->onSearch)();
                }
                if ($this->fails) {
                    throw new RuntimeException('private search text must not be logged');
                }

                return array_map(fn(string $title): SearchHit => new SearchHit($title), $this->titles);
            }
        };
    }

    /**
     * @return \Closure(): float
     */
    private function clock(): Closure
    {
        return fn(): float => $this->now;
    }

    private function separateConnection(): Connection
    {
        $config = ConnectionManager::getConfig('test');
        unset($config['className']);

        return new Connection(['name' => 'search-timeout-test'] + $config);
    }

    private function statementTimeout(Connection $connection): string
    {
        return (string)$connection->execute('SHOW statement_timeout')->fetchColumn(0);
    }

    /**
     * @param array<string, mixed> $config Platform configuration of the tenant.
     */
    private function tenant(array $config): TenantMetadata
    {
        return new TenantMetadata(
            'tenant-search',
            'search',
            'Search Test',
            'active',
            'db.example.test',
            'tenant_search',
            'tenant_search_role',
            null,
            $config,
        );
    }
}
