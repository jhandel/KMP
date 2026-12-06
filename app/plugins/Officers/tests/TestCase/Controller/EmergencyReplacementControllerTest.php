<?php
declare(strict_types=1);

namespace Officers\Test\TestCase\Controller;

use App\KMP\TimezoneHelper;
use App\Services\ServiceResult;
use App\Services\WorkflowEngine\TriggerDispatcher;
use App\Test\TestCase\Support\HttpIntegrationTestCase;
use Cake\Core\ContainerInterface as CakeContainerInterface;
use Cake\Event\EventInterface;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use Closure;
use Exception;
use Officers\Model\Entity\Officer;
use Psr\Container\ContainerInterface as PsrContainerInterface;
use ReflectionProperty;

/**
 * Appoint and Promote Emergency Replacement (ER) actions dispatch the officer hire workflow.
 *
 * @uses \Officers\Controller\OfficersController
 */
class EmergencyReplacementControllerTest extends HttpIntegrationTestCase
{
    /** Kingdom Chronicler: one per branch, requires a warrant. */
    private const OFFICE_ID = 6;

    /**
     * @var array<string> Services replaced with mocks whose DI arguments must be cleared
     */
    private array $mockedServiceKeys = [];

    /**
     * @var array<array<string, mixed>> Trigger data of each dispatched hire
     */
    private array $dispatched = [];

    /**
     * Super user session, an ER-enabled office with no holders at the kingdom, and a recording dispatcher.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->enableRetainFlashMessages();
        $this->authenticateAsSuperUser();

        $offices = TableRegistry::getTableLocator()->get('Officers.Offices');
        $office = $offices->get(self::OFFICE_ID);
        $office->allows_emergency_replacement = true;
        $offices->saveOrFail($office);
        TableRegistry::getTableLocator()->get('Officers.Officers')->deleteAll([
            'office_id' => self::OFFICE_ID,
            'branch_id' => self::KINGDOM_BRANCH_ID,
        ]);

        $this->mockServiceClean(CakeContainerInterface::class, fn() => $this->createMock(CakeContainerInterface::class));
        $this->mockServiceClean(TriggerDispatcher::class, function () {
            $mock = $this->createMock(TriggerDispatcher::class);
            $mock->method('dispatch')->willReturnCallback(function (string $event, array $context) {
                $this->assertSame('Officers.HireRequested', $event);
                $this->dispatched[] = $context;

                return [new ServiceResult(true, null, ['instanceId' => 1])];
            });

            return $mock;
        });
        $this->ensureActiveHireWorkflow();
    }

    /**
     * Clear stale DI arguments of mocked services after the container is built.
     */
    public function modifyContainer(EventInterface $event, PsrContainerInterface $container): void
    {
        parent::modifyContainer($event, $container);
        foreach ($this->mockedServiceKeys as $key) {
            if ($container->has($key)) {
                try {
                    $def = $container->extend($key);
                    $ref = new ReflectionProperty($def, 'arguments');
                    $ref->setValue($def, []);
                } catch (Exception) {
                    // Not defined in the aggregate container.
                }
            }
        }
    }

    public function testAppointDispatchesAnErHire(): void
    {
        $this->createOfficer(self::TEST_MEMBER_AGATHA_ID, false);

        $this->post('/officers/officers/appoint-emergency-replacement', [
            'office_id' => self::OFFICE_ID,
            'branch_id' => self::KINGDOM_BRANCH_ID,
            'member_id' => self::TEST_MEMBER_BRYCE_ID,
            'start_on' => '',
            'end_on' => '',
            'email_address' => '',
        ]);

        $this->assertRedirect();
        $this->assertFlashMessage('The Emergency Replacement has been appointed.', 'flash');
        $this->assertCount(1, $this->dispatched);
        $this->assertTrue($this->dispatched[0]['isEmergencyReplacement']);
        $this->assertSame(self::TEST_MEMBER_BRYCE_ID, $this->dispatched[0]['memberId']);
        $this->assertSame(self::OFFICE_ID, $this->dispatched[0]['officeId']);
        $this->assertSame(DateTime::now()->toDateString(), substr((string)$this->dispatched[0]['startOn'], 0, 10));
    }

    public function testAppointRefusesThePrimaryOfficer(): void
    {
        $this->createOfficer(self::TEST_MEMBER_AGATHA_ID, false);

        $this->post('/officers/officers/appoint-emergency-replacement', [
            'office_id' => self::OFFICE_ID,
            'branch_id' => self::KINGDOM_BRANCH_ID,
            'member_id' => self::TEST_MEMBER_AGATHA_ID,
        ]);

        $this->assertRedirect();
        $this->assertFlashMessage(
            'That member already holds this office, so they can\'t also be its Emergency Replacement.',
            'flash',
        );
        $this->assertSame([], $this->dispatched);
    }

    public function testAppointNeedsAMember(): void
    {
        $this->post('/officers/officers/appoint-emergency-replacement', [
            'office_id' => self::OFFICE_ID,
            'branch_id' => self::KINGDOM_BRANCH_ID,
            'member_id' => '',
        ]);

        $this->assertFlashMessage('Choose who to appoint as Emergency Replacement.', 'flash');
        $this->assertSame([], $this->dispatched);
    }

    public function testPromoteDispatchesAPrimaryHireOfTheEr(): void
    {
        $er = $this->createOfficer(self::TEST_MEMBER_BRYCE_ID, true);

        $this->post('/officers/officers/promote-emergency-replacement', ['id' => $er->id]);

        $this->assertRedirect();
        $this->assertFlashMessage('The Emergency Replacement now holds the office.', 'flash');
        $this->assertCount(1, $this->dispatched);
        $this->assertFalse($this->dispatched[0]['isEmergencyReplacement']);
        $this->assertSame(self::TEST_MEMBER_BRYCE_ID, $this->dispatched[0]['memberId']);
        $this->assertSame(self::KINGDOM_BRANCH_ID, $this->dispatched[0]['branchId']);
    }

    public function testPromoteRejectsGet(): void
    {
        $er = $this->createOfficer(self::TEST_MEMBER_BRYCE_ID, true);

        $this->get('/officers/officers/promote-emergency-replacement?id=' . $er->id);

        $this->assertResponseCode(405);
        $this->assertSame([], $this->dispatched);
    }

    public function testBranchGridOffersAppointOnThePrimaryAndPromoteOnTheEr(): void
    {
        $primary = $this->createOfficer(self::TEST_MEMBER_AGATHA_ID, false);
        $er = $this->createOfficer(self::TEST_MEMBER_BRYCE_ID, true);
        $office = TableRegistry::getTableLocator()->get('Officers.Offices')->get(self::OFFICE_ID);

        $this->configRequest(['headers' => ['Turbo-Frame' => 'branch-officers-grid-table']]);
        $this->get(sprintf(
            '/officers/officers/grid-data?branch_id=%d&view_id=sys-officers-current',
            self::KINGDOM_BRANCH_ID,
        ));

        $this->assertResponseOk();
        $this->assertResponseContains('aria-label="Appoint an Emergency Replacement for ' . h($office->name) . '"');
        $this->assertResponseContains('&quot;office_id&quot;:' . self::OFFICE_ID);
        $this->assertResponseContains('&quot;id&quot;:' . $er->id . ',&quot;member_name&quot;');
        $this->assertResponseContains('<abbr title="Emergency Replacement">ER</abbr>');
        $this->assertSame(1, substr_count((string)$this->_response->getBody(), 'appoint-er-btn'));
        $this->assertSame(1, substr_count((string)$this->_response->getBody(), 'promote-er-btn'));
        $this->assertNotNull($primary->id);
    }

    public function testPrimarySeesTheirErOnTheirOfficersView(): void
    {
        $this->createOfficer(self::TEST_MEMBER_AGATHA_ID, false);
        $er = $this->createOfficer(self::TEST_MEMBER_BRYCE_ID, true);
        $er->email_address = 'er@example.test';
        TableRegistry::getTableLocator()->get('Officers.Officers')->saveOrFail($er);
        $bryce = TableRegistry::getTableLocator()->get('Members')->get(self::TEST_MEMBER_BRYCE_ID);

        $this->getMemberGrid(self::TEST_MEMBER_AGATHA_ID);

        $this->assertResponseOk();
        $this->assertResponseContains('Emergency Replacement');
        $this->assertResponseContains('<a href="mailto:er@example.test">' . h($bryce->sca_name) . '</a>');
    }

    public function testPrimarySeesAnUpcomingErWithItsStartDate(): void
    {
        $this->createOfficer(self::TEST_MEMBER_AGATHA_ID, false);
        $officers = TableRegistry::getTableLocator()->get('Officers.Officers');
        $er = $this->createOfficer(self::TEST_MEMBER_BRYCE_ID, true);
        $er->status = Officer::UPCOMING_STATUS;
        $er->start_on = DateTime::now()->addDays(10);
        $officers->saveOrFail($er);

        $this->getMemberGrid(self::TEST_MEMBER_AGATHA_ID);

        $this->assertResponseContains(h('(starts ' . TimezoneHelper::formatDate($er->start_on) . ')'));
    }

    public function testPrimaryWithoutAnErSeesNoneAppointed(): void
    {
        $this->createOfficer(self::TEST_MEMBER_AGATHA_ID, false);

        $this->getMemberGrid(self::TEST_MEMBER_AGATHA_ID);

        $this->assertResponseContains('None appointed');
    }

    public function testCsvExportLabelsTheEr(): void
    {
        $this->createOfficer(self::TEST_MEMBER_BRYCE_ID, true);
        $office = TableRegistry::getTableLocator()->get('Officers.Offices')->get(self::OFFICE_ID);

        $this->get('/officers/officers/api');

        $this->assertResponseOk();
        $this->assertResponseContains($office->name . ' (ER)');
    }

    /**
     * Request a member's current officers grid, as on their profile.
     */
    private function getMemberGrid(int $memberId): void
    {
        $this->configRequest(['headers' => ['Turbo-Frame' => 'member-officers-grid-table']]);
        $this->get(sprintf('/officers/officers/grid-data?member_id=%d&view_id=sys-officers-current', $memberId));
    }

    /**
     * Mock a service and mark it for DI argument clearing.
     */
    private function mockServiceClean(string $class, Closure $factory): void
    {
        $this->mockService($class, $factory);
        $this->mockedServiceKeys[] = $class;
    }

    /**
     * Make sure the officer-hire workflow is active with a current version.
     */
    private function ensureActiveHireWorkflow(): void
    {
        $definitions = TableRegistry::getTableLocator()->get('WorkflowDefinitions');
        $definition = $definitions->find()->where(['slug' => 'officer-hire'])->first()
            ?? $definitions->newEntity([
                'name' => 'Test officer-hire',
                'slug' => 'officer-hire',
                'trigger_type' => 'event',
                'created_by' => self::ADMIN_MEMBER_ID,
                'modified_by' => self::ADMIN_MEMBER_ID,
            ]);
        $definition->is_active = true;
        $definitions->saveOrFail($definition);
        if (!$definition->current_version_id) {
            $versions = TableRegistry::getTableLocator()->get('WorkflowVersions');
            $version = $versions->newEntity([
                'workflow_definition_id' => $definition->id,
                'version_number' => 1,
                'status' => 'published',
                'definition' => ['nodes' => [], 'edges' => []],
                'created_by' => self::ADMIN_MEMBER_ID,
                'modified_by' => self::ADMIN_MEMBER_ID,
            ]);
            $versions->saveOrFail($version);
            $definition->current_version_id = $version->id;
            $definitions->saveOrFail($definition);
        }
    }

    /**
     * Save a current officer at the kingdom, flagged as the ER or not.
     */
    private function createOfficer(int $memberId, bool $isEmergencyReplacement): Officer
    {
        $officers = TableRegistry::getTableLocator()->get('Officers.Officers');
        $officer = $officers->newEntity([
            'member_id' => $memberId,
            'office_id' => self::OFFICE_ID,
            'branch_id' => self::KINGDOM_BRANCH_ID,
            'status' => Officer::CURRENT_STATUS,
            'start_on' => DateTime::now()->subMonths(1),
            'expires_on' => DateTime::now()->addMonths(11),
            'approver_id' => self::ADMIN_MEMBER_ID,
            'approval_date' => DateTime::now(),
        ]);
        $officer->is_emergency_replacement = $isEmergencyReplacement;
        $officers->saveOrFail($officer);

        return $officer;
    }
}
