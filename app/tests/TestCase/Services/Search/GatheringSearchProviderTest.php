<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services\Search;

use App\Model\Entity\Gathering;
use App\Model\Entity\Member;
use App\Policy\ControllerResolver;
use App\Services\AuthorizationService as KmpAuthorizationService;
use App\Services\Search\GatheringSearchProvider;
use App\Test\TestCase\BaseTestCase;
use Authorization\Policy\OrmResolver;
use Authorization\Policy\ResolverCollection;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;

/**
 * Gathering results put the next matching gathering first, not the closest text match.
 */
class GatheringSearchProviderTest extends BaseTestCase
{
    public function testUpcomingGatheringsComeSoonestFirstWithEachSeriesOnce(): void
    {
        $this->gathering('Quokka Coronation', -30);
        $laterPractice = $this->gathering('Quokka Practice', 16);
        $nextPractice = $this->gathering('Quokka Practice', 2);
        $secondPractice = $this->gathering('Quokka Practice', 9);
        $tournament = $this->gathering('Quokka Crown Tournament', 40);
        $cancelledRevel = $this->gathering('Quokka Revel', 5, cancelled: true);
        $war = $this->gathering('Quokka War', -1, lastsDays: 3);

        $this->assertSame(
            [
                $war, // Under way.
                $nextPractice,
                $tournament, // Ahead of the practice's later weeks.
                $cancelledRevel,
                $secondPractice,
                $laterPractice,
            ],
            $this->resultIds('Quokka'),
        );
    }

    public function testPastGatheringsAreTheirOwnKindMostRecentFirstAndOnlyOnTheResultsPage(): void
    {
        $oldCoronation = $this->gathering('Quokka Coronation', -400);
        $lastCoronation = $this->gathering('Quokka Coronation', -30);
        $this->gathering('Quokka Practice', 2);
        $past = new GatheringSearchProvider(past: true);

        $this->assertSame([$lastCoronation, $oldCoronation], $this->resultIds('Quokka', $past));
        $this->assertSame('past-gatherings', $past->key());
        $this->assertFalse($past->inSuggestions());
        $this->assertTrue((new GatheringSearchProvider())->inSuggestions());
    }

    public function testTheSameNameInAnotherBranchIsItsOwnSeries(): void
    {
        $stargate = $this->gathering('Quokka Practice', 3);
        $stargateLater = $this->gathering('Quokka Practice', 10);
        $kingdom = $this->gathering('Quokka Practice', 6, branchId: self::KINGDOM_BRANCH_ID);

        $this->assertSame([$stargate, $kingdom, $stargateLater], $this->resultIds('Quokka'));
    }

    public function testEveryWordMustMatchInAnyOrderAndTheHostBranchCounts(): void
    {
        $stargatePractice = $this->gathering('Quokka Practice', 3);
        $this->gathering('Quokka Practice', 4, branchId: self::KINGDOM_BRANCH_ID);
        $this->gathering('Quokka Revel', 5);

        $this->assertSame([$stargatePractice], $this->resultIds('Stargate Quokka Practice'));
        $this->assertSame([$stargatePractice], $this->resultIds('practice  STARGATE quokka'));
        $this->assertSame([], $this->resultIds('Stargate Quokka Zeppelin'));
        $this->assertSame([$stargatePractice], $this->resultIds('"Quokka practice" at the Barony of Stargate!'));
    }

    /**
     * @return list<string> Public ids of the results, in order.
     */
    private function resultIds(string $term, ?GatheringSearchProvider $provider = null): array
    {
        $hits = ($provider ?? new GatheringSearchProvider())->search($term, $this->admin(), 25);

        return array_map(static fn($hit): string => (string)$hit->url[0], $hits);
    }

    private function gathering(
        string $name,
        int $startsInDays,
        int $lastsDays = 0,
        bool $cancelled = false,
        int $branchId = self::TEST_BRANCH_STARGATE_ID,
    ): string {
        $gatherings = TableRegistry::getTableLocator()->get('Gatherings');
        $template = $gatherings->find()->select(['gathering_type_id'])->firstOrFail();
        $start = DateTime::now()->addDays($startsInDays)->setTime(18, 0);
        $gathering = $gatherings->newEntity([
            'name' => $name,
            'branch_id' => $branchId,
            'gathering_type_id' => $template->gathering_type_id,
            'start_date' => $start,
            'end_date' => $start->addDays($lastsDays)->addHours(3),
            'timezone' => 'America/Chicago',
            'created_by' => self::ADMIN_MEMBER_ID,
        ], ['accessibleFields' => ['*' => true]]);
        if ($cancelled) {
            $gathering->set('cancelled_at', DateTime::now());
        }
        $gathering = $gatherings->saveOrFail($gathering, ['checkRules' => false]);
        assert($gathering instanceof Gathering);

        return (string)$gathering->public_id;
    }

    private function admin(): Member
    {
        $member = TableRegistry::getTableLocator()->get('Members')->get(self::ADMIN_MEMBER_ID);
        assert($member instanceof Member);
        $member->setAuthorization(new KmpAuthorizationService(
            new ResolverCollection([new OrmResolver(), new ControllerResolver()]),
        ));

        return $member;
    }
}
