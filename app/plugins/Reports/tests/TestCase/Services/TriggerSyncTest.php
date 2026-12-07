<?php
declare(strict_types=1);

namespace Reports\Test\TestCase\Services;

use AddReportsScheduling;
use App\KMP\KmpIdentityInterface;
use App\Model\Entity\ActionItem;
use App\Model\Entity\Gathering;
use App\Model\Table\AppSettingsTable;
use App\Services\ActionItems\ActionItemDelegationRegistry;
use App\Services\ActionItems\ActionItemService;
use App\Services\AuthorizationService;
use App\Services\GatheringActivityService;
use App\Services\GatheringStaffService;
use App\Test\TestCase\BaseTestCase;
use Authorization\Policy\OrmResolver;
use Cake\Cache\Cache;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Cake\ORM\Query\SelectQuery;
use Migrations\Migration\Environment;
use Reports\Model\Entity\Form;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Submission;
use Reports\Model\Entity\Trigger;
use Reports\Services\CatalogSettings;
use Reports\Services\FilingRules;
use Reports\Services\FormVersionService;
use Reports\Services\GatheringReports;
use Reports\Services\ObligationLabels;
use Reports\Services\ReportEligibilityService;
use Reports\Services\ReportGenerator;
use Reports\Services\ReportNotifier;
use Reports\Services\ReportPeriods;
use Reports\Services\ReportsViewCellProvider;
use Reports\Services\ReportTodoDelegationProvider;
use Reports\Services\ReportTodos;
use Reports\Services\RetentionService;
use Reports\Services\SubmissionService;
use Reports\Services\TriggerSync;

/**
 * Reports expected after gatherings (design section 12, `gathering_with_activity`): the gathering lifecycle
 * (ended, cancelled, un-cancelled, activity removed, responsibility changed, sponsor changed), a visiting branch
 * running an activity, the three granularities, the gathering's Reports tab and the `responsible_staff` filing rule.
 * Gatherings are placed relative to now, so the tests hold whatever day they run.
 */
class TriggerSyncTest extends BaseTestCase
{
    private const ELFSEA = 29;

    private const STARGATE = self::TEST_BRANCH_STARGATE_ID;

    private const STEEL_COMBAT = 4;

    private const ARMORED_COMBAT = 3;

    private const LOCAL_RAPIER_MARSHAL = 5;

    private const REGIONAL_RAPIER_MARSHAL = 4;

    private const KINGDOM_RAPIER_MARSHAL = 3;

    private const ZONE = 'America/Chicago';

    private ReportPeriods $periods;

    private int $formId;

    private Trigger $trigger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->switchReports(true);
        $this->seedTemplates();
        GatheringReports::reset();
        // Unit tests don't bootstrap the plugin, which registers this.
        ActionItemDelegationRegistry::register(ReportTodos::ENTITY_TYPE, new ReportTodoDelegationProvider());
        $this->periods = new ReportPeriods();
        $this->formId = $this->publishedForm();
        $this->trigger = $this->trigger([]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        GatheringReports::reset();
        Cache::clear('default');
        AppSettingsTable::clearRequestCaches();
    }

    public function testAnEndedGatheringExpectsTheReportFromTheHostsOfficeWithAToDo(): void
    {
        $gathering = $this->gathering(DateTime::now()->subDays(3), DateTime::now()->subDays(1));
        $this->link($gathering, self::STEEL_COMBAT);

        $obligation = $this->obligationFor($gathering);
        $this->assertSame(Obligation::STATUS_OPEN, $obligation->status);
        $this->assertNull($obligation->schedule_id);
        $this->assertTrue($obligation->isTriggered());
        $this->assertSame('GatheringActivities', $obligation->source_type);
        $this->assertSame(self::STEEL_COMBAT, (int)$obligation->source_id);
        $this->assertSame(self::LOCAL_RAPIER_MARSHAL, (int)$obligation->office_id, 'The first office that fits.');
        $this->assertSame(self::ELFSEA, (int)$obligation->branch_id);
        $this->assertSame(self::ELFSEA, (int)$obligation->anchor_branch_id);
        $lastDay = new Date($gathering->end_date->setTimezone(self::ZONE)->format('Y-m-d'));
        $this->assertSame(
            $this->periods->endOfDay($lastDay->addDays(14))->format('Y-m-d H:i'),
            $obligation->due_at->format('Y-m-d H:i'),
        );
        $label = (new ObligationLabels())->label($obligation);
        $this->assertStringContainsString('Steel Combat', $label);
        $this->assertStringContainsString('Trigger Test Gathering', $label);

        $stats = $this->generator()->run();
        $this->assertSame(0, $stats['triggered'], 'The gathering hook already did the work.');
        $item = (new ReportTodos())->item((int)$obligation->id);
        $this->assertNotNull($item);
        $this->assertSame(ActionItem::STATUS_OPEN, $item->status);
        $this->assertStringContainsString('Steel Combat', (string)$item->description);

        $this->generator()->run();
        $this->assertSame(1, $this->obligations($gathering)->count(), 'Running again changes nothing.');
    }

    public function testAnUpcomingGatheringWaitsAndOpensWhenItEnds(): void
    {
        $ends = DateTime::now()->addDays(6);
        $gathering = $this->gathering(DateTime::now()->addDays(5), $ends);
        $this->link($gathering, self::STEEL_COMBAT);

        $obligation = $this->obligationFor($gathering);
        $this->assertSame(Obligation::STATUS_UPCOMING, $obligation->status);
        $this->assertNull((new ReportTodos())->item((int)$obligation->id));

        // Moving the gathering moves a report that has not opened yet.
        $gathering->end_date = $ends->addDays(1);
        $this->getTableLocator()->get('Gatherings')->saveOrFail($gathering);
        $moved = $this->obligationFor($gathering);
        $this->assertSame(
            $gathering->end_date->format('Y-m-d H:i:s'),
            $moved->opens_at->setTimezone('UTC')->format('Y-m-d H:i:s'),
        );

        $this->generator()->run($gathering->end_date->addHours(1));
        $opened = $this->obligationFor($gathering);
        $this->assertSame(Obligation::STATUS_OPEN, $opened->status);
        $this->assertNotNull((new ReportTodos())->item((int)$opened->id));
    }

    public function testCancellingTheGatheringCancelsTheReportAndUncancellingBringsItBack(): void
    {
        $gathering = $this->gathering(DateTime::now()->subDays(3), DateTime::now()->subDays(1));
        $this->link($gathering, self::STEEL_COMBAT);
        $this->generator()->run();
        $obligation = $this->obligationFor($gathering);
        $todos = new ReportTodos();

        $gathering->cancelled_at = DateTime::now();
        $this->getTableLocator()->get('Gatherings')->saveOrFail($gathering);
        $this->assertSame(Obligation::STATUS_CANCELLED, $this->obligationFor($gathering)->status);
        $this->assertSame(ActionItem::STATUS_CANCELLED, $todos->item((int)$obligation->id)->status);
        $this->assertSame([], (new GatheringReports())->forViewer((int)$gathering->id, $this->identity(self::ADMIN_MEMBER_ID)));

        // The hourly run keeps it cancelled.
        $this->generator()->run();
        $this->assertSame(Obligation::STATUS_CANCELLED, $this->obligationFor($gathering)->status);

        $gathering->cancelled_at = null;
        $this->getTableLocator()->get('Gatherings')->saveOrFail($gathering);
        $restored = $this->obligationFor($gathering);
        $this->assertSame((int)$obligation->id, (int)$restored->id);
        $this->assertSame(Obligation::STATUS_OPEN, $restored->status);
        $this->assertSame(ActionItem::STATUS_OPEN, $todos->item((int)$obligation->id)->status);
    }

    public function testAGatheringThatComesBackDoesNotReopenAReportRemovedWhileReturned(): void
    {
        $gathering = $this->gathering(DateTime::now()->subDays(3), DateTime::now()->subDays(1));
        $this->link($gathering, self::STEEL_COMBAT);
        $this->generator()->run();
        $obligation = $this->obligationFor($gathering);
        $todos = new ReportTodos();
        $admin = $this->identity(self::ADMIN_MEMBER_ID);
        $service = new SubmissionService(null, null, $todos);
        $report = $service->forObligation($obligation);
        $this->assertSame([], $service->submit($report, ['notes' => 'All bouts safe'], $admin, 'officer'));
        $service->returnToFiler($report, $admin, 'Say who was hurt.');

        // The gathering is cancelled while the report waits for its filer, and the report is removed meanwhile.
        $gathering->cancelled_at = DateTime::now();
        $this->getTableLocator()->get('Gatherings')->saveOrFail($gathering);
        $this->assertSame(Obligation::STATUS_CANCELLED, $this->obligationFor($gathering)->status);
        $this->assertTrue((new RetentionService())->removeWhole($report, RetentionService::REASON_RETENTION));
        $this->assertSame(Obligation::STATUS_CANCELLED, $this->obligationFor($gathering)->status);

        $gathering->cancelled_at = null;
        $this->getTableLocator()->get('Gatherings')->saveOrFail($gathering);
        $this->assertSame(Obligation::STATUS_REPORT_REMOVED, $this->obligationFor($gathering)->status);
        $this->assertSame(ActionItem::STATUS_CANCELLED, $todos->item((int)$obligation->id)->status);

        // The hourly run leaves it as it is.
        $this->generator()->run();
        $this->assertSame(Obligation::STATUS_REPORT_REMOVED, $this->obligationFor($gathering)->status);
        $this->assertSame(ActionItem::STATUS_CANCELLED, $todos->item((int)$obligation->id)->status);
    }

    public function testDeletingTheGatheringCancelsItsReports(): void
    {
        $gathering = $this->gathering(DateTime::now()->subDays(3), DateTime::now()->subDays(1));
        $this->link($gathering, self::STEEL_COMBAT);

        $this->getTableLocator()->get('Gatherings')->deleteOrFail($gathering);

        $this->assertSame(Obligation::STATUS_CANCELLED, $this->obligationFor($gathering)->status);
    }

    public function testRemovingAnActivityBeforeTheGatheringEndsRemovesItsReport(): void
    {
        $gathering = $this->gathering(DateTime::now()->addDays(5), DateTime::now()->addDays(6));
        $this->link($gathering, self::STEEL_COMBAT);
        $this->assertSame(1, $this->obligations($gathering)->count());

        $result = (new GatheringActivityService())->removeActivity((int)$gathering->id, self::STEEL_COMBAT);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame(0, $this->obligations($gathering)->count());
    }

    public function testRemovingAnActivityAfterTheGatheringEndedKeepsItsReport(): void
    {
        $gathering = $this->gathering(DateTime::now()->subDays(3), DateTime::now()->subDays(1));
        $this->link($gathering, self::STEEL_COMBAT);

        $result = (new GatheringActivityService())->removeActivity((int)$gathering->id, self::STEEL_COMBAT);

        $this->assertTrue($result['success'], $result['message']);
        $obligation = $this->obligationFor($gathering);
        $this->assertSame(Obligation::STATUS_OPEN, $obligation->status, 'The activity happened, so it is still due.');
        $this->assertStringContainsString('Steel Combat', (new ObligationLabels())->label($obligation));
    }

    public function testTheResponsibleStaffGetTheToDoAndFollowAChangeOfResponsibility(): void
    {
        $gathering = $this->gathering(DateTime::now()->subDays(3), DateTime::now()->subDays(1));
        $linkId = $this->link($gathering, self::STEEL_COMBAT);
        $bryce = $this->staff($gathering, self::TEST_MEMBER_BRYCE_ID, 'Rapier marshal in charge');
        $devon = $this->staff($gathering, self::TEST_MEMBER_DEVON_ID, 'Armored marshal');
        $staff = new GatheringStaffService();
        $staff->setResponsibilities((int)$gathering->id, $bryce, [$linkId], []);
        $this->generator()->run();
        $obligation = $this->obligationFor($gathering);
        $itemId = (int)(new ReportTodos())->item((int)$obligation->id)->id;
        $eligibility = new ReportEligibilityService();

        $this->assertContains($itemId, $this->openTodoIds(self::TEST_MEMBER_BRYCE_ID));
        $this->assertNotContains($itemId, $this->openTodoIds(self::TEST_MEMBER_DEVON_ID));
        $this->assertSame('responsible_staff', $eligibility->capacityFor($this->identity(self::TEST_MEMBER_BRYCE_ID), $obligation));
        $this->assertNull($eligibility->capacityFor($this->identity(self::TEST_MEMBER_DEVON_ID), $obligation));

        $staff->setResponsibilities((int)$gathering->id, $bryce, [], []);
        $staff->setResponsibilities((int)$gathering->id, $devon, [$linkId], []);

        $this->assertContains($itemId, $this->openTodoIds(self::TEST_MEMBER_DEVON_ID));
        $this->assertNotContains($itemId, $this->openTodoIds(self::TEST_MEMBER_BRYCE_ID));
        $this->assertSame(
            'responsible_staff',
            (new ReportEligibilityService())->capacityFor($this->identity(self::TEST_MEMBER_DEVON_ID), $obligation),
        );
        $this->assertNull(
            (new ReportEligibilityService())->capacityFor($this->identity(self::TEST_MEMBER_BRYCE_ID), $obligation),
        );
    }

    public function testTheReportStartsWithItsGatheringFilledIn(): void
    {
        $gathering = $this->gathering(DateTime::now()->subDays(3), DateTime::now()->subDays(1));
        $this->link($gathering, self::STEEL_COMBAT);

        $submission = (new SubmissionService())->forObligation($this->obligationFor($gathering));

        $this->assertSame((int)$gathering->id, (int)$submission->gathering_id);
        $this->assertSame(self::ELFSEA, (int)$submission->anchor_branch_id);
        $this->assertEquals(['event' => (string)$gathering->id], $submission->answers);
    }

    public function testAVisitingMarshalsReportGoesToTheSponsoringBranch(): void
    {
        // Elfsea hosts; Stargate's marshals run the steel combat.
        $gathering = $this->gathering(DateTime::now()->subDays(3), DateTime::now()->subDays(1));
        $linkId = $this->link($gathering, self::STEEL_COMBAT);
        $this->assertSame(self::ELFSEA, (int)$this->obligationFor($gathering)->branch_id);
        $this->generator()->run();

        $result = (new GatheringActivityService())->setSponsor((int)$gathering->id, self::STEEL_COMBAT, self::STARGATE);

        $this->assertTrue($result['success'], $result['message']);
        $obligation = $this->obligationFor($gathering);
        $this->assertSame(self::LOCAL_RAPIER_MARSHAL, (int)$obligation->office_id);
        $this->assertSame(self::STARGATE, (int)$obligation->branch_id);
        $this->assertSame(self::STARGATE, (int)$obligation->anchor_branch_id);
        $item = (new ReportTodos())->item((int)$obligation->id);
        $this->assertSame(self::STARGATE, (int)$item->branch_id, 'The to-do follows the report.');

        // The visiting marshal on staff gets the to-do and can file, though they hold no office at either branch.
        $marshal = $this->staff($gathering, self::TEST_MEMBER_DEVON_ID, 'Visiting rapier marshal');
        (new GatheringStaffService())->setResponsibilities((int)$gathering->id, $marshal, [$linkId], []);
        $this->assertContains((int)$item->id, $this->openTodoIds(self::TEST_MEMBER_DEVON_ID));
        $this->assertSame(
            'responsible_staff',
            (new ReportEligibilityService())->capacityFor($this->identity(self::TEST_MEMBER_DEVON_ID), $obligation),
        );

        // Handing the activity back to the host routes the report back.
        (new GatheringActivityService())->setSponsor((int)$gathering->id, self::STEEL_COMBAT, self::ELFSEA);
        $back = $this->obligationFor($gathering);
        $this->assertSame(self::ELFSEA, (int)$back->branch_id);
        $this->assertNull($this->getTableLocator()->get('GatheringsGatheringActivities')->get($linkId)->sponsoring_branch_id);
    }

    public function testAFiledReportKeepsItsOfficeWhenTheSponsorChanges(): void
    {
        $gathering = $this->gathering(DateTime::now()->subDays(3), DateTime::now()->subDays(1));
        $this->link($gathering, self::STEEL_COMBAT);
        $obligation = $this->obligationFor($gathering);
        $this->getTableLocator()->get('Reports.Obligations')->updateAll(
            ['status' => Obligation::STATUS_SUBMITTED],
            ['id' => $obligation->id],
        );

        (new GatheringActivityService())->setSponsor((int)$gathering->id, self::STEEL_COMBAT, self::STARGATE);

        $this->assertSame(self::ELFSEA, (int)$this->obligationFor($gathering)->branch_id);
    }

    public function testADraftFollowsItsReportToTheNewSponsor(): void
    {
        $gathering = $this->gathering(DateTime::now()->subDays(3), DateTime::now()->subDays(1));
        $this->link($gathering, self::STEEL_COMBAT);
        $obligation = $this->obligationFor($gathering);
        $service = new SubmissionService();
        $draft = $service->forObligation($obligation);
        $this->assertSame([], $service->saveDraft($draft, ['notes' => 'Two bouts so far']));
        // A draft is found through its own obligation column; the obligation names a report only once filed.
        $this->assertNull($this->obligationFor($gathering)->submission_id);
        $submissions = $this->getTableLocator()->get('Reports.Submissions');

        (new GatheringActivityService())->setSponsor((int)$gathering->id, self::STEEL_COMBAT, self::STARGATE);

        $moved = $this->obligationFor($gathering);
        $this->assertSame(self::STARGATE, (int)$moved->branch_id);
        $report = $submissions->get($draft->id);
        $this->assertSame(Submission::STATUS_DRAFT, $report->status);
        $this->assertSame((int)$moved->office_id, (int)$report->office_id);
        $this->assertSame(self::STARGATE, (int)$report->branch_id);
        $this->assertSame(self::STARGATE, (int)$report->anchor_branch_id);
        $this->assertSame((int)$gathering->id, (int)$report->gathering_id);
        $this->assertSame('Two bouts so far', $report->answers['notes'], 'What was typed moves with it');
        // Elfsea's marshal no longer reads a draft that is now Stargate's.
        $this->assertSame((int)$draft->id, (int)$service->forObligation($moved)->id, 'Still the one draft');

        // A draft left behind by an earlier change is brought in line the next time the gathering is looked at.
        $submissions->updateAll(
            ['branch_id' => self::ELFSEA, 'anchor_branch_id' => self::ELFSEA, 'period_start' => '2020-01-01'],
            ['id' => $draft->id],
        );
        (new TriggerSync())->syncGathering((int)$gathering->id);
        $report = $submissions->get($draft->id);
        $this->assertSame(self::STARGATE, (int)$report->branch_id);
        $this->assertSame(self::STARGATE, (int)$report->anchor_branch_id);
        $this->assertSame((string)$moved->period_start, (string)$report->period_start);
        $this->assertSame((string)$moved->period_end, (string)$report->period_end);

        // A returned report is rerouted too, since it will be sent again to whoever owns it now.
        $submissions->updateAll(['status' => Submission::STATUS_RETURNED], ['id' => $draft->id]);
        (new GatheringActivityService())->setSponsor((int)$gathering->id, self::STEEL_COMBAT, self::ELFSEA);
        $this->assertSame(self::ELFSEA, (int)$submissions->get($draft->id)->branch_id);
    }

    public function testAFiledReportStaysAsItWasFiledWhenTheSponsorChanges(): void
    {
        $gathering = $this->gathering(DateTime::now()->subDays(3), DateTime::now()->subDays(1));
        $this->link($gathering, self::STEEL_COMBAT);
        $obligation = $this->obligationFor($gathering);
        $service = new SubmissionService();
        $report = $service->forObligation($obligation);
        $this->assertSame([], $service->submit(
            $report,
            ['notes' => 'All bouts safe'],
            $this->identity(self::ADMIN_MEMBER_ID),
            'officer',
        ));

        (new GatheringActivityService())->setSponsor((int)$gathering->id, self::STEEL_COMBAT, self::STARGATE);
        (new TriggerSync())->syncGathering((int)$gathering->id);

        $filed = $this->getTableLocator()->get('Reports.Submissions')->get($report->id);
        $this->assertSame(Submission::STATUS_SUBMITTED, $filed->status);
        $this->assertSame(self::ELFSEA, (int)$filed->branch_id);
        $this->assertSame(self::ELFSEA, (int)$filed->anchor_branch_id);
        $after = $this->obligationFor($gathering);
        $this->assertSame(self::ELFSEA, (int)$after->branch_id);
        $this->assertSame(Obligation::STATUS_SUBMITTED, $after->status);
        $this->assertSame((int)$report->id, (int)$after->submission_id);
    }

    public function testADraftMovesWithItsGatheringAndSurvivesItsActivityBeingRemoved(): void
    {
        $ends = DateTime::now()->addDays(6);
        $gathering = $this->gathering(DateTime::now()->addDays(5), $ends);
        $this->link($gathering, self::STEEL_COMBAT);
        $obligation = $this->obligationFor($gathering);
        $this->assertSame(Obligation::STATUS_UPCOMING, $obligation->status);
        // A report was started while the gathering's dates were earlier.
        $draft = (new SubmissionService())->forObligation($obligation);
        $submissions = $this->getTableLocator()->get('Reports.Submissions');

        // Moving the gathering moves the report's period, and the draft's with it.
        $gathering->start_date = $ends->addDays(9);
        $gathering->end_date = $ends->addDays(10);
        $this->getTableLocator()->get('Gatherings')->saveOrFail($gathering);
        $moved = $this->obligationFor($gathering);
        $this->assertNotSame((string)$obligation->period_end, (string)$moved->period_end);
        $report = $submissions->get($draft->id);
        $this->assertSame((string)$moved->period_start, (string)$report->period_start);
        $this->assertSame((string)$moved->period_end, (string)$report->period_end);

        // Removing the activity before it happens cancels the report instead of deleting it under the draft.
        $result = (new GatheringActivityService())->removeActivity((int)$gathering->id, self::STEEL_COMBAT);
        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame(Obligation::STATUS_CANCELLED, $this->obligationFor($gathering)->status);
        $this->assertTrue($submissions->exists(['id' => $draft->id]));
        $this->assertSame((int)$moved->id, (int)$submissions->get($draft->id)->obligation_id);
    }

    public function testOneReportPerGatheringUsesTheHostAndTheDefaultOffices(): void
    {
        $this->retrigger(['granularity' => Trigger::GATHERING]);
        $gathering = $this->gathering(DateTime::now()->subDays(3), DateTime::now()->subDays(1));
        $this->link($gathering, self::STEEL_COMBAT);
        (new GatheringActivityService())->setSponsor((int)$gathering->id, self::STEEL_COMBAT, self::STARGATE);

        $obligation = $this->obligationFor($gathering);
        $this->assertSame('Gatherings', $obligation->source_type);
        $this->assertSame((int)$gathering->id, (int)$obligation->source_id);
        $this->assertSame(self::ELFSEA, (int)$obligation->branch_id);
        $this->assertSame(1, $this->obligations($gathering)->count());
    }

    public function testOneReportPerScheduledEntry(): void
    {
        $this->retrigger(['granularity' => Trigger::SCHEDULED_ACTIVITY]);
        $start = DateTime::now()->subDays(3);
        $gathering = $this->gathering($start, DateTime::now()->subDays(1));
        $this->link($gathering, self::STEEL_COMBAT);
        $this->link($gathering, self::ARMORED_COMBAT);
        $this->assertSame(0, $this->obligations($gathering)->count(), 'Nothing scheduled yet.');

        $first = $this->entry($gathering, self::STEEL_COMBAT, $start->addHours(1), 'Steel tournament');
        $this->entry($gathering, self::STEEL_COMBAT, $start->addDays(1), 'Steel melee');
        $this->entry($gathering, self::ARMORED_COMBAT, $start->addHours(2), 'Armored list');

        $rows = $this->obligations($gathering)->all()->toList();
        $this->assertCount(2, $rows, 'Armored combat is not a trigger activity.');
        foreach ($rows as $row) {
            $this->assertSame('GatheringScheduledActivities', $row->source_type);
        }
        $this->assertSame(
            Obligation::STATUS_OPEN,
            $this->obligations($gathering)->where(['Obligations.source_id' => $first])->firstOrFail()->status,
        );
    }

    public function testExcludedGatheringTypesAndOtherActivitiesExpectNothing(): void
    {
        $gathering = $this->gathering(DateTime::now()->subDays(3), DateTime::now()->subDays(1));
        $this->link($gathering, self::ARMORED_COMBAT);
        $this->assertSame(0, $this->obligations($gathering)->count());

        $this->retrigger(['config' => ['activity_ids' => [self::STEEL_COMBAT], 'exclude_gathering_type_ids' => [1],
            'default_office_ids' => $this->rapierOffices()]]);
        $this->link($gathering, self::STEEL_COMBAT);
        $this->assertSame(0, $this->obligations($gathering)->count());
    }

    public function testNothingHappensWhileReportsIsOff(): void
    {
        $this->switchReports(false);
        $gathering = $this->gathering(DateTime::now()->subDays(3), DateTime::now()->subDays(1));
        $this->link($gathering, self::STEEL_COMBAT);

        $this->assertSame(0, $this->obligations($gathering)->count());
    }

    public function testTheGatheringReportsTabShowsReportsToThoseConcerned(): void
    {
        $gathering = $this->gathering(DateTime::now()->subDays(3), DateTime::now()->subDays(1));
        $linkId = $this->link($gathering, self::STEEL_COMBAT);
        $staffId = $this->staff($gathering, self::TEST_MEMBER_DEVON_ID, 'Rapier marshal');
        (new GatheringStaffService())->setResponsibilities((int)$gathering->id, $staffId, [$linkId], []);
        /** @var \App\Model\Entity\Member $devon */
        $devon = $this->identity(self::TEST_MEMBER_DEVON_ID);

        $tabs = ReportsViewCellProvider::gatheringTabs($gathering, $devon);
        $this->assertCount(1, $tabs);
        $this->assertSame('gathering-reports', $tabs[0]['id']);
        $rows = (new GatheringReports())->forViewer((int)$gathering->id, $devon);
        $this->assertCount(1, $rows);
        $this->assertSame('Trigger Test Report', $rows[0]['form']);
        $this->assertNotNull($rows[0]['file_url']);

        GatheringReports::reset();
        /** @var \App\Model\Entity\Member $bryce */
        $bryce = $this->identity(self::TEST_MEMBER_BRYCE_ID);
        $this->assertSame([], ReportsViewCellProvider::gatheringTabs($gathering, $bryce));
    }

    public function testTheResponsibleStaffFilingRuleMatchesStaffOfRecentGatherings(): void
    {
        $form = $this->catalogForm(['type' => 'responsible_staff', 'gathering_activity_ids' => [self::STEEL_COMBAT],
            'days_after' => 10]);
        $gathering = $this->gathering(DateTime::now()->subDays(3), DateTime::now()->subDays(1));
        $linkId = $this->link($gathering, self::STEEL_COMBAT);
        $entryId = $this->entry($gathering, self::STEEL_COMBAT, DateTime::now()->subDays(2), 'Steel tournament');
        $devon = $this->staff($gathering, self::TEST_MEMBER_DEVON_ID, 'Rapier marshal');
        $bryce = $this->staff($gathering, self::TEST_MEMBER_BRYCE_ID, 'Gate');
        $rules = new FilingRules();

        $this->assertNull($rules->capacityFor($this->identity(self::TEST_MEMBER_DEVON_ID), $form));
        (new GatheringStaffService())->setResponsibilities((int)$gathering->id, $devon, [$linkId], []);
        $this->assertSame('responsible_staff', $rules->capacityFor($this->identity(self::TEST_MEMBER_DEVON_ID), $form));
        $this->assertNull(
            $rules->capacityFor($this->identity(self::TEST_MEMBER_DEVON_ID), $form, DateTime::now()->addDays(12)),
            'Only within the days after the gathering.',
        );

        // Responsibility for a scheduled entry of the activity counts too.
        $this->assertNull($rules->capacityFor($this->identity(self::TEST_MEMBER_BRYCE_ID), $form));
        (new GatheringStaffService())->setResponsibilities((int)$gathering->id, $bryce, [], [$entryId]);
        $this->assertSame('responsible_staff', $rules->capacityFor($this->identity(self::TEST_MEMBER_BRYCE_ID), $form));
    }

    public function testResponsibilitiesOnlyTakeTheGatheringsOwnActivities(): void
    {
        $gathering = $this->gathering(DateTime::now()->subDays(3), DateTime::now()->subDays(1));
        $other = $this->gathering(DateTime::now()->subDays(3), DateTime::now()->subDays(1), 'Another Gathering');
        $linkId = $this->link($gathering, self::STEEL_COMBAT);
        $foreignLink = $this->link($other, self::STEEL_COMBAT);
        $staffId = $this->staff($gathering, self::TEST_MEMBER_DEVON_ID, 'Rapier marshal');

        (new GatheringStaffService())->setResponsibilities((int)$gathering->id, $staffId, [$linkId, $foreignLink], []);

        $saved = $this->getTableLocator()->get('GatheringResponsibilities')->find()
            ->where(['gathering_staff_id' => $staffId])
            ->all()
            ->extract('gatherings_gathering_activity_id')
            ->toList();
        $this->assertSame([$linkId], array_map('intval', $saved));
    }

    public function testATriggerOfAnUnpublishedFormDoesNothing(): void
    {
        $this->getTableLocator()->get('Reports.Forms')->updateAll(['current_version_id' => null], ['id' => $this->formId]);
        $gathering = $this->gathering(DateTime::now()->subDays(3), DateTime::now()->subDays(1));
        $this->link($gathering, self::STEEL_COMBAT);

        $this->assertSame(0, $this->obligations($gathering)->count());
        $this->assertFalse((new TriggerSync())->hasActiveTriggers());
    }

    private function generator(): ReportGenerator
    {
        return new ReportGenerator($this->periods, new ReportNotifier(null, $this->periods, false));
    }

    private function gathering(DateTime $start, DateTime $end, string $name = 'Trigger Test Gathering'): Gathering
    {
        $gatherings = $this->getTableLocator()->get('Gatherings');
        /** @var \App\Model\Entity\Gathering $gathering */
        $gathering = $gatherings->saveOrFail($gatherings->newEntity([
            'branch_id' => self::ELFSEA,
            'gathering_type_id' => 1,
            'name' => $name,
            'start_date' => $start,
            'end_date' => $end,
            'timezone' => self::ZONE,
            'created_by' => self::ADMIN_MEMBER_ID,
        ]));
        // Start from no activities, whatever the gathering type's template adds.
        $this->getTableLocator()->get('GatheringsGatheringActivities')->deleteAll(['gathering_id' => $gathering->id]);

        return $gathering;
    }

    /**
     * Add an activity to a gathering; returns the link id.
     */
    private function link(Gathering $gathering, int $activityId): int
    {
        $links = $this->getTableLocator()->get('GatheringsGatheringActivities');
        $link = $links->newEntity([
            'gathering_id' => $gathering->id,
            'gathering_activity_id' => $activityId,
            'sort_order' => $activityId,
        ]);

        return (int)$links->saveOrFail($link)->id;
    }

    /**
     * Schedule an entry for an activity; returns its id.
     */
    private function entry(Gathering $gathering, int $activityId, DateTime $start, string $title): int
    {
        $entries = $this->getTableLocator()->get('GatheringScheduledActivities');
        $entry = $entries->newEntity([
            'gathering_id' => $gathering->id,
            'gathering_activity_id' => $activityId,
            'start_datetime' => $start,
            'end_datetime' => $start->addHours(2),
            'has_end_time' => true,
            'display_title' => $title,
            'is_other' => false,
            'pre_register' => false,
            'created_by' => self::ADMIN_MEMBER_ID,
        ]);

        return (int)$entries->saveOrFail($entry)->id;
    }

    /**
     * Put a member on the gathering's staff; returns the staff id.
     */
    private function staff(Gathering $gathering, int $memberId, string $role): int
    {
        $staff = (new GatheringStaffService())->create((int)$gathering->id, [
            'member_id' => $memberId,
            'role' => $role,
            'is_steward' => false,
        ], self::ADMIN_MEMBER_ID);
        $this->assertFalse($staff->isNew(), json_encode($staff->getErrors()));

        return (int)$staff->id;
    }

    private function obligations(Gathering $gathering): SelectQuery
    {
        return $this->getTableLocator()->get('Reports.Obligations')->find()
            ->where(['Obligations.gathering_id' => $gathering->id, 'Obligations.trigger_id' => $this->trigger->id])
            ->orderBy(['Obligations.id' => 'ASC']);
    }

    private function obligationFor(Gathering $gathering): Obligation
    {
        /** @var \Reports\Model\Entity\Obligation $obligation */
        $obligation = $this->obligations($gathering)->contain(['Gatherings'])->firstOrFail();

        return $obligation;
    }

    /**
     * @return list<int>
     */
    private function openTodoIds(int $memberId): array
    {
        return array_map(
            fn($item) => (int)$item->id,
            (new ActionItemService())->getOpenItemsForMember($memberId, ReportTodos::ENTITY_TYPE),
        );
    }

    /**
     * @return list<int>
     */
    private function rapierOffices(): array
    {
        return [self::LOCAL_RAPIER_MARSHAL, self::REGIONAL_RAPIER_MARSHAL, self::KINGDOM_RAPIER_MARSHAL];
    }

    private function publishedForm(): int
    {
        $service = new FormVersionService();
        $departmentId = $this->getTableLocator()->get('Officers.Offices')->get(self::KINGDOM_RAPIER_MARSHAL)
            ->department_id;
        $form = $service->create(['name' => 'Trigger Test Report', 'department_id' => $departmentId]);
        $this->assertSame([], $service->saveDraft($form, $this->schema()));
        $this->assertSame([], $service->publish($form, 'First', self::ADMIN_MEMBER_ID));

        return (int)$form->id;
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function trigger(array $changes): Trigger
    {
        $triggers = $this->getTableLocator()->get('Reports.Triggers');
        $trigger = $triggers->newEntity($changes + [
            'granularity' => Trigger::GATHERING_ACTIVITY,
            'due_offset_days' => 14,
            'active' => true,
            'config' => [
                'activity_ids' => [self::STEEL_COMBAT],
                'default_office_ids' => $this->rapierOffices(),
            ],
        ]);
        $trigger->form_id = $this->formId;

        return $triggers->saveOrFail($trigger);
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function retrigger(array $changes): void
    {
        $this->trigger->patch($changes);
        $this->getTableLocator()->get('Reports.Triggers')->saveOrFail($this->trigger);
    }

    /**
     * A published catalog form filed under one rule.
     *
     * @param array<string, mixed> $rule
     */
    private function catalogForm(array $rule): Form
    {
        $service = new FormVersionService();
        $departmentId = $this->getTableLocator()->get('Officers.Offices')->get(self::KINGDOM_RAPIER_MARSHAL)
            ->department_id;
        $form = $service->create(['name' => 'Marshal Event Report', 'department_id' => $departmentId]);
        $this->assertSame([], $service->saveDraft($form, $this->schema()));
        [$settings, $errors] = (new CatalogSettings())->fromInput([
            'catalog_enabled' => true,
            'filing_rules' => [$rule],
            'anchor' => ['type' => 'office'],
        ] + CatalogSettings::of($form), null);
        $this->assertSame([], $errors, (string)json_encode($errors));
        $form->patch($settings, ['guard' => false]);
        $this->getTableLocator()->get('Reports.Forms')->saveOrFail($form);
        $this->assertSame([], $service->publish($form, 'First', self::ADMIN_MEMBER_ID));

        return $this->getTableLocator()->get('Reports.Forms')->get($form->id);
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        return ['sections' => [[
            'key' => 'main',
            'title' => 'Main',
            'fields' => [
                ['key' => 'event', 'type' => 'gathering', 'label' => 'Event'],
                ['key' => 'notes', 'type' => 'textarea', 'label' => 'Notes'],
            ],
        ]]];
    }

    private function identity(int $memberId): KmpIdentityInterface
    {
        /** @var \App\Model\Entity\Member $member */
        $member = $this->getTableLocator()->get('Members')->get($memberId);
        $member->setAuthorization(new AuthorizationService(new OrmResolver()));

        return $member;
    }

    private function switchReports(bool $on): void
    {
        $settings = $this->getTableLocator()->get('AppSettings');
        assert($settings instanceof AppSettingsTable);
        $settings->setAppSetting('Plugin.Reports.Active', $on ? 'yes' : 'no', null, true);
        Cache::clear('default');
        AppSettingsTable::clearRequestCaches();
    }

    private function seedTemplates(): void
    {
        require_once ROOT . '/config/Migrations/20261206030000_AddReportsScheduling.php';
        $environment = new Environment('reports-triggers-test', ['connection' => 'test']);
        (new AddReportsScheduling(20261206030000))->setAdapter($environment->getAdapter())->seedTemplates();
    }
}
