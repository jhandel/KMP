<?php
declare(strict_types=1);

namespace Reports\Test\TestCase\Services;

use AddReportsScheduling;
use App\KMP\KmpIdentityInterface;
use App\Model\Table\AppSettingsTable;
use App\Services\ActionItems\ActionItemService;
use App\Services\AuthorizationService;
use App\Test\TestCase\BaseTestCase;
use Authorization\Policy\OrmResolver;
use Cake\Cache\Cache;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Migrations\Migration\Environment;
use Officers\Services\OfficeContactAddress;
use ReflectionMethod;
use RemoveCommentFromReportReturnedEmail;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Schedule;
use Reports\Services\FormVersionService;
use Reports\Services\ReportGenerator;
use Reports\Services\ReportNotifier;
use Reports\Services\ReportPeriods;
use Reports\Services\ReportRecipients;
use Reports\Services\ReportSharing;
use Reports\Services\ReportTodoCompletionProvider;
use Reports\Services\ReportTodos;
use Reports\Services\SubmissionService;
use RuntimeException;

/**
 * The hourly generator (design section 8): which branches get a report, catch-up and repeat runs, warrant
 * periods, to-dos for the officer and the ER, and the open, reminder, overdue, submitted and digest emails.
 * Times are worked out from the schedule so the tests hold whatever day they run.
 */
class ReportGeneratorTest extends BaseTestCase
{
    private const LOCAL_SENESCHAL = 31;

    private const REGIONAL_SENESCHAL = 30;

    private const KINGDOM_SENESCHAL = 28;

    private const CENTRAL_REGION = 12;

    private const GLASLYN = 28;

    private const ELFSEA = 29;

    /** Local Seneschal of Elfsea. */
    private const ELFSEA_SENESCHAL = 2908;

    /** Regional Seneschal of Central Region. */
    private const CAROLINE = 2873;

    private const ELFSEA_ADDRESS = 'seneschal@elfsea.ansteorra.org';

    private ReportPeriods $periods;

    private Schedule $schedule;

    protected function setUp(): void
    {
        parent::setUp();
        $this->switchReports(true);
        $this->seedTemplates();
        $this->periods = new ReportPeriods();
        $this->schedule = $this->scheduleFor($this->publishedForm(), ['stand_in_policy' => 'no_one']);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Cache::clear('default');
        AppSettingsTable::clearRequestCaches();
    }

    public function testDoesNothingWhileReportsIsOff(): void
    {
        $this->switchReports(false);

        $stats = $this->generator()->run();

        $this->assertTrue($stats['skipped']);
        $this->assertSame([], $this->branchesWithReports());
    }

    public function testCreatesTheOpenedPeriodWhereTheOfficeIsHeldAndOnlyOnce(): void
    {
        $first = $this->generator()->run();
        $branches = $this->branchesWithReports();

        $this->assertContains(self::ELFSEA, $branches);
        $this->assertContains(self::TEST_BRANCH_STARGATE_ID, $branches);
        $this->assertNotContains(self::GLASLYN, $branches, 'Nobody may stand in, so an empty office is not due.');
        $this->assertSame(count($branches), $first['created']);
        $latest = $this->periods->latestOpened($this->schedule);
        $obligation = $this->obligationAt(self::ELFSEA);
        $this->assertSame($latest['period_start']->format('Y-m-d'), $obligation->period_start->format('Y-m-d'));
        $this->assertSame(Obligation::STATUS_OPEN, $obligation->status);

        $second = $this->generator()->run();
        $this->assertSame(0, $second['created']);
        $this->assertSame(0, $second['todos']);
        $this->assertSame($branches, $this->branchesWithReports());
    }

    public function testCatchesUpPeriodsThatOpenedWhileTheJobWasDown(): void
    {
        $this->backdateSchedule(DateTime::now()->subMonths(4));

        $this->generator()->run();

        // Monthly reports open once a month, so a 35-day catch-up window holds one or two of them.
        $count = $this->getTableLocator()->get('Reports.Obligations')->find()
            ->where(['schedule_id' => $this->schedule->id, 'branch_id' => self::ELFSEA])
            ->count();
        $expected = count($this->periods->openedSince($this->schedule, DateTime::now()->subDays(35)));
        $this->assertSame(max(1, $expected), $count);
    }

    public function testANewScheduleDoesNotStartWithAReportLongOverdue(): void
    {
        // Half-year periods starting three months ago: the last one ended about three months back and the
        // next opens about three months ahead.
        $anchor = (Date::now()->month + 8) % 12 + 1;
        $this->updateSchedule(['cadence' => 'half_yearly', 'period_anchor_month' => $anchor]);
        $latest = $this->periods->latestOpened($this->schedule);
        $this->assertNotNull($latest);
        $this->assertLessThan(DateTime::now()->subDays(35), $latest['due_at']);

        $this->generator()->run();

        $this->assertSame([], $this->branchesWithReports());
    }

    public function testAnEmptyRequiredOfficeIsDueWhenSomeoneMayStandIn(): void
    {
        $this->updateSchedule(['stand_in_policy' => 'upline_only']);

        $this->generator()->run();

        $this->assertContains(self::GLASLYN, $this->branchesWithReports());
    }

    public function testExcusedBranchesGetNoReportUntilTheExemptionEnds(): void
    {
        $exemptions = $this->getTableLocator()->get('Reports.ScheduleExemptions');
        $exemption = $exemptions->newEmptyEntity();
        $exemption->patch([
            'schedule_id' => $this->schedule->id,
            'branch_id' => self::ELFSEA,
            'reason' => 'Group is in abeyance',
            'until' => null,
        ], ['guard' => false]);
        $exemptions->saveOrFail($exemption);

        $this->generator()->run();
        $this->assertNotContains(self::ELFSEA, $this->branchesWithReports());

        $exemption->until = $this->periods->localDate(DateTime::now())->subDays(1);
        $exemptions->saveOrFail($exemption);
        $this->generator()->run();
        $this->assertContains(self::ELFSEA, $this->branchesWithReports());
    }

    public function testPerWarrantPeriodSchedulesFollowTheWarrantPeriods(): void
    {
        $today = Date::now();
        $warrantPeriodId = $this->warrantPeriod($today->subDays(40), $today->subDays(5));
        $this->updateSchedule(['cadence' => Schedule::PER_WARRANT_PERIOD]);
        $periods = new ReportPeriods();

        $this->generator($periods)->run();

        $obligation = $this->obligationAt(self::ELFSEA);
        $this->assertSame($warrantPeriodId, $obligation->warrant_period_id);
        $this->assertSame($today->subDays(40)->format('Y-m-d'), $obligation->period_start->format('Y-m-d'));
        $this->assertSame($today->subDays(5)->format('Y-m-d'), $obligation->period_end->format('Y-m-d'));

        // No warrant period is entered past it, so nothing further is due yet.
        $this->assertNull($periods->containing($this->schedule, $today->addYears(10)));
        $upcoming = $periods->upcoming($this->schedule);
        $this->assertSame(
            $today->subDays(5)->format('Y-m-d'),
            end($upcoming)['period_end']->format('Y-m-d'),
        );
    }

    public function testTheToDoGoesToTheOfficerAndTheErAndFollowsTheReport(): void
    {
        $this->appointEr(self::TEST_MEMBER_DEVON_ID, self::LOCAL_SENESCHAL, self::ELFSEA);
        $this->generator()->run();
        $obligation = $this->obligationAt(self::ELFSEA);
        $todos = new ReportTodos();
        $item = $todos->item((int)$obligation->id);
        $this->assertNotNull($item);
        $this->assertFalse($item->is_gating);
        $this->assertSame('Seneschal Test Report', $item->title);

        $this->assertContains($item->id, $this->openTodoIds(self::ELFSEA_SENESCHAL));
        $this->assertContains($item->id, $this->openTodoIds(self::TEST_MEMBER_DEVON_ID));
        $this->assertNotContains($item->id, $this->openTodoIds(self::TEST_MEMBER_BRYCE_ID));

        // Completing by hand is blocked until the report is in.
        $provider = new ReportTodoCompletionProvider();
        $officer = $this->identity(self::ELFSEA_SENESCHAL);
        $this->assertArrayHasKey('blockedReason', $provider->buildForm($item, $officer)->payload);
        $this->assertFalse($provider->validateCompletion($item)->success);
        // Complete sends whoever can file it to the report, and nobody else.
        $this->assertSame(
            '/reports/submissions/file/' . $obligation->id,
            $provider->buildForm($item, $officer)->completeUrl,
        );
        $this->assertNull($provider->buildForm($item, $this->identity(self::TEST_MEMBER_BRYCE_ID))->completeUrl);

        $notifier = new ReportNotifier(null, $this->periods, false);
        $service = new SubmissionService(null, null, $todos, $notifier);
        $submission = $service->forObligation($obligation);
        $this->assertSame([], $service->submit(
            $submission,
            ['newcomers' => '3'],
            $this->identity(self::TEST_MEMBER_DEVON_ID),
            'emergency_replacement',
        ));
        $item = $todos->item((int)$obligation->id);
        $this->assertSame('completed', $item->status);
        $this->assertTrue($provider->validateCompletion($item)->success);
        $this->assertSame([], $provider->buildForm($item, $officer)->payload);
        $this->assertNull($provider->buildForm($item, $officer)->completeUrl);

        // Filer, office and the office directly above hear about it; nobody further up (digest).
        $submitted = $this->sentTo($notifier, ReportNotifier::SUBMITTED);
        $this->assertContains(self::ELFSEA_ADDRESS, $submitted);
        $upline = (new OfficeContactAddress())->forSeat(self::REGIONAL_SENESCHAL, self::CENTRAL_REGION);
        if ($upline !== null) {
            $this->assertContains($upline, $submitted);
        }
        $kingdom = (new OfficeContactAddress())->forSeat(self::KINGDOM_SENESCHAL, self::KINGDOM_BRANCH_ID);
        if ($kingdom !== null && $kingdom !== $upline) {
            $this->assertNotContains($kingdom, $submitted);
        }
        $this->assertGreaterThanOrEqual(3, $this->getTableLocator()->get('Reports.SubmissionRecipients')->find()
            ->where(['submission_id' => $submission->id, 'event' => 'submitted'])->count());

        $service->returnToFiler($submission, $this->identity(self::CAROLINE), 'Please add the newcomer names.');
        $this->assertSame('open', $todos->item((int)$obligation->id)->status);
        $this->assertNotEmpty($this->sentTo($notifier, ReportNotifier::RETURNED));
    }

    public function testDisabledModuleHidesTasksAndPreventsTakingBackAFiledReport(): void
    {
        $this->generator()->run();
        $obligation = $this->obligationAt(self::ELFSEA);
        $todos = new ReportTodos();
        $item = $todos->item((int)$obligation->id);
        $this->assertNotNull($item);
        $this->switchReports(false);
        $this->assertNotContains($item->id, $this->openTodoIds(self::ELFSEA_SENESCHAL));
        $this->switchReports(true);
        $this->assertContains($item->id, $this->openTodoIds(self::ELFSEA_SENESCHAL));

        $service = new SubmissionService(todos: $todos);
        $report = $service->forObligation($obligation);
        $this->assertSame([], $service->submit(
            $report,
            ['newcomers' => '3'],
            $this->identity(self::ELFSEA_SENESCHAL),
            'officer',
        ));
        $this->switchReports(false);
        $items = new ActionItemService();
        $this->assertFalse($items->ownerIsMutable($item));
        $this->assertFalse($items->reopen((int)$item->id, self::ELFSEA_SENESCHAL, null, false)->success);
        $this->assertSame('completed', $todos->item((int)$obligation->id)->status);
        $this->assertSame(Obligation::STATUS_SUBMITTED, $this->obligationAt(self::ELFSEA)->status);
    }

    public function testOpenReminderAndOverdueNoticesGoOutOnceEach(): void
    {
        $this->updateSchedule(['reminder_days' => [3]]);
        $period = $this->periods->latestOpened($this->schedule);
        $label = ReportPeriods::label($period['period_start'], $period['period_end']);
        $opened = $period['opens_at']->addHours(1);
        $reminderDay = new DateTime(
            $period['due_on']->subDays(3)->format('Y-m-d') . ' 12:00:00',
            $this->periods->timezone(),
        );
        $overdue = $period['due_at']->addHours(1);

        $notifier = $this->notifier();
        $this->generator(null, $notifier)->run($opened);
        $this->assertSame([self::ELFSEA_ADDRESS], $this->noticesFor($notifier, ReportNotifier::OPEN, $label));

        $notifier = $this->notifier();
        $this->generator(null, $notifier)->run($opened->addHours(1));
        $this->assertSame([], $this->noticesFor($notifier, ReportNotifier::OPEN, $label));

        $notifier = $this->notifier();
        $this->generator(null, $notifier)->run(new DateTime($reminderDay->setTimezone('UTC')->format('Y-m-d H:i:s')));
        $reminders = array_values(array_filter(
            $notifier->sent(),
            fn($m) => $m['template'] === ReportNotifier::REMINDER && $m['vars']['periodLabel'] === $label
                && $m['vars']['branchName'] === 'Barony of Elfsea',
        ));
        $this->assertCount(1, $reminders);
        $this->assertSame('is due in 3 days', $reminders[0]['vars']['dueText']);
        $this->assertSame([3], $this->obligationAt(self::ELFSEA, $period)->reminders_sent);

        $notifier = $this->notifier();
        $this->generator(null, $notifier)->run($overdue);
        $expected = [self::ELFSEA_ADDRESS];
        $upline = (new OfficeContactAddress())->forSeat(self::REGIONAL_SENESCHAL, self::CENTRAL_REGION);
        if ($upline !== null && $upline !== self::ELFSEA_ADDRESS) {
            $expected[] = $upline;
        }
        $this->assertSame($expected, $this->noticesFor($notifier, ReportNotifier::OVERDUE, $label));
        $this->assertSame([], $this->noticesFor($notifier, ReportNotifier::REMINDER, $label));

        $notifier = $this->notifier();
        $this->generator(null, $notifier)->run($overdue->addHours(2));
        $this->assertSame([], $this->noticesFor($notifier, ReportNotifier::OVERDUE, $label));
    }

    public function testNoticeCandidateIsRecheckedAfterAnotherWorkerOrFilerActs(): void
    {
        $period = $this->periods->latestOpened($this->schedule);
        $now = $period['opens_at']->addHours(1);
        $this->generator()->run($now);
        $candidate = $this->obligationAt(self::ELFSEA, $period);
        // A second worker's earlier scan saw this as open, without a notice.
        $candidate->opened_notice_at = null;
        $notifier = $this->notifier();
        $worker = $this->generator(null, $notifier);
        $notices = new ReflectionMethod($worker, 'notices');
        $stats = ['todos' => 0, 'reminders' => 0, 'overdue' => 0];
        $notices->invokeArgs($worker, [$candidate, $now, &$stats]);
        $this->assertSame([], $notifier->sent());

        $this->getTableLocator()->get('Reports.Obligations')->updateAll(
            ['status' => Obligation::STATUS_EXCUSED, 'opened_notice_at' => null],
            ['id' => $candidate->id],
        );
        $notices->invokeArgs($worker, [$candidate, $now, &$stats]);
        $this->assertSame([], $notifier->sent());
        $this->assertNull($this->obligationAt(self::ELFSEA, $period)->opened_notice_at);
    }

    public function testQueueFailureLeavesNoticesAndDigestsRetryable(): void
    {
        $period = $this->periods->latestOpened($this->schedule);
        $opened = $period['opens_at']->addHours(1);
        $morning = new DateTime(
            $period['due_on']->addDays(1)->format('Y-m-d') . ' 09:00:00',
            $this->periods->timezone(),
        );
        $jobs = $this->getTableLocator()->get('Queue.QueuedJobs');
        $db = $jobs->getConnection();
        $savepoints = $db->isSavePointsEnabled();
        $db->enableSavePoints(true);
        $fail = static function (): void {
            throw new RuntimeException('Simulated queue failure');
        };
        $worker = new ReportGenerator($this->periods);
        try {
            $jobs->getEventManager()->on('Model.beforeSave', $fail);
            $worker->run($opened);
            $this->assertNull($this->obligationAt(self::ELFSEA, $period)->opened_notice_at);
            $jobs->getEventManager()->off('Model.beforeSave', $fail);
            $worker->run($opened);
            $this->assertNotNull($this->obligationAt(self::ELFSEA, $period)->opened_notice_at);

            $jobs->getEventManager()->on('Model.beforeSave', $fail);
            $worker->run($morning);
            $this->assertNull($this->obligationAt(self::ELFSEA, $period)->overdue_notice_at);
            $jobs->getEventManager()->off('Model.beforeSave', $fail);
            $this->assertGreaterThan(0, $worker->run($morning)['digests']);
            $this->assertNotNull($this->obligationAt(self::ELFSEA, $period)->overdue_notice_at);
            $queued = $jobs->find()->count();
            $this->assertSame(0, $worker->run($morning)['digests']);
            $this->assertSame($queued, $jobs->find()->count());
        } finally {
            $jobs->getEventManager()->off('Model.beforeSave', $fail);
            $db->enableSavePoints($savepoints);
        }
    }

    public function testTheDigestTellsOfficesFurtherUpOncePerDay(): void
    {
        $period = $this->periods->latestOpened($this->schedule);
        $this->generator()->run($period['opens_at']->addHours(1));
        // The morning after the due date, kingdom time.
        $morning = new DateTime(
            $period['due_on']->addDays(1)->format('Y-m-d') . ' 09:00:00',
            $this->periods->timezone(),
        );
        $morning = new DateTime($morning->setTimezone('UTC')->format('Y-m-d H:i:s'));

        $notifier = $this->notifier();
        $stats = $this->generator(null, $notifier)->run($morning);

        $this->assertGreaterThanOrEqual(1, $stats['digests']);
        $kingdom = (new OfficeContactAddress())->forSeat(self::KINGDOM_SENESCHAL, self::KINGDOM_BRANCH_ID);
        $digests = array_values(array_filter(
            $notifier->sent(),
            fn($m) => $m['template'] === ReportNotifier::DIGEST && $m['to'] === $kingdom,
        ));
        $this->assertCount(1, $digests);
        $this->assertGreaterThanOrEqual(1, $digests[0]['vars']['overdueCount']);
        $this->assertStringContainsString('Barony of Elfsea', $digests[0]['vars']['overdueText']);

        $again = $this->generator(null, $this->notifier())->run($morning->addHours(3));
        $this->assertSame(0, $again['digests']);
    }

    public function testAVacantOfficeAboveIsPassedOverSoSomeoneAboveIsTold(): void
    {
        // Nobody is Regional Seneschal above Stargate, and that office has no address of its own.
        $stargate = self::TEST_BRANCH_STARGATE_ID;
        $region = (int)$this->getTableLocator()->get('Branches')->get($stargate)->parent_id;
        ConnectionManager::get('test')->update(
            'officers_officers',
            ['status' => 'Expired', 'expires_on' => DateTime::now()->subDays(30)->format('Y-m-d H:i:s')],
            ['office_id' => self::REGIONAL_SENESCHAL, 'branch_id' => $region],
        );
        $addresses = new OfficeContactAddress();
        $this->assertNull($addresses->forSeat(self::REGIONAL_SENESCHAL, $region));
        $kingdom = $addresses->forSeat(self::KINGDOM_SENESCHAL, self::KINGDOM_BRANCH_ID);
        $this->assertNotNull($kingdom);

        $uplines = (new ReportRecipients())->uplines(self::LOCAL_SENESCHAL, $stargate);
        $regionalSeat = ['office_id' => self::REGIONAL_SENESCHAL, 'branch_id' => $region];
        $kingdomSeat = ['office_id' => self::KINGDOM_SENESCHAL, 'branch_id' => self::KINGDOM_BRANCH_ID];
        $this->assertSame([$regionalSeat, $kingdomSeat], $uplines['direct']);
        $this->assertNotContains($kingdomSeat, $uplines['higher'], 'It is not told twice, by the digest.');

        $this->generator()->run();
        $notifier = $this->notifier();
        $service = new SubmissionService(null, null, null, $notifier);
        $submission = $service->forObligation($this->obligationAt($stargate));
        $this->assertSame([], $service->submit(
            $submission,
            ['newcomers' => '3'],
            $this->identity(self::TEST_MEMBER_BRYCE_ID),
            'officer',
        ));

        $this->assertContains($kingdom, $this->sentTo($notifier, ReportNotifier::SUBMITTED));
        $emailed = $this->getTableLocator()->get('Reports.SubmissionRecipients')->find()
            ->where(['submission_id' => $submission->id, 'event' => 'submitted', 'reason' => 'upline'])
            ->all()
            ->combine('office_id', 'emailed')
            ->toArray();
        $this->assertSame([self::REGIONAL_SENESCHAL => false, self::KINGDOM_SENESCHAL => true], $emailed);

        // The overdue copy follows the same rule.
        $overdue = $this->notifier();
        $overdue->overdue($this->obligationAt($stargate));
        $this->assertContains($kingdom, $this->sentTo($overdue, ReportNotifier::OVERDUE));
    }

    public function testMembersToldGetTheSubmittedEmailAndNoEmailCarriesAnswers(): void
    {
        $this->generator()->run();
        $members = $this->getTableLocator()->get('Members');
        $agatha = $members->get(self::TEST_MEMBER_AGATHA_ID);
        $devon = $members->get(self::TEST_MEMBER_DEVON_ID);
        $filer = $this->identity(self::ELFSEA_SENESCHAL);
        $notifier = $this->notifier();
        $service = new SubmissionService(null, null, null, $notifier);
        $submission = $service->forObligation($this->obligationAt(self::ELFSEA));

        $this->assertSame([], $service->submit(
            $submission,
            ['newcomers' => '3'],
            $filer,
            'officer',
            null,
            null,
            [(int)$agatha->id],
        ));
        $this->assertContains($agatha->email_address, $this->sentTo($notifier, ReportNotifier::SUBMITTED));
        $this->assertNotContains($devon->email_address, $this->sentTo($notifier, ReportNotifier::SUBMITTED));

        // Told afterwards: the same message, straight away.
        $this->assertSame(ReportSharing::ADDED, $service->share($submission, (int)$devon->id, $filer));
        $this->assertContains($devon->email_address, $this->sentTo($notifier, ReportNotifier::SUBMITTED));

        $told = [];
        foreach ((new ReportSharing())->told((int)$submission->id) as $row) {
            if ($row['reason'] === ReportSharing::REASON_ADDED) {
                $told[$row['member_id']] = $row['emailed'];
            }
        }
        $this->assertSame([(int)$agatha->id => true, (int)$devon->id => true], $told);
        $this->assertSame(1, $this->getTableLocator()->get('Reports.SubmissionRecipients')->find()
            ->where(['submission_id' => $submission->id, 'event' => ReportSharing::EVENT_SHARED])
            ->count());

        // Every message says only that a report was filed, and links to it in KMP.
        $allowed = [
            'siteTitle', 'formName', 'periodLabel', 'officeName', 'branchName', 'dueDate', 'reportUrl',
            'submitterName', 'submittedOn', 'hasConfirmation', 'confirmation',
        ];
        $this->assertNotEmpty($notifier->sent());
        foreach ($notifier->sent() as $message) {
            $this->assertSame([], array_values(array_diff(array_keys($message['vars']), $allowed)));
            $this->assertStringContainsString(
                '/reports/submissions/view/' . $submission->id,
                (string)$message['vars']['reportUrl'],
            );
        }
    }

    public function testAReturnedReportIsEmailedWithoutWhatTheReviewerWrote(): void
    {
        $this->generator()->run();
        $notifier = $this->notifier();
        $service = new SubmissionService(null, null, null, $notifier);
        $submission = $service->forObligation($this->obligationAt(self::ELFSEA));
        $filer = $this->identity(self::ELFSEA_SENESCHAL);
        $this->assertSame([], $service->submit($submission, ['newcomers' => '3'], $filer, 'officer'));

        $comment = 'Count the newcomers again.';
        $service->returnToFiler($submission, $this->identity(self::ADMIN_MEMBER_ID), $comment);
        $returned = array_values(array_filter(
            $notifier->sent(),
            fn($message) => $message['template'] === ReportNotifier::RETURNED,
        ));
        $this->assertNotEmpty($returned, 'The filer and the office are told it was returned.');
        foreach ($returned as $message) {
            $this->assertArrayNotHasKey('comment', $message['vars']);
            $this->assertStringNotContainsString($comment, json_encode($message['vars'], JSON_THROW_ON_ERROR));
            $this->assertStringContainsString('/reports/submissions/', (string)$message['vars']['reportUrl']);
        }

        // The template has nowhere to put it, and the editor doesn't offer it.
        $template = $this->getTableLocator()->get('EmailTemplates')->find()
            ->where(['slug' => ReportNotifier::RETURNED])
            ->firstOrFail();
        foreach (['subject_template', 'html_template', 'text_template', 'available_vars', 'variables_schema'] as $field) {
            $this->assertStringNotContainsString(
                'comment',
                json_encode($template->get($field), JSON_THROW_ON_ERROR),
                $field,
            );
        }
        $this->assertStringContainsString('{{reportUrl}}', (string)$template->html_template);
    }

    public function testTheMailTemplatesAreInstalledOnce(): void
    {
        $this->seedTemplates();
        $templates = $this->getTableLocator()->get('EmailTemplates');
        $slugs = [
            ReportNotifier::OPEN,
            ReportNotifier::REMINDER,
            ReportNotifier::OVERDUE,
            ReportNotifier::SUBMITTED,
            ReportNotifier::RETURNED,
            ReportNotifier::DIGEST,
        ];
        foreach ($slugs as $slug) {
            $rows = $templates->find()->where(['slug' => $slug])->all()->toList();
            $this->assertCount(1, $rows, $slug);
            $this->assertTrue($rows[0]->is_active, $slug);
            $this->assertStringContainsString('{{', $rows[0]->subject_template, $slug);
        }
    }

    private function generator(?ReportPeriods $periods = null, ?ReportNotifier $notifier = null): ReportGenerator
    {
        $periods ??= $this->periods;

        return new ReportGenerator($periods, $notifier ?? new ReportNotifier(null, $periods, false));
    }

    private function notifier(): ReportNotifier
    {
        return new ReportNotifier(null, $this->periods, false);
    }

    /**
     * Addresses a template went to for this schedule's Elfsea report of one period.
     *
     * @return list<string>
     */
    private function noticesFor(ReportNotifier $notifier, string $template, string $label): array
    {
        return array_values(array_map(fn($m) => $m['to'], array_filter(
            $notifier->sent(),
            fn($m) => $m['template'] === $template && $m['vars']['periodLabel'] === $label
                && $m['vars']['branchName'] === 'Barony of Elfsea'
                && $m['vars']['formName'] === 'Seneschal Test Report',
        )));
    }

    /**
     * @return list<string>
     */
    private function sentTo(ReportNotifier $notifier, string $template): array
    {
        return array_values(array_map(
            fn($m) => $m['to'],
            array_filter($notifier->sent(), fn($m) => $m['template'] === $template),
        ));
    }

    /**
     * @return list<int>
     */
    private function branchesWithReports(): array
    {
        $ids = $this->getTableLocator()->get('Reports.Obligations')->find()
            ->select(['branch_id'])
            ->distinct(['branch_id'])
            ->where(['schedule_id' => $this->schedule->id])
            ->all()
            ->extract('branch_id')
            ->toList();
        $ids = array_map('intval', $ids);
        sort($ids);

        return $ids;
    }

    /**
     * @param array<string, mixed>|null $period A period from `ReportPeriods`, or the latest one.
     */
    private function obligationAt(int $branchId, ?array $period = null): Obligation
    {
        $query = $this->getTableLocator()->get('Reports.Obligations')->find()
            ->where(['schedule_id' => $this->schedule->id, 'branch_id' => $branchId])
            ->orderBy(['period_start' => 'DESC']);
        if ($period !== null) {
            $query->where(['period_start' => $period['period_start']]);
        }

        return $query->firstOrFail();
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

    private function publishedForm(): int
    {
        $service = new FormVersionService();
        $departmentId = $this->getTableLocator()->get('Officers.Offices')->get(self::LOCAL_SENESCHAL)->department_id;
        $form = $service->create(['name' => 'Seneschal Test Report', 'department_id' => $departmentId]);
        $this->assertSame([], $service->saveDraft($form, ['sections' => [[
            'key' => 'health',
            'title' => 'Group health',
            'fields' => [['key' => 'newcomers', 'type' => 'number', 'label' => 'Newcomers', 'required' => true]],
        ]]]));
        $this->assertSame([], $service->publish($form, 'First', self::ADMIN_MEMBER_ID));

        return (int)$form->id;
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function scheduleFor(int $formId, array $settings = []): Schedule
    {
        $schedules = $this->getTableLocator()->get('Reports.Schedules');
        $schedule = $schedules->newEntity($settings + [
            'office_id' => self::LOCAL_SENESCHAL,
            'cadence' => 'monthly',
            'due_offset_days' => 10,
            'todo_lead_days' => 14,
            'stand_in_policy' => 'upline_only',
            'upline_notice' => 'digest',
            'active' => true,
        ]);
        $schedule->form_id = $formId;
        $schedule->active = true;

        return $schedules->saveOrFail($schedule);
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function updateSchedule(array $changes): void
    {
        $this->schedule->patch($changes, ['guard' => false]);
        $this->getTableLocator()->get('Reports.Schedules')->saveOrFail($this->schedule);
    }

    private function backdateSchedule(DateTime $created): void
    {
        ConnectionManager::get('test')->update(
            'reports_schedules',
            ['created' => $created->format('Y-m-d H:i:s')],
            ['id' => $this->schedule->id],
        );
    }

    private function warrantPeriod(Date $start, Date $end): int
    {
        return (int)ConnectionManager::get('test')->insertQuery('warrant_periods', [
            'start_date' => $start->format('Y-m-d'),
            'end_date' => $end->format('Y-m-d'),
            'created' => DateTime::now()->format('Y-m-d H:i:s'),
        ])->epilog('RETURNING id')->execute()->fetchColumn(0);
    }

    private function appointEr(int $memberId, int $officeId, int $branchId): void
    {
        $now = DateTime::now();
        ConnectionManager::get('test')->insertQuery('officers_officers', [
            'member_id' => $memberId,
            'branch_id' => $branchId,
            'office_id' => $officeId,
            'status' => 'Current',
            'start_on' => $now->subMonths(6)->format('Y-m-d H:i:s'),
            'expires_on' => $now->addYears(1)->format('Y-m-d H:i:s'),
            'is_emergency_replacement' => true,
            'approver_id' => self::ADMIN_MEMBER_ID,
            'approval_date' => $now->format('Y-m-d H:i:s'),
            'created' => $now->format('Y-m-d H:i:s'),
        ], ['is_emergency_replacement' => 'boolean'])->execute();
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

    /**
     * The test seed replaces `email_templates`, so put the report templates back the way the migration does.
     */
    private function seedTemplates(): void
    {
        require_once ROOT . '/config/Migrations/20261206030000_AddReportsScheduling.php';
        $environment = new Environment('reports-scheduling-test', ['connection' => 'test']);
        (new AddReportsScheduling(20261206030000))->setAdapter($environment->getAdapter())->seedTemplates();
        require_once ROOT . '/config/Migrations/20261211010000_RemoveCommentFromReportReturnedEmail.php';
        (new RemoveCommentFromReportReturnedEmail(20261211010000))
            ->setAdapter($environment->getAdapter())
            ->rewrite();
    }
}
