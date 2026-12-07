<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services\Search;

use App\Model\Entity\Member;
use App\Policy\ControllerResolver;
use App\Services\AuthorizationService as KmpAuthorizationService;
use App\Services\IconCatalog;
use App\Services\ModuleAvailability;
use App\Services\Search\GlobalSearchService;
use App\Test\TestCase\BaseTestCase;
use Authorization\Policy\OrmResolver;
use Authorization\Policy\ResolverCollection;
use Cake\Database\Driver;
use Cake\Datasource\ConnectionManager;
use Cake\ORM\TableRegistry;
use Closure;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;
use Throwable;

/**
 * Rules every built-in search provider must follow. A new provider is covered as soon as it
 * is added to `GlobalSearchService::providers()`.
 */
class SearchProviderContractTest extends BaseTestCase
{
    /**
     * The only kinds a member with no roles may search: records their own pages already show
     * to every signed-in member. Adding a key here is a security decision.
     */
    private const OPEN_TO_EVERY_MEMBER = [
        'officers',
        'gatherings',
        'past-gatherings',
        'branches',
        'my-recommendations',
        'submitted-reports',
        'pages',
    ];

    /** Members whose grants are limited to some branches. */
    private const BRANCH_SCOPED_MEMBERS = [
        self::TEST_MEMBER_BRYCE_ID,
        self::TEST_MEMBER_DEVON_ID,
        self::TEST_MEMBER_EIRIK_ID,
    ];

    public function testEachProviderNamesAKnownIconAndItsOwnModule(): void
    {
        foreach (GlobalSearchService::providers() as $provider) {
            $key = $provider->key();
            $this->assertMatchesRegularExpression('/^[a-z]+(-[a-z]+)*$/', $key);
            $this->assertSame($provider->icon(), IconCatalog::canonical($provider->icon()), $key);

            $namespace = explode('\\', $provider::class)[0];
            if ($namespace === 'App') {
                $this->assertNull($provider->module(), $key . ' is core, so it has no module.');
            } else {
                $this->assertSame($namespace, $provider->module(), $key . ' must name the module it lives in.');
                $this->assertContains($provider->module(), ModuleAvailability::MODULES, $key);
            }
        }
    }

    public function testAMemberWithNoRolesCanUseOnlyTheOpenKinds(): void
    {
        $viewer = $this->member(self::TEST_MEMBER_AGATHA_ID);

        $available = [];
        foreach (GlobalSearchService::providers() as $provider) {
            if ($provider->isAvailableTo($viewer)) {
                $available[] = $provider->key();
            }
        }

        sort($available);
        $expected = self::OPEN_TO_EVERY_MEMBER;
        sort($expected);
        $this->assertSame($expected, $available);
    }

    public function testBranchScopedGrantsNeverBreakAProvider(): void
    {
        foreach (self::BRANCH_SCOPED_MEMBERS as $memberId) {
            $viewer = $this->member($memberId);
            foreach (GlobalSearchService::providers() as $provider) {
                if (!$provider->isAvailableTo($viewer)) {
                    continue;
                }
                try {
                    $provider->search('de', $viewer, 6);
                } catch (Throwable $exception) {
                    $this->fail(sprintf(
                        '%s failed for member %d: %s',
                        $provider->key(),
                        $memberId,
                        $exception->getMessage(),
                    ));
                }
            }
        }
        $this->addToAssertionCount(1);
    }

    public function testAProviderTheViewerCannotUseRunsNoQuery(): void
    {
        $viewer = $this->member(self::TEST_MEMBER_AGATHA_ID);
        foreach (GlobalSearchService::providers() as $provider) {
            if ($provider->isAvailableTo($viewer)) {
                continue;
            }
            $queries = $this->queriesDuring(fn() => $provider->search('de', $viewer, 6));
            $this->assertSame([], $queries, $provider->key() . ' queried for a viewer who cannot use it.');
        }
    }

    /**
     * A provider's own work is one query. Measured as a super user, whose policy checks are
     * answered in memory, so any extra query is the provider's (for example, loading an
     * association per result). Policies that query for ordinary members are listed in
     * `app/docs/global-search.md`.
     */
    public function testEachProviderSearchesWithOneQuery(): void
    {
        $viewer = $this->member(self::ADMIN_MEMBER_ID);
        foreach (GlobalSearchService::providers() as $provider) {
            $this->assertTrue($provider->isAvailableTo($viewer), $provider->key());
            // The first search may describe tables and run once-a-day status upkeep.
            $provider->search('de', $viewer, 6);

            $queries = $this->queriesDuring(fn() => $provider->search('de', $viewer, 6));

            $this->assertLessThanOrEqual(
                1,
                count($queries),
                sprintf("%s ran %d queries:\n%s", $provider->key(), count($queries), implode("\n", $queries)),
            );
        }
    }

    public function testMemberSearchDoesNotQueryPerMatchingMember(): void
    {
        $viewer = $this->member(self::TEST_MEMBER_EIRIK_ID);
        $provider = GlobalSearchService::providers()[0];
        $this->assertSame('members', $provider->key());
        $provider->search('demoer', $viewer, 6);

        $queries = $this->queriesDuring(fn() => $provider->search('demoer', $viewer, 6));

        $this->assertCount(1, $queries, implode("\n", $queries));
    }

    public function testEveryResultHasATitle(): void
    {
        $viewer = $this->member(self::ADMIN_MEMBER_ID);
        foreach (GlobalSearchService::providers() as $provider) {
            foreach ($provider->search('de', $viewer, 6) as $hit) {
                $this->assertNotSame('', $hit->title, $provider->key() . ' returned a result with no title.');
            }
        }
    }

    private function member(int $id): Member
    {
        $member = TableRegistry::getTableLocator()->get('Members')->get($id);
        assert($member instanceof Member);
        // The same resolvers the application uses for a signed-in request.
        $member->setAuthorization(new KmpAuthorizationService(
            new ResolverCollection([new OrmResolver(), new ControllerResolver()]),
        ));

        return $member;
    }

    /**
     * SQL statements run while `$work` runs.
     *
     * @param \Closure(): mixed $work
     * @return list<string>
     */
    private function queriesDuring(Closure $work): array
    {
        $driver = ConnectionManager::get('test')->getDriver();
        assert($driver instanceof Driver);
        $previousLogger = $driver->getLogger();
        $wasLogging = $driver->log('');
        $collector = new class extends AbstractLogger {
            /**
             * @var list<string>
             */
            public array $queries = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                if ((string)$message !== '') {
                    $this->queries[] = (string)$message;
                }
            }
        };

        $driver->setLogger($collector);
        $driver->enableQueryLogging();
        try {
            $work();
        } finally {
            if ($previousLogger instanceof LoggerInterface) {
                $driver->setLogger($previousLogger);
            }
            if (!$wasLogging) {
                $driver->disableQueryLogging();
            }
        }

        return $collector->queries;
    }
}
