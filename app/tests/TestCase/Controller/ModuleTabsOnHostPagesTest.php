<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Model\Entity\Branch;
use App\Model\Entity\Gathering;
use App\Model\Entity\GatheringActivity;
use App\Model\Entity\Member;
use App\Model\Entity\Permission;
use App\Services\ModuleTabs;
use App\Test\TestCase\Support\HttpIntegrationTestCase;

/**
 * Each core page declares the module content it shows and hands over the record it loaded.
 */
class ModuleTabsOnHostPagesTest extends HttpIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->authenticateAsSuperUser();
    }

    public function testAnotherMembersPageShowsEveryMemberTabInOrder(): void
    {
        $this->get('/members/view/' . self::TEST_MEMBER_AGATHA_ID);

        $this->assertResponseOk();
        $this->assertSame(
            ['member-authorizations', 'member-officers', 'member-submitted-recs', 'recs-for-member'],
            $this->tabIds(),
        );
        $this->assertHostRecord(Member::class, self::TEST_MEMBER_AGATHA_ID);
        foreach ($this->tabIds() as $tabId) {
            $this->assertResponseContains('id="nav-' . $tabId . '-tab"');
            $this->assertResponseContains('id="nav-' . $tabId . '"');
        }
    }

    public function testOwnPageHidesRecommendationsWrittenAboutTheMember(): void
    {
        $this->get('/members/view/' . self::ADMIN_MEMBER_ID);

        $this->assertResponseOk();
        $this->assertSame(['member-authorizations', 'member-officers', 'member-submitted-recs'], $this->tabIds());
    }

    public function testBranchPageShowsOfficersOnlyWhenTheBranchCanHaveThem(): void
    {
        $branches = $this->getTableLocator()->get('Branches');
        $branch = $branches->get(self::TEST_BRANCH_LOCAL_ID);
        $branch->can_have_officers = true;
        $branches->saveOrFail($branch);

        $this->get('/branches/view/' . $branch->public_id);
        $this->assertResponseOk();
        $this->assertSame(['branch-officers'], $this->tabIds());
        $this->assertHostRecord(Branch::class, self::TEST_BRANCH_LOCAL_ID);

        $branch->can_have_officers = false;
        $branches->saveOrFail($branch);

        $this->get('/branches/view/' . $branch->public_id);
        $this->assertResponseOk();
        $this->assertSame([], $this->tabIds());
    }

    public function testPermissionPageShowsItsActivities(): void
    {
        $this->get('/permissions/view/' . self::SUPER_USER_PERMISSION_ID);

        $this->assertResponseOk();
        $this->assertSame(['permission-activities'], $this->tabIds());
        $this->assertHostRecord(Permission::class, self::SUPER_USER_PERMISSION_ID);
    }

    public function testGatheringPageShowsBestowalsThenWaivers(): void
    {
        $gathering = $this->getTableLocator()->get('Gatherings')->find()->orderBy(['id' => 'ASC'])->firstOrFail();

        $this->get('/gatherings/view/' . $gathering->public_id);

        $this->assertResponseOk();
        $this->assertSame(['gathering-bestowals', 'gathering-waivers'], $this->tabIds());
        $this->assertHostRecord(Gathering::class, (int)$gathering->id);
    }

    public function testGatheringActivityPageShowsWaiversThenAwards(): void
    {
        $activity = $this->getTableLocator()->get('GatheringActivities')->find()->orderBy(['id' => 'ASC'])->firstOrFail();

        $this->get('/gathering-activities/view/' . $activity->id);

        $this->assertResponseOk();
        $this->assertSame(['gathering-activity-waivers', 'activity-awards'], $this->tabIds());
        $this->assertHostRecord(GatheringActivity::class, (int)$activity->id);
    }

    public function testMemberCardJsonIncludesAuthorizationDetails(): void
    {
        $this->get('/members/view-card-json/' . self::TEST_MEMBER_AGATHA_ID);

        $this->assertResponseOk();
        $cells = (array)$this->viewVariable('pluginViewCells');
        $this->assertSame(['memberAuthorizations'], array_column($cells[ModuleTabs::TYPE_JSON] ?? [], 'id'));
        $this->assertResponseContains('"memberAuthorizations"');
    }

    public function testMobileLayoutGetsTheMenuInOrder(): void
    {
        $this->get('/gatherings/mobile-calendar');

        $this->assertResponseOk();
        $menu = (array)$this->viewVariable('pluginViewCells')[ModuleTabs::TYPE_MOBILE_MENU];
        $labels = array_column($menu, 'label');
        $orders = array_column($menu, 'order');
        $this->assertSame(['Request Auths', 'Submit Waiver', 'Calendar', 'My RSVPs'], array_values(array_intersect(
            $labels,
            ['Request Auths', 'Submit Waiver', 'Calendar', 'My RSVPs'],
        )));
        $sorted = $orders;
        sort($sorted);
        $this->assertSame($sorted, $orders);
    }

    public function testPagesThatDeclareNothingGetNoTabsAndNoMenu(): void
    {
        $this->get('/roles');

        $this->assertResponseOk();
        $this->assertSame([], $this->viewVariable('pluginViewCells'));
    }

    /**
     * @return list<string> Tab ids in display order for the page just requested.
     */
    private function tabIds(): array
    {
        $cells = (array)$this->viewVariable('pluginViewCells');

        return array_values(array_column($cells[ModuleTabs::TYPE_TAB] ?? [], 'id'));
    }

    /**
     * Every tab must carry the record the controller loaded, so cells do not reload it.
     *
     * @param class-string $class Expected entity class.
     */
    private function assertHostRecord(string $class, int $id): void
    {
        $cells = (array)$this->viewVariable('pluginViewCells');
        foreach ($cells[ModuleTabs::TYPE_TAB] ?? [] as $cell) {
            $this->assertInstanceOf($class, $cell['entity'], $cell['id']);
            $this->assertSame($id, (int)$cell['entity']->id, $cell['id']);
        }
    }
}
