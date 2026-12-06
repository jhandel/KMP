<?php
declare(strict_types=1);

namespace Officers\Test\TestCase\Policy;

use App\Model\Entity\Member;
use App\Model\Entity\Warrant;
use App\Services\AuthorizationService;
use App\Test\TestCase\BaseTestCase;
use Authorization\Policy\OrmResolver;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use Officers\Model\Entity\Officer;
use Officers\Policy\OfficerPolicy;

/**
 * Who may appoint, release and promote an office's Emergency Replacement (ER).
 */
class EmergencyReplacementPolicyTest extends BaseTestCase
{
    /** Kingdom Chronicler: one per branch, requires a warrant. */
    private const OFFICE_ID = 6;

    private OfficerPolicy $policy;

    /**
     * The office allows an ER and starts empty at the kingdom.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = new OfficerPolicy();
        $this->setOfficeAllowsEr(true);
        TableRegistry::getTableLocator()->get('Officers.Officers')->deleteAll([
            'office_id' => self::OFFICE_ID,
            'branch_id' => self::KINGDOM_BRANCH_ID,
        ]);
    }

    public function testWarrantedPrimaryCanAppointAndReleaseTheirEr(): void
    {
        $primary = $this->createOfficer(self::TEST_MEMBER_BRYCE_ID, false, true);
        $er = $this->createOfficer(self::TEST_MEMBER_AGATHA_ID, true, false);
        $bryce = $this->loadMember(self::TEST_MEMBER_BRYCE_ID);

        $this->assertTrue($this->policy->canAppointEmergencyReplacement($bryce, $primary));
        $this->assertTrue($this->policy->canRelease($bryce, $er));
        $this->assertFalse($this->policy->canPromoteEmergencyReplacement($bryce, $er));
    }

    public function testPrimaryWithoutACurrentWarrantCannotAppoint(): void
    {
        $primary = $this->createOfficer(self::TEST_MEMBER_BRYCE_ID, false, false);

        $this->assertFalse(
            $this->policy->canAppointEmergencyReplacement($this->loadMember(self::TEST_MEMBER_BRYCE_ID), $primary),
        );
    }

    public function testNobodyCanAppointWhenTheOfficeDoesNotAllowAnEr(): void
    {
        $primary = $this->createOfficer(self::TEST_MEMBER_BRYCE_ID, false, true);
        $this->setOfficeAllowsEr(false);
        $primary = TableRegistry::getTableLocator()->get('Officers.Officers')->get($primary->id);

        $this->assertFalse(
            $this->policy->canAppointEmergencyReplacement($this->loadMember(self::TEST_MEMBER_BRYCE_ID), $primary),
        );
    }

    public function testAnErRowCannotBeUsedToAppointAnotherEr(): void
    {
        $er = $this->createOfficer(self::TEST_MEMBER_AGATHA_ID, true, true);

        $this->assertFalse(
            $this->policy->canAppointEmergencyReplacement($this->loadMember(self::TEST_MEMBER_AGATHA_ID), $er),
        );
    }

    public function testMemberWithNoOfficeOrPermissionCannotAppointReleaseOrPromote(): void
    {
        $primary = $this->createOfficer(self::TEST_MEMBER_BRYCE_ID, false, true);
        $er = $this->createOfficer(self::TEST_MEMBER_AGATHA_ID, true, false);
        $devon = $this->loadMember(self::TEST_MEMBER_DEVON_ID);

        $this->assertFalse($this->policy->canAppointEmergencyReplacement($devon, $primary));
        $this->assertFalse($this->policy->canRelease($devon, $er));
        $this->assertFalse($this->policy->canPromoteEmergencyReplacement($devon, $er));
    }

    public function testPromoteNeedsAnErRow(): void
    {
        $primary = $this->createOfficer(self::TEST_MEMBER_BRYCE_ID, false, true);

        $this->assertFalse(
            $this->policy->canPromoteEmergencyReplacement($this->loadMember(self::ADMIN_MEMBER_ID), $primary),
        );
    }

    public function testAnErReachesTheSameOfficesAsThePrimary(): void
    {
        // Bryce is the seeded Local Seneschal of Stargate; the same row held as ER must reach the same offices.
        $officers = TableRegistry::getTableLocator()->get('Officers.Officers');
        $offices = TableRegistry::getTableLocator()->get('Officers.Offices');
        $row = $officers->find('current')
            ->where(['member_id' => self::TEST_MEMBER_BRYCE_ID, 'branch_id' => self::TEST_BRANCH_STARGATE_ID])
            ->firstOrFail();
        $asPrimary = $offices->officesMemberCanWork(
            $this->loadMember(self::TEST_MEMBER_BRYCE_ID),
            self::TEST_BRANCH_STARGATE_ID,
        );
        $this->assertNotEmpty($asPrimary);

        $officers->updateAll(['is_emergency_replacement' => true], ['id' => $row->id]);
        $bryce = $this->loadMember(self::TEST_MEMBER_BRYCE_ID);
        $asEr = $offices->officesMemberCanWork($bryce, self::TEST_BRANCH_STARGATE_ID);

        $this->assertEqualsCanonicalizing($asPrimary, $asEr);
        $this->assertSame(
            $this->policy->canAssign($this->loadMember(self::TEST_MEMBER_BRYCE_ID), $row),
            $this->policy->canAssign($bryce, $officers->get($row->id)),
        );
    }

    /**
     * A member with their permissions loaded and an authorization service for `checkCan()`.
     */
    private function loadMember(int $id): Member
    {
        $member = TableRegistry::getTableLocator()->get('Members')->get($id);
        $member->setAuthorization(new AuthorizationService(new OrmResolver()));
        $member->getPermissions();

        return $member;
    }

    /**
     * Turn ER on or off for the office under test.
     */
    private function setOfficeAllowsEr(bool $allows): void
    {
        $offices = TableRegistry::getTableLocator()->get('Officers.Offices');
        $office = $offices->get(self::OFFICE_ID);
        $office->allows_emergency_replacement = $allows;
        $offices->saveOrFail($office);
    }

    /**
     * Save a current officer at the kingdom, optionally with a current warrant.
     */
    private function createOfficer(int $memberId, bool $isEmergencyReplacement, bool $withWarrant): Officer
    {
        $officers = TableRegistry::getTableLocator()->get('Officers.Officers');
        $startOn = DateTime::now()->subMonths(1);
        $expiresOn = DateTime::now()->addMonths(11);
        $officer = $officers->newEntity([
            'member_id' => $memberId,
            'office_id' => self::OFFICE_ID,
            'branch_id' => self::KINGDOM_BRANCH_ID,
            'status' => Officer::CURRENT_STATUS,
            'start_on' => $startOn,
            'expires_on' => $expiresOn,
            'approver_id' => self::ADMIN_MEMBER_ID,
            'approval_date' => DateTime::now(),
        ]);
        $officer->is_emergency_replacement = $isEmergencyReplacement;
        $officers->saveOrFail($officer);

        if ($withWarrant) {
            $rosters = TableRegistry::getTableLocator()->get('WarrantRosters');
            $roster = $rosters->newEntity([
                'name' => 'ER policy roster ' . uniqid(),
                'approvals_required' => 1,
                'approval_count' => 1,
                'status' => Warrant::CURRENT_STATUS,
                'created_by' => self::ADMIN_MEMBER_ID,
            ], ['accessibleFields' => ['*' => true]]);
            $rosters->saveOrFail($roster);
            $warrants = TableRegistry::getTableLocator()->get('Warrants');
            $warrants->saveOrFail($warrants->newEntity([
                'name' => 'ER policy warrant ' . uniqid(),
                'member_id' => $memberId,
                'warrant_roster_id' => $roster->id,
                'entity_type' => 'Officers.Officers',
                'entity_id' => $officer->id,
                'requester_id' => self::ADMIN_MEMBER_ID,
                'start_on' => $startOn,
                'expires_on' => $expiresOn,
                'status' => Warrant::CURRENT_STATUS,
            ], ['accessibleFields' => ['*' => true]]));
        }

        return $officers->get($officer->id, contain: ['Offices']);
    }
}
