<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\KMP\KmpIdentityInterface;
use App\Model\Entity\Gathering;
use App\Model\Entity\Permission;
use App\Policy\GatheringActivityPolicy;
use App\Services\GatheringStaffService;
use App\Test\TestCase\Support\HttpIntegrationTestCase;

/**
 * Who runs each activity at a gathering (its sponsoring branch) and which staff are responsible for which
 * activities and scheduled entries: the pages, the Gatherings view, and the sponsor permission.
 */
class GatheringResponsibilitiesTest extends HttpIntegrationTestCase
{
    private const ELFSEA = 29;

    private const STEEL_COMBAT = 4;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->authenticateAsSuperUser();
    }

    public function testTheSponsorPageNamesAndClearsTheBranchThatRunsAnActivity(): void
    {
        $gathering = $this->gathering();
        $linkId = $this->link($gathering, self::STEEL_COMBAT);
        $url = '/gatherings/activity-sponsor/' . $gathering->id . '/' . self::STEEL_COMBAT;

        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseContains('The host branch (Barony of Elfsea)');
        $this->assertResponseContains('name="sponsoring_branch_id"');

        $this->post($url, ['sponsoring_branch_id' => (string)self::TEST_BRANCH_STARGATE_ID]);
        $this->assertRedirectContains('/gatherings/view/' . $gathering->public_id);
        $this->assertSame(self::TEST_BRANCH_STARGATE_ID, $this->sponsorOf($linkId));

        $this->get('/gatherings/view/' . $gathering->public_id);
        $this->assertResponseOk();
        $this->assertResponseContains('Run by');
        $this->assertResponseContains('Barony of Stargate');

        $this->post($url, ['sponsoring_branch_id' => '']);
        $this->assertRedirectContains('/gatherings/view/' . $gathering->public_id);
        $this->assertNull($this->sponsorOf($linkId));
    }

    public function testTheSponsorPageRefusesAnUnknownBranchAndAnActivityNotAtTheGathering(): void
    {
        $gathering = $this->gathering();
        $linkId = $this->link($gathering, self::STEEL_COMBAT);

        $this->post('/gatherings/activity-sponsor/' . $gathering->id . '/' . self::STEEL_COMBAT, [
            'sponsoring_branch_id' => '999999',
        ]);
        $this->assertResponseOk();
        $this->assertResponseContains('You can only name a branch where you can arrange this activity.');
        $this->assertNull($this->sponsorOf($linkId));

        $this->get('/gatherings/activity-sponsor/' . $gathering->id . '/3');
        $this->assertResponseCode(404);
    }

    public function testTheResponsibilitiesPageSavesWhatAStaffEntryIsResponsibleFor(): void
    {
        $gathering = $this->gathering();
        $linkId = $this->link($gathering, self::STEEL_COMBAT);
        $staff = (new GatheringStaffService())->create((int)$gathering->id, [
            'member_id' => self::TEST_MEMBER_DEVON_ID,
            'role' => 'Rapier marshal in charge',
            'is_steward' => false,
        ], self::ADMIN_MEMBER_ID);
        $url = '/gathering-staff/responsibilities/' . $staff->id;

        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseContains('name="activity_link_ids[]"');
        $this->assertResponseContains('Steel Combat');
        $this->assertResponseContains('Responsible for: Devon Regional Armored Demoer');

        $this->post($url, ['activity_link_ids' => [(string)$linkId], 'scheduled_ids' => []]);
        $this->assertRedirectContains('/gatherings/view/' . $gathering->public_id);
        $saved = $this->getTableLocator()->get('GatheringResponsibilities')->find()
            ->where(['gathering_staff_id' => $staff->id])
            ->all()
            ->extract('gatherings_gathering_activity_id')
            ->toList();
        $this->assertSame([$linkId], array_map('intval', $saved));

        $this->get('/gatherings/view/' . $gathering->public_id);
        $this->assertResponseOk();
        $this->assertResponseContains('Responsible for');

        // Removing the activity removes the responsibility with it.
        $this->getTableLocator()->get('GatheringsGatheringActivities')->deleteAll(['id' => $linkId]);
        $this->assertSame(0, $this->getTableLocator()->get('GatheringResponsibilities')->find()
            ->where(['gathering_staff_id' => $staff->id])->count());
    }

    public function testSponsoringNeedsActivityRightsAtTheSponsoringBranch(): void
    {
        $activities = $this->getTableLocator()->get('GatheringActivities');
        $activity = $activities->saveOrFail($activities->newEntity(['name' => 'Sponsor fixture combat']));
        $permissions = $this->getTableLocator()->get('Permissions');
        $permission = $permissions->saveOrFail($permissions->newEntity([
            'name' => 'Sponsor fixture marshal grant',
            'scoping_rule' => Permission::SCOPE_BRANCH_ONLY,
        ]));
        $rules = $this->getTableLocator()->get('GatheringActivityAssignmentPermissions');
        $rules->saveOrFail($rules->newEntity([
            'gathering_activity_id' => $activity->id,
            'permission_id' => $permission->id,
        ]));
        $grant = (object)[
            'id' => $permission->id,
            'scoping_rule' => Permission::SCOPE_BRANCH_ONLY,
            'branch_ids' => [self::ELFSEA, self::TEST_BRANCH_STARGATE_ID],
        ];
        $user = $this->createMock(KmpIdentityInterface::class);
        $user->method('checkCan')->willReturn(false);
        $user->method('getPermissions')->willReturn([$grant]);
        $gathering = new Gathering(['branch_id' => self::ELFSEA], ['guard' => false]);
        $policy = new GatheringActivityPolicy();

        $this->assertTrue($policy->canSponsor($user, $activity, $gathering, null), 'The host needs no more.');
        $this->assertTrue($policy->canSponsor($user, $activity, $gathering, self::ELFSEA));
        $this->assertTrue($policy->canSponsor($user, $activity, $gathering, self::TEST_BRANCH_STARGATE_ID));
        $this->assertFalse($policy->canSponsor($user, $activity, $gathering, self::TEST_BRANCH_LOCAL_ID));
        $this->assertFalse($policy->canSponsor($user, $activity, null, self::ELFSEA));

        $outsider = $this->createMock(KmpIdentityInterface::class);
        $outsider->method('checkCan')->willReturn(false);
        $outsider->method('getPermissions')->willReturn([]);
        $this->assertFalse($policy->canSponsor($outsider, $activity, $gathering, null));
    }

    private function gathering(): Gathering
    {
        $gatherings = $this->getTableLocator()->get('Gatherings');
        /** @var \App\Model\Entity\Gathering $gathering */
        $gathering = $gatherings->saveOrFail($gatherings->newEntity([
            'branch_id' => self::ELFSEA,
            'gathering_type_id' => 1,
            'name' => 'Responsibility Test Gathering',
            'start_date' => '2099-08-10 10:00:00',
            'end_date' => '2099-08-11 16:00:00',
            'timezone' => 'America/Chicago',
            'created_by' => self::ADMIN_MEMBER_ID,
        ]));
        $this->getTableLocator()->get('GatheringsGatheringActivities')->deleteAll(['gathering_id' => $gathering->id]);

        return $gathering;
    }

    private function link(Gathering $gathering, int $activityId): int
    {
        $links = $this->getTableLocator()->get('GatheringsGatheringActivities');

        return (int)$links->saveOrFail($links->newEntity([
            'gathering_id' => $gathering->id,
            'gathering_activity_id' => $activityId,
            'sort_order' => 1,
        ]))->id;
    }

    private function sponsorOf(int $linkId): ?int
    {
        $sponsor = $this->getTableLocator()->get('GatheringsGatheringActivities')->get($linkId)->sponsoring_branch_id;

        return $sponsor === null ? null : (int)$sponsor;
    }
}
