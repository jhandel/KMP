<?php
declare(strict_types=1);

namespace Officers\Test\TestCase\Services;

use App\Services\ActiveWindowManager\ActiveWindowManagerInterface;
use App\Services\ServiceResult;
use App\Services\WarrantManager\WarrantManagerInterface;
use App\Services\WorkflowEngine\TriggerDispatcher;
use App\Test\TestCase\BaseTestCase;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use Officers\Model\Entity\Officer;
use Officers\Services\EmergencyReplacementAccess;
use Officers\Services\OfficerManagerInterface;
use Officers\Services\OfficerWorkflowActions;
use Officers\Services\OfficerWorkflowConditions;
use RuntimeException;

/**
 * Emergency Replacement (ER) behaviour of the officer hire workflow and the officer rules.
 */
class EmergencyReplacementWorkflowTest extends BaseTestCase
{
    /** Kingdom Chronicler: one per branch, requires a warrant. */
    private const OFFICE_ID = 6;

    private OfficerWorkflowActions $actions;
    private OfficerWorkflowConditions $conditions;
    private ActiveWindowManagerInterface $activeWindowManager;
    private TriggerDispatcher $triggerDispatcher;

    /**
     * Mocked collaborators; the office under test allows an ER.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->activeWindowManager = $this->createMock(ActiveWindowManagerInterface::class);
        $this->triggerDispatcher = $this->createMock(TriggerDispatcher::class);
        $this->actions = $this->getMockBuilder(OfficerWorkflowActions::class)
            ->setConstructorArgs([
                $this->activeWindowManager,
                $this->createMock(WarrantManagerInterface::class),
                $this->createMock(OfficerManagerInterface::class),
                $this->triggerDispatcher,
            ])
            ->onlyMethods(['queueMail'])
            ->getMock();
        $this->conditions = new OfficerWorkflowConditions();
        $this->setOfficeAllowsEr(true);
        // Start from an empty office at the kingdom so the seed's holders don't take part.
        TableRegistry::getTableLocator()->get('Officers.Officers')->deleteAll([
            'office_id' => self::OFFICE_ID,
            'branch_id' => self::KINGDOM_BRANCH_ID,
        ]);
    }

    public function testErHireConflictsOnlyWithTheCurrentEr(): void
    {
        $this->createOfficer(self::TEST_MEMBER_AGATHA_ID, false);
        $config = $this->conflictConfig();

        $this->assertTrue($this->conditions->hasConflictingOfficer([], $config));
        $this->assertFalse($this->conditions->hasConflictingOfficer($this->erTrigger(), $config));

        $this->createOfficer(self::TEST_MEMBER_BRYCE_ID, true);
        $this->assertTrue($this->conditions->hasConflictingOfficer($this->erTrigger(), $config));
    }

    public function testErHireEndsTheOldErAndLeavesThePrimaryInOffice(): void
    {
        $primary = $this->createOfficer(self::TEST_MEMBER_AGATHA_ID, false);
        $oldEr = $this->createOfficer(self::TEST_MEMBER_BRYCE_ID, true);
        $this->triggerDispatcher->expects($this->never())->method('dispatch');

        $result = $this->actions->releaseConflictingOfficers(
            $this->erTrigger() + ['triggeredBy' => self::ADMIN_MEMBER_ID],
            $this->conflictConfig(),
        );

        // A current holder's term is cut to end just before the new start, as for any hire.
        $this->assertSame([], $result['releasedOfficerIds']);
        $this->assertSame([$oldEr->id], $result['adjustedOfficerIds']);
        $officers = TableRegistry::getTableLocator()->get('Officers.Officers');
        $this->assertLessThanOrEqual(DateTime::now(), $officers->get($oldEr->id)->expires_on);
        $this->assertEquals($primary->expires_on, $officers->get($primary->id)->expires_on);
    }

    public function testErHireReleasesAnUpcomingErItFullyCovers(): void
    {
        $upcoming = $this->createOfficer(self::TEST_MEMBER_BRYCE_ID, true, Officer::UPCOMING_STATUS);
        $this->triggerDispatcher->expects($this->once())->method('dispatch')
            ->willReturn([new ServiceResult(true)]);

        $result = $this->actions->releaseConflictingOfficers(
            $this->erTrigger() + ['triggeredBy' => self::ADMIN_MEMBER_ID],
            $this->conflictConfig(),
        );

        $this->assertSame([$upcoming->id], $result['releasedOfficerIds']);
    }

    public function testPrimaryHireEndsTheErToo(): void
    {
        $primary = $this->createOfficer(self::TEST_MEMBER_AGATHA_ID, false);
        $er = $this->createOfficer(self::TEST_MEMBER_BRYCE_ID, true);

        $result = $this->actions->releaseConflictingOfficers(
            ['triggeredBy' => self::ADMIN_MEMBER_ID],
            $this->conflictConfig(),
        );

        $this->assertEqualsCanonicalizing([$primary->id, $er->id], $result['adjustedOfficerIds']);
        $officers = TableRegistry::getTableLocator()->get('Officers.Officers');
        $this->assertLessThanOrEqual(DateTime::now(), $officers->get($er->id)->expires_on);
    }

    public function testPrimaryHireStillEndsTheErAfterTheOfficeStopsAllowingOne(): void
    {
        $primary = $this->createOfficer(self::TEST_MEMBER_AGATHA_ID, false);
        $er = $this->createOfficer(self::TEST_MEMBER_BRYCE_ID, true);
        $this->setOfficeAllowsEr(false);

        $result = $this->actions->releaseConflictingOfficers(
            ['triggeredBy' => self::ADMIN_MEMBER_ID],
            $this->conflictConfig(),
        );

        $this->assertEqualsCanonicalizing([$primary->id, $er->id], $result['adjustedOfficerIds']);
        $officers = TableRegistry::getTableLocator()->get('Officers.Officers');
        $ended = $officers->get($er->id);
        $this->assertLessThanOrEqual(DateTime::now(), $ended->expires_on);
        $this->assertTrue($ended->is_emergency_replacement, 'It is still recorded as the ER it was');
    }

    public function testAnExistingErCanBeChangedButNotMadeAfterTheOfficeStopsAllowingOne(): void
    {
        $officers = TableRegistry::getTableLocator()->get('Officers.Officers');
        $er = $this->createOfficer(self::TEST_MEMBER_BRYCE_ID, true);
        $primary = $this->createOfficer(self::TEST_MEMBER_AGATHA_ID, false);
        $this->setOfficeAllowsEr(false);

        // Ending or correcting the ER that exists is not making one.
        $er = $officers->get($er->id);
        $er->expires_on = DateTime::now()->subMinutes(1);
        $er->status = Officer::RELEASED_STATUS;
        $this->assertNotFalse($officers->save($er));

        // Turning another assignment into an ER is, and so is moving an ER to an office that allows none.
        $primary = $officers->get($primary->id);
        $primary->is_emergency_replacement = true;
        $this->assertFalse($officers->save($primary));
        $this->assertArrayHasKey('officeAllowsEmergencyReplacement', $primary->getError('is_emergency_replacement'));

        $this->setOfficeAllowsEr(true);
        $elsewhere = $this->createOfficer(self::TEST_MEMBER_DEVON_ID, true, Officer::UPCOMING_STATUS);
        $closed = TableRegistry::getTableLocator()->get('Officers.Offices')->find()
            ->where(['allows_emergency_replacement' => false, 'id !=' => self::OFFICE_ID])
            ->firstOrFail();
        $elsewhere->office_id = $closed->id;
        $this->assertFalse($officers->save($elsewhere));
        $this->assertArrayHasKey('officeAllowsEmergencyReplacement', $elsewhere->getError('is_emergency_replacement'));
    }

    public function testCreateOfficerRecordFlagsTheEr(): void
    {
        $this->activeWindowManager->method('start')->willReturn(new ServiceResult(true));

        $result = $this->actions->createOfficerRecord(
            $this->erTrigger() + ['triggeredBy' => self::ADMIN_MEMBER_ID],
            $this->hireConfig(),
        );

        $officer = TableRegistry::getTableLocator()->get('Officers.Officers')->get($result['officerId']);
        $this->assertTrue($officer->is_emergency_replacement);
    }

    public function testCreateOfficerRecordRefusesAnErWhenTheOfficeDoesNotAllowOne(): void
    {
        $this->setOfficeAllowsEr(false);
        $this->activeWindowManager->expects($this->never())->method('start');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('This office does not allow an Emergency Replacement');

        $this->actions->createOfficerRecord(
            $this->erTrigger() + ['triggeredBy' => self::ADMIN_MEMBER_ID],
            $this->hireConfig(),
        );
    }

    public function testOfficerRuleRejectsAnErOnAnOfficeThatDoesNotAllowOne(): void
    {
        $this->setOfficeAllowsEr(false);
        $officers = TableRegistry::getTableLocator()->get('Officers.Officers');
        $officer = $officers->newEntity($this->officerData(self::TEST_MEMBER_BRYCE_ID));
        $officer->is_emergency_replacement = true;

        $this->assertFalse($officers->save($officer));
        $this->assertArrayHasKey('officeAllowsEmergencyReplacement', $officer->getError('is_emergency_replacement'));
    }

    public function testOfficeRuleRequiresOnePerBranchForAnEr(): void
    {
        $offices = TableRegistry::getTableLocator()->get('Officers.Offices');
        $office = $offices->get(self::OFFICE_ID);
        $office->only_one_per_branch = false;

        $this->assertFalse($offices->save($office));
        $this->assertNotEmpty($office->getError('allows_emergency_replacement'));
    }

    public function testIsEmergencyReplacementIsNotMassAssignable(): void
    {
        $officer = TableRegistry::getTableLocator()->get('Officers.Officers')
            ->newEntity(['is_emergency_replacement' => true] + $this->officerData(self::TEST_MEMBER_BRYCE_ID));

        $this->assertFalse((bool)$officer->is_emergency_replacement);
    }

    public function testAccessFindsTheErAndIgnoresItAsPrimary(): void
    {
        $er = $this->createOfficer(self::TEST_MEMBER_BRYCE_ID, true);
        $access = new EmergencyReplacementAccess();

        $this->assertSame($er->id, $access->currentEmergencyReplacement(self::OFFICE_ID, self::KINGDOM_BRANCH_ID)?->id);
        $this->assertFalse(
            $access->isWarrantedPrimary(self::TEST_MEMBER_BRYCE_ID, self::OFFICE_ID, self::KINGDOM_BRANCH_ID),
        );
    }

    public function testLabelOfficeName(): void
    {
        $this->assertSame('Seneschal', Officer::labelOfficeName('Seneschal', false));
        $this->assertSame('Seneschal (ER)', Officer::labelOfficeName('Seneschal', true));
        $this->assertSame('Seneschal (Emergency Replacement)', Officer::labelOfficeName('Seneschal', true, true));
    }

    /**
     * Trigger data of an ER hire.
     *
     * @return array<string, mixed>
     */
    private function erTrigger(): array
    {
        return ['trigger' => ['isEmergencyReplacement' => true]];
    }

    /**
     * Conflict lookup config for a hire starting now.
     *
     * @return array<string, mixed>
     */
    private function conflictConfig(): array
    {
        return [
            'officeId' => self::OFFICE_ID,
            'branchId' => self::KINGDOM_BRANCH_ID,
            'newOfficerStartDate' => DateTime::now()->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * CreateOfficerRecord config for a warrantable member.
     *
     * @return array<string, mixed>
     */
    private function hireConfig(): array
    {
        return [
            'memberId' => self::ADMIN_MEMBER_ID,
            'officeId' => self::OFFICE_ID,
            'branchId' => self::KINGDOM_BRANCH_ID,
            'startOn' => DateTime::now()->format('Y-m-d H:i:s'),
            'expiresOn' => DateTime::now()->addMonths(6)->format('Y-m-d H:i:s'),
            'emailAddress' => 'er@example.test',
            'deputyDescription' => '',
        ];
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
     * An assignment to the office at the kingdom: current, or upcoming next month.
     *
     * @param int $memberId Member
     * @param string $status Officer::CURRENT_STATUS or Officer::UPCOMING_STATUS
     * @return array<string, mixed>
     */
    private function officerData(int $memberId, string $status = Officer::CURRENT_STATUS): array
    {
        $upcoming = $status === Officer::UPCOMING_STATUS;

        return [
            'member_id' => $memberId,
            'office_id' => self::OFFICE_ID,
            'branch_id' => self::KINGDOM_BRANCH_ID,
            'status' => $status,
            'start_on' => $upcoming ? DateTime::now()->addMonths(1) : DateTime::now()->subMonths(1),
            'expires_on' => $upcoming ? DateTime::now()->addMonths(3) : DateTime::now()->addMonths(11),
            'approver_id' => self::ADMIN_MEMBER_ID,
            'approval_date' => DateTime::now(),
        ];
    }

    /**
     * Save an officer, flagged as the ER or not.
     */
    private function createOfficer(
        int $memberId,
        bool $isEmergencyReplacement,
        string $status = Officer::CURRENT_STATUS,
    ): Officer {
        $officers = TableRegistry::getTableLocator()->get('Officers.Officers');
        $officer = $officers->newEntity($this->officerData($memberId, $status));
        $officer->is_emergency_replacement = $isEmergencyReplacement;
        $officers->saveOrFail($officer);

        return $officer;
    }
}
