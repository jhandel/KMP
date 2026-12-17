<?php
declare(strict_types=1);

namespace Reports\Test\TestCase\Controller;

use App\Model\Entity\ActionItem;
use App\Model\Table\AppSettingsTable;
use App\Services\ActionItems\ActionItemCompletionFormRegistry;
use App\Test\TestCase\Support\HttpIntegrationTestCase;
use Cake\Cache\Cache;
use Cake\I18n\DateTime;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Schedule;
use Reports\Model\Entity\Submission;
use Reports\Services\FormVersionService;
use Reports\Services\ObligationService;
use Reports\Services\ReportSharing;
use Reports\Services\ReportTodoCompletionProvider;
use Reports\Services\ReportTodos;
use Reports\Services\RetentionService;
use Reports\Services\SubmissionService;

/**
 * Filing, reading and reviewing reports, and the schedule editor.
 *
 * @uses \Reports\Controller\SubmissionsController
 * @uses \Reports\Controller\SchedulesController
 */
class SubmissionsControllerTest extends HttpIntegrationTestCase
{
    private const LOCAL_SENESCHAL = 31;

    private const ELFSEA = 29;

    /** Local Seneschal of Elfsea. */
    private const FILER = 2908;

    /** Regional Seneschal of Central Region, above Elfsea. */
    private const CAROLINE = 2873;

    private int $formId;

    private Schedule $schedule;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->switchReports(true);
        $this->formId = $this->publishedForm();
        $this->schedule = $this->scheduleFor($this->formId);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Cache::clear('default');
        AppSettingsTable::clearRequestCaches();
    }

    public function testMyReportsListsTheOpenReport(): void
    {
        $this->authenticateAsMember(self::FILER);
        $this->get('/reports/submissions/mine');

        $this->assertResponseOk();
        $this->assertResponseContains('Seneschal Test Report');
        $obligation = $this->getTableLocator()->get('Reports.Obligations')->find()
            ->where(['schedule_id' => $this->schedule->id, 'branch_id' => self::ELFSEA])
            ->firstOrFail();
        $this->assertResponseContains('/reports/submissions/file/' . $obligation->id);
    }

    public function testFilingRequiresStateEvenWhenAnswersAreValid(): void
    {
        $obligation = $this->obligation();
        $this->authenticateAsMember(self::FILER);
        $url = '/reports/submissions/file/' . $obligation->id;
        $this->get($url);
        $initial = $this->postedState();
        foreach (['save', 'submit'] as $intent) {
            foreach ([[], ['state' => ''], ['state' => ['bad']]] as $data) {
                $this->post($url, $data + ['intent' => $intent, 'answers' => ['newcomers' => '5']]);
                $this->assertResponseCode(409);
                $this->assertSame($initial, $this->postedState());
                $this->assertSame([], $this->submissionFor($obligation)->answers);
            }
        }
    }

    public function testDraftThenSubmit(): void
    {
        $obligation = $this->obligation();
        $this->authenticateAsMember(self::FILER);

        $this->get('/reports/submissions/file/' . $obligation->id);
        $this->assertResponseOk();
        $this->assertResponseContains('name="answers[newcomers]"');

        $this->post('/reports/submissions/file/' . $obligation->id, [
            'state' => $this->filingState($obligation),
            'intent' => 'save',
            'answers' => ['newcomers' => '2'],
        ]);
        $this->assertRedirect(['plugin' => 'Reports', 'controller' => 'Submissions', 'action' => 'file', $obligation->id]);

        $this->post('/reports/submissions/file/' . $obligation->id, [
            'state' => $this->filingState($obligation),
            'intent' => 'submit',
            'answers' => ['summary' => 'No newcomer count'],
        ]);
        $this->assertResponseOk();
        $this->assertResponseContains('id="report-errors"');
        $this->assertResponseContains('Newcomers: Answer this question to submit the report.');

        $this->post('/reports/submissions/file/' . $obligation->id, [
            'state' => $this->filingState($obligation),
            'intent' => 'submit',
            'answers' => ['newcomers' => '4', 'summary' => 'Quiet month', 'concerns' => 'A private matter'],
        ]);
        $submission = $this->submissionFor($obligation);
        $this->assertRedirect(['plugin' => 'Reports', 'controller' => 'Submissions', 'action' => 'view', $submission->id]);
        $this->assertSame(Submission::STATUS_SUBMITTED, $submission->status);
        $this->assertSame('officer', $submission->submitted_capacity);
    }

    public function testOthersCannotFile(): void
    {
        $obligation = $this->obligation();
        $this->authenticateAsMember(self::TEST_MEMBER_BRYCE_ID);

        $this->get('/reports/submissions/file/' . $obligation->id);

        $this->assertRedirectContains('/pages/unauthorized');
    }

    public function testFilerSeesSensitiveAnswersAndTheViewIsLogged(): void
    {
        $submission = $this->submitted();
        $this->authenticateAsMember(self::FILER);

        $this->get('/reports/submissions/view/' . $submission->id);

        $this->assertResponseOk();
        $this->assertResponseContains('A private matter');
        $this->assertRecordExists('reports_view_log', [
            'submission_id' => $submission->id,
            'member_id' => self::FILER,
            'showed_sensitive' => true,
        ]);
    }

    public function testUplineReadsWithoutSensitiveAnswersAndReturnsTheReport(): void
    {
        $submission = $this->submitted();
        $this->authenticateAsMember(self::CAROLINE);

        $this->get('/reports/submissions/view/' . $submission->id);
        $this->assertResponseOk();
        $this->assertResponseContains('Quiet month');
        $this->assertResponseNotContains('A private matter');
        $this->assertResponseContains('Sensitive answer withheld');
        $this->assertRecordNotExists('reports_view_log', ['submission_id' => $submission->id]);

        $this->post('/reports/submissions/return-report/' . $submission->id, ['comment' => '']);
        $this->assertFlashMessage('Say what needs changing before returning the report.', 'flash');

        $this->post('/reports/submissions/return-report/' . $submission->id, ['comment' => 'Add the demo date.']);
        $this->assertSame(Submission::STATUS_RETURNED, $this->submissionFor($this->obligation())->status);
    }

    public function testOutsidersCannotRead(): void
    {
        $submission = $this->submitted();
        $this->authenticateAsMember(self::TEST_MEMBER_BRYCE_ID);

        $this->get('/reports/submissions/view/' . $submission->id);

        $this->assertRedirectContains('/pages/unauthorized');
    }

    public function testScheduleEditorAddsAndRemovesSchedules(): void
    {
        $this->authenticateAsSuperUser();
        $this->get('/reports/schedules/add/' . $this->formId);
        $this->assertResponseOk();
        $this->assertResponseContains('name="office_id"');

        $this->post('/reports/schedules/add/' . $this->formId, [
            'office_id' => 30,
            'cadence' => 'quarterly',
            'period_anchor_month' => 1,
            'due_offset_days' => 15,
            'todo_lead_days' => 14,
            'reminder_days_text' => '',
            'stand_in_policy' => 'upline_only',
            'vacancy_grace_months' => 12,
            'starts_on' => '',
            'ends_on' => '',
            'active' => 1,
        ]);
        $this->assertRedirectContains('/reports/forms/view/' . $this->formId);
        $added = $this->getTableLocator()->get('Reports.Schedules')->find()
            ->where(['form_id' => $this->formId, 'office_id' => 30])
            ->firstOrFail();
        $this->assertSame('quarterly', $added->cadence);
        $this->assertNull($added->reminder_days, 'An empty reminders box means no extra reminders');

        $this->post('/reports/schedules/add/' . $this->formId, [
            'office_id' => self::LOCAL_SENESCHAL,
            'cadence' => 'monthly',
            'stand_in_policy' => 'upline_only',
        ]);
        $this->assertResponseOk();
        $this->assertResponseContains('This form already has a schedule for that office.');

        $this->post('/reports/schedules/delete/' . $added->id);
        $this->assertRedirectContains('/reports/forms/view/' . $this->formId);
        $this->assertRecordNotExists('reports_schedules', ['id' => $added->id]);
    }

    public function testWhenItsDueTabShowsPeriodsBranchesAndExcusedBranches(): void
    {
        $schedules = $this->getTableLocator()->get('Reports.Schedules');
        $this->schedule->reminder_days = [7];
        $schedules->saveOrFail($this->schedule);
        $this->authenticateAsSuperUser();

        $this->post('/reports/schedules/exempt/' . $this->schedule->id, [
            'branch_id' => self::ELFSEA,
            'reason' => 'Group is in abeyance',
            'until' => '',
        ]);
        $this->assertRedirectContains('/reports/forms/view/' . $this->formId);
        $exemption = $this->getTableLocator()->get('Reports.ScheduleExemptions')->find()
            ->where(['schedule_id' => $this->schedule->id, 'branch_id' => self::ELFSEA])
            ->firstOrFail();
        $this->assertNull($exemption->until);

        $this->get('/reports/forms/view/' . $this->formId);
        $this->assertResponseOk();
        $this->assertResponseContains('Next periods');
        $this->assertResponseContains('Open now');
        $this->assertResponseContains('Expected from');
        $this->assertResponseContains('Barony of Stargate');
        $this->assertResponseContains('Group is in abeyance');
        $this->assertResponseContains('for="exempt-' . $this->schedule->id . '-reason"');

        $this->post(
            ['plugin' => 'Reports', 'controller' => 'Schedules', 'action' => 'removeExemption', $exemption->id],
        );
        $this->assertRedirectContains('/reports/forms/view/' . $this->formId);
        $this->assertRecordNotExists('reports_schedule_exemptions', ['id' => $exemption->id]);

        $this->post('/reports/schedules/exempt/' . $this->schedule->id, ['branch_id' => self::ELFSEA, 'reason' => '']);
        $this->assertRecordNotExists('reports_schedule_exemptions', ['schedule_id' => $this->schedule->id]);
    }

    public function testMembersWhoCannotEditTheFormCannotExcuseBranches(): void
    {
        $this->authenticateAsMember(self::FILER);

        $this->post('/reports/schedules/exempt/' . $this->schedule->id, [
            'branch_id' => self::ELFSEA,
            'reason' => 'Skip us',
        ]);

        $this->assertRedirectContains('/pages/unauthorized');
        $this->assertRecordNotExists('reports_schedule_exemptions', ['schedule_id' => $this->schedule->id]);
    }

    public function testMembersWhoCannotEditTheFormCannotSchedule(): void
    {
        $this->authenticateAsMember(self::FILER);

        $this->get('/reports/schedules/add/' . $this->formId);

        $this->assertRedirectContains('/pages/unauthorized');
    }

    public function testAReplacementFilerNeverReceivesOrOverwritesWithheldSensitiveAnswers(): void
    {
        $submission = $this->submitted();
        $obligation = $this->obligation();
        $this->authenticateAsMember(self::CAROLINE);
        $this->post('/reports/submissions/return-report/' . $submission->id, ['comment' => 'Add the demo date.']);
        $this->assertSame(Submission::STATUS_RETURNED, $this->submissionFor($obligation)->status);

        // The filer leaves office, so the officer above may file for the empty seat; she still may not
        // read its sensitive answers.
        $this->vacateFilersOffice();
        $this->get('/reports/submissions/file/' . $obligation->id);
        $this->assertResponseOk();
        $this->assertResponseNotContains('A private matter');
        $this->assertResponseNotContains('name="answers[concerns]"');
        $this->assertResponseContains('A sensitive answer is saved here');
        $this->assertResponseContains('name="answers[summary]"');
        $this->assertRecordNotExists('reports_view_log', ['submission_id' => $submission->id]);

        // The recipients preview takes the same care with what she posts.
        $this->post('/reports/submissions/recipients/' . $submission->id, [
            'answers' => ['newcomers' => '5', 'concerns' => 'Overwritten'],
        ]);
        $this->assertResponseOk();
        $this->assertResponseNotContains('A private matter');

        $this->post('/reports/submissions/file/' . $obligation->id, [
            'state' => $this->filingState($obligation),
            'intent' => 'submit',
            'answers' => ['newcomers' => '5', 'summary' => 'Corrected', 'concerns' => 'Overwritten'],
        ]);
        $saved = $this->submissionFor($obligation);
        $this->assertRedirect(['plugin' => 'Reports', 'controller' => 'Submissions', 'action' => 'view', $saved->id]);
        $this->assertSame(Submission::STATUS_SUBMITTED, $saved->status);
        $this->assertSame(self::CAROLINE, $saved->submitted_by_member_id);
        $this->assertEquals(
            ['newcomers' => 5, 'summary' => 'Corrected', 'concerns' => 'A private matter'],
            $saved->answers,
        );

        // Being the report's filer now does not let her read what the first filer wrote.
        $this->get('/reports/submissions/view/' . $saved->id);
        $this->assertResponseOk();
        $this->assertResponseContains('Corrected');
        $this->assertResponseNotContains('A private matter');
        $this->assertResponseContains('Sensitive answer withheld');
        $this->assertRecordNotExists('reports_view_log', ['submission_id' => $saved->id]);
    }

    public function testTheFilerCorrectsTheirOwnSensitiveAnswerAndTheViewIsLogged(): void
    {
        $submission = $this->submitted();
        $obligation = $this->obligation();
        $this->authenticateAsMember(self::CAROLINE);
        $this->post('/reports/submissions/return-report/' . $submission->id, ['comment' => 'Add the demo date.']);

        $this->authenticateAsMember(self::FILER);
        $this->get('/reports/submissions/file/' . $obligation->id);
        $this->assertResponseOk();
        $this->assertResponseContains('A private matter');
        $this->assertResponseContains('name="answers[concerns]"');
        $this->assertRecordExists('reports_view_log', [
            'submission_id' => $submission->id,
            'member_id' => self::FILER,
            'showed_sensitive' => true,
        ]);

        $this->post('/reports/submissions/file/' . $obligation->id, [
            'state' => $this->filingState($obligation),
            'intent' => 'submit',
            'answers' => ['newcomers' => '4', 'summary' => 'Quiet month', 'concerns' => 'Settled now'],
        ]);
        $this->assertSame('Settled now', $this->submissionFor($obligation)->answers['concerns']);
    }

    public function testAStaleSaveIsRefusedAndWhatWasTypedStaysOnThePage(): void
    {
        $obligation = $this->obligation();
        $this->authenticateAsMember(self::FILER);
        $this->get('/reports/submissions/file/' . $obligation->id);
        $state = $this->postedState();

        // Someone else who can file saves the shared draft in the meantime.
        $recipient = $this->getTableLocator()->get('Members')->get(self::TEST_MEMBER_AGATHA_ID);
        (new SubmissionService())->saveDraft(
            $this->submissionFor($obligation),
            ['newcomers' => '9'],
            tell: [$recipient->id],
        );

        $this->post('/reports/submissions/file/' . $obligation->id, [
            'intent' => 'save',
            'tell_listed' => '1',
            'state' => $state,
            'answers' => ['newcomers' => '2', 'summary' => 'Typed before the page went stale'],
        ]);
        $this->assertResponseCode(409);
        $this->assertResponseContains('Someone else changed this report after you opened it');
        $this->assertResponseContains('Typed before the page went stale');
        $this->assertResponseContains((string)$recipient->public_id);
        $this->assertEquals(['newcomers' => 9], $this->submissionFor($obligation)->answers, 'Nothing was saved');

        // The page shown again carries the report as it is now; sending it again is a decision to replace it.
        $this->post('/reports/submissions/file/' . $obligation->id, [
            'intent' => 'save',
            'state' => $this->postedState(),
            'answers' => ['newcomers' => '2', 'summary' => 'Typed before the page went stale'],
        ]);
        $this->assertRedirect(['plugin' => 'Reports', 'controller' => 'Submissions', 'action' => 'file', $obligation->id]);
        $this->assertEquals(
            ['newcomers' => 2, 'summary' => 'Typed before the page went stale'],
            $this->submissionFor($obligation)->answers,
        );
    }

    public function testASecondSubmitOfTheSamePageChangesNothing(): void
    {
        $obligation = $this->obligation();
        $this->authenticateAsMember(self::FILER);
        $this->get('/reports/submissions/file/' . $obligation->id);
        $state = $this->postedState();
        $first = ['intent' => 'submit', 'state' => $state, 'answers' => ['newcomers' => '4', 'summary' => 'First']];

        $this->post('/reports/submissions/file/' . $obligation->id, $first);
        $submission = $this->submissionFor($obligation);
        $this->assertRedirect(['plugin' => 'Reports', 'controller' => 'Submissions', 'action' => 'view', $submission->id]);

        $this->post('/reports/submissions/file/' . $obligation->id, ['answers' => ['newcomers' => '7']] + $first);
        $this->assertRedirectContains('/pages/unauthorized', 'A submitted report is not open for filing');
        $this->assertEquals(['newcomers' => 4, 'summary' => 'First'], $this->submissionFor($obligation)->answers);
        $this->assertSame(1, $this->getTableLocator()->get('Reports.SubmissionRevisions')->find()
            ->where(['submission_id' => $submission->id])->count());
    }

    public function testNobodyFilesBeforeTheReportOpens(): void
    {
        $obligation = $this->obligation();
        $this->getTableLocator()->get('Reports.Obligations')->updateAll(
            ['opens_at' => DateTime::now()->addDays(3), 'status' => Obligation::STATUS_UPCOMING],
            ['id' => $obligation->id],
        );
        $this->authenticateAsMember(self::FILER);

        $this->get('/reports/submissions/file/' . $obligation->id);
        $this->assertRedirectContains('/pages/unauthorized');
        $this->post('/reports/submissions/file/' . $obligation->id, [
            'intent' => 'submit',
            'answers' => ['newcomers' => '4'],
        ]);
        $this->assertRedirectContains('/pages/unauthorized');
        $this->assertRecordNotExists('reports_submissions', ['obligation_id' => $obligation->id]);
    }

    public function testARemovedSectionIsNotAskedAgainWhenAReportIsReturned(): void
    {
        $submission = $this->submitted();
        $obligation = $this->obligation();
        $this->assertTrue((new RetentionService())->removeSection(
            $submission,
            'health',
            RetentionService::REASON_MANUAL,
            self::ADMIN_MEMBER_ID,
            'Filed in error',
        ));
        $this->authenticateAsMember(self::CAROLINE);
        $this->post('/reports/submissions/return-report/' . $submission->id, ['comment' => 'Check the rest.']);

        $this->authenticateAsMember(self::FILER);
        $this->get('/reports/submissions/file/' . $obligation->id);
        $this->assertResponseOk();
        $this->assertResponseContains('The answers in this section were removed');
        $this->assertResponseNotContains('name="answers[newcomers]"');
        $this->assertResponseNotContains('Quiet month');

        // Posting the removed questions anyway stores none of them, and the report can still be sent.
        $this->post('/reports/submissions/file/' . $obligation->id, [
            'state' => $this->filingState($obligation),
            'intent' => 'submit',
            'answers' => ['newcomers' => '8', 'summary' => 'Put back', 'concerns' => 'Put back'],
        ]);
        $saved = $this->submissionFor($obligation);
        $this->assertSame(Submission::STATUS_SUBMITTED, $saved->status);
        $this->assertSame([], (array)$saved->answers);
        foreach ($this->getTableLocator()->get('Reports.SubmissionRevisions')->find()->where(['submission_id' => $saved->id]) as $revision) {
            $this->assertSame([], array_intersect_key((array)$revision->answers, ['newcomers' => 1, 'summary' => 1, 'concerns' => 1]));
        }
        $this->assertRecordNotExists('reports_submission_references', ['submission_id' => $saved->id, 'field_key' => 'filer']);
    }

    public function testCompleteOnAReportToDoOpensTheReportAndOnlyFilingCompletesIt(): void
    {
        ActionItemCompletionFormRegistry::register('Reports', new ReportTodoCompletionProvider());
        $obligation = $this->obligation();
        $todos = new ReportTodos();
        $todos->materialize($obligation);
        $item = $todos->item((int)$obligation->id);
        $this->assertNotNull($item);
        $file = '/reports/submissions/file/' . $obligation->id;
        $status = fn(): string => (string)$todos->item((int)$obligation->id)->status;

        // The phone page is told where the to-do is completed.
        $this->authenticateAsMember(self::FILER);
        $this->get('/action-items/mobile-data');
        $this->assertResponseOk();
        $forms = [];
        foreach (json_decode((string)$this->_response->getBody(), true)['groups'] as $group) {
            foreach ($group['items'] as $row) {
                $forms[(int)$row['id']] = $row['completionForm'];
            }
        }
        $this->assertSame($file, $forms[(int)$item->id]['completeUrl'] ?? null);

        // Marking it complete by hand is refused, for its officer and for an admin alike.
        $this->post('/action-items/complete', ['id' => $item->id]);
        $this->assertFlashMessage('The report has not been submitted yet.', 'flash');
        $this->assertSame(ActionItem::STATUS_OPEN, $status());
        $this->authenticateAsSuperUser();
        $this->post('/action-items/complete', ['id' => $item->id]);
        $this->assertSame(ActionItem::STATUS_OPEN, $status());

        // On the To-Dos page, Complete is a link to the report instead of the "mark complete" pop-up.
        $this->authenticateAsMember(self::FILER);
        $this->configRequest(['headers' => ['Turbo-Frame' => 'action-items-grid-table']]);
        $this->get('/action-items/my-tasks-grid-data');
        $this->assertResponseOk();
        $this->assertResponseRegExp(
            '#<a href="' . preg_quote($file, '#') . '"[^>]*class="btn btn-sm btn-success"[^>]*>Complete</a>#',
        );
        $this->assertResponseNotContains('data-todo-id="' . $item->id . '"');
        unset($this->_request['headers']);

        // Filing the report is what completes it.
        $this->post($file, [
            'state' => $this->filingState($obligation),
            'intent' => 'submit',
            'answers' => ['newcomers' => '4', 'summary' => 'Quiet month', 'concerns' => 'A private matter'],
        ]);
        $this->assertRedirectContains('/reports/submissions/view/');
        $this->assertSame(ActionItem::STATUS_COMPLETED, $status());
    }

    public function testReopeningAFiledReportsToDoTakesTheReportBackForChanges(): void
    {
        ActionItemCompletionFormRegistry::register('Reports', new ReportTodoCompletionProvider());
        $obligation = $this->obligation();
        $todos = new ReportTodos();
        $todos->materialize($obligation);
        $item = $todos->item((int)$obligation->id);
        $this->assertNotNull($item);
        $file = '/reports/submissions/file/' . $obligation->id;
        $status = fn(): string => (string)$todos->item((int)$obligation->id)->status;
        $obligationStatus = fn(): string => (string)$this->getTableLocator()->get('Reports.Obligations')
            ->get($obligation->id)->status;
        $submission = $this->submitted();
        $members = $this->getTableLocator()->get('Members');
        (new SubmissionService())->share($submission, self::TEST_MEMBER_AGATHA_ID, $members->get(self::FILER));
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->get('/reports/submissions/view/' . $submission->id);
        $this->assertResponseOk();
        $this->assertSame(ActionItem::STATUS_COMPLETED, $status());

        // Someone who can't file the report can't take it back through its to-do, an admin included.
        $this->authenticateAsSuperUser();
        $this->post('/action-items/reopen', ['id' => $item->id]);
        $this->assertSame(ActionItem::STATUS_COMPLETED, $status());
        $this->assertSame(Submission::STATUS_SUBMITTED, $this->submissionFor($obligation)->status);

        // The filer reopens the to-do: the report is theirs to change again, and nobody is emailed.
        $this->authenticateAsMember(self::FILER);
        $this->post('/action-items/reopen', ['id' => $item->id]);
        $this->assertSame(ActionItem::STATUS_OPEN, $status());
        $this->assertSame(Obligation::STATUS_OPEN, $obligationStatus());
        $reopened = $this->submissionFor($obligation);
        $this->assertSame(Submission::STATUS_RETURNED, $reopened->status);
        $last = $this->getTableLocator()->get('Reports.SubmissionRevisions')->find()
            ->where(['submission_id' => $reopened->id])->orderBy(['revision' => 'DESC'])->firstOrFail();
        $this->assertSame('reopened', $last->action);
        $this->assertSame(self::FILER, (int)$last->actor_member_id);
        $this->assertRecordNotExists('reports_submission_recipients', [
            'submission_id' => $reopened->id,
            'event' => 'returned',
        ]);

        // Complete on the to-do now opens the report, with the answers that were filed.
        $this->configRequest(['headers' => ['Turbo-Frame' => 'action-items-grid-table']]);
        $this->get('/action-items/my-tasks-grid-data');
        $this->assertResponseOk();
        $this->assertResponseRegExp(
            '#<a href="' . preg_quote($file, '#') . '"[^>]*class="btn btn-sm btn-success"[^>]*>Complete</a>#',
        );
        unset($this->_request['headers']);
        $this->get($file);
        $this->assertResponseOk();
        $this->assertResponseContains('reopened this report to change it');
        $this->assertResponseContains('Quiet month');
        $this->get('/reports/submissions/mine');
        $this->assertResponseContains('Reopened to change');
        $this->assertResponseNotContains('Returned to you');

        // The member who was told can't read it until it is sent again.
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->get('/reports/submissions/view/' . $reopened->id);
        $this->assertRedirectContains('/pages/unauthorized');

        // Sending it again files it and completes the to-do.
        $this->authenticateAsMember(self::FILER);
        $this->post($file, [
            'state' => $this->filingState($obligation),
            'intent' => 'submit',
            'answers' => ['newcomers' => '5', 'summary' => 'Busier than first reported', 'concerns' => 'None'],
        ]);
        $this->assertRedirectContains('/reports/submissions/view/');
        $this->assertSame(Submission::STATUS_SUBMITTED, $this->submissionFor($obligation)->status);
        $this->assertSame(ActionItem::STATUS_COMPLETED, $status());
        $this->get('/reports/submissions/view/' . $reopened->id);
        $this->assertResponseContains('Reopened to change it');
    }

    public function testAnExcusedReportsToDoCantBeReopened(): void
    {
        ActionItemCompletionFormRegistry::register('Reports', new ReportTodoCompletionProvider());
        $obligation = $this->obligation();
        $todos = new ReportTodos();
        $todos->materialize($obligation);
        $item = $todos->item((int)$obligation->id);
        $this->assertNotNull($item);
        $this->assertTrue((new ObligationService())->excuse($obligation, self::CAROLINE, 'Office was vacant', $todos));
        $this->assertSame(ActionItem::STATUS_CANCELLED, (string)$todos->item((int)$obligation->id)->status);

        $this->authenticateAsMember(self::FILER);
        $this->post('/action-items/reopen', ['id' => $item->id]);
        $this->assertSame(ActionItem::STATUS_CANCELLED, (string)$todos->item((int)$obligation->id)->status);
    }

    public function testTheFilerChoosesMembersToTellAndTheyReadTheReport(): void
    {
        $obligation = $this->obligation();
        $file = '/reports/submissions/file/' . $obligation->id;
        $members = $this->getTableLocator()->get('Members');
        $agatha = $members->get(self::TEST_MEMBER_AGATHA_ID);
        $devon = $members->get(self::TEST_MEMBER_DEVON_ID);
        $sharing = new ReportSharing();

        $this->authenticateAsMember(self::FILER);
        $this->get($file);
        $this->assertResponseOk();
        $this->assertResponseContains('Tell other members');
        $this->assertResponseContains('name="tell_listed"');
        $this->assertResponseContains('Nobody else yet.');

        // The member search posts public ids. A draft keeps the list.
        $this->post($file, [
            'state' => $this->filingState($obligation),
            'intent' => 'save',
            'answers' => ['newcomers' => '2'],
            'tell_listed' => '1',
            'tell' => [$agatha->public_id, $devon->public_id],
        ]);
        $this->assertRedirectContains($file);
        $submission = $this->submissionFor($obligation);
        $this->assertSame([(int)$agatha->id, (int)$devon->id], $sharing->memberIds((int)$submission->id));
        $this->get($file);
        $this->assertResponseContains('name="tell[]" value="' . h($agatha->public_id) . '"');
        $this->assertResponseContains('aria-label="Remove ' . h($devon->sca_name) . '"');

        // A draft is not theirs to read yet.
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->get('/reports/submissions/view/' . $submission->id);
        $this->assertRedirectContains('/pages/unauthorized');

        // A submit that fails shows the list as posted; saving without the list leaves it alone.
        $this->authenticateAsMember(self::FILER);
        $this->post($file, [
            'state' => $this->filingState($obligation),
            'intent' => 'submit',
            'answers' => [],
            'tell_listed' => '1',
            'tell' => [$agatha->public_id],
        ]);
        $this->assertResponseOk();
        $this->assertResponseContains('name="tell[]" value="' . h($agatha->public_id) . '"');
        $this->assertResponseNotContains('name="tell[]" value="' . h($devon->public_id) . '"');
        $this->assertSame([(int)$agatha->id, (int)$devon->id], $sharing->memberIds((int)$submission->id));
        $this->post($file, [
            'state' => $this->filingState($obligation),
            'intent' => 'save',
            'answers' => ['newcomers' => '3'],
        ]);
        $this->assertSame([(int)$agatha->id, (int)$devon->id], $sharing->memberIds((int)$submission->id));

        $this->post($file, [
            'state' => $this->filingState($obligation),
            'intent' => 'submit',
            'answers' => ['newcomers' => '4', 'summary' => 'Quiet month', 'concerns' => 'A private matter'],
            'tell_listed' => '1',
            'tell' => [$agatha->public_id],
        ]);
        $this->assertRedirectContains('/reports/submissions/view/' . $submission->id);
        $this->assertSame([(int)$agatha->id], $sharing->memberIds((int)$submission->id));

        // The member told reads it, without sensitive answers and without the controls to pass it on.
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->get('/reports/submissions/view/' . $submission->id);
        $this->assertResponseOk();
        $this->assertResponseContains('Quiet month');
        $this->assertResponseNotContains('A private matter');
        $this->assertResponseContains('Who was told');
        $this->assertResponseContains('Members also told');
        $this->assertResponseNotContains('Tell another member');
        $this->assertResponseNotContains('/reports/submissions/unshare/');
        $this->configRequest(['headers' => ['Turbo-Frame' => 'reports-grid-table']]);
        $this->get('/reports/submissions/grid-data');
        $this->assertResponseOk();
        $this->assertResponseContains('/reports/submissions/view/' . $submission->id);
        unset($this->_request['headers']);
        $this->post('/reports/submissions/share/' . $submission->id, ['tell_member' => $devon->public_id]);
        $this->assertRedirectContains('/pages/unauthorized');

        $this->authenticateAsMember(self::TEST_MEMBER_DEVON_ID);
        $this->get('/reports/submissions/view/' . $submission->id);
        $this->assertRedirectContains('/pages/unauthorized');
    }

    public function testAfterItIsSubmittedTheFilerTellsAnotherMemberAndTakesThemOffAgain(): void
    {
        $submission = $this->submitted();
        $view = '/reports/submissions/view/' . $submission->id;
        $devon = $this->getTableLocator()->get('Members')->get(self::TEST_MEMBER_DEVON_ID);
        $sharing = new ReportSharing();

        $this->authenticateAsMember(self::FILER);
        $this->get($view);
        $this->assertResponseOk();
        $this->assertResponseContains('Who was told');
        $this->assertResponseContains('Tell another member');

        $this->post('/reports/submissions/share/' . $submission->id, ['tell_member' => 'no-such-member']);
        $this->assertFlashMessage('Choose a member from the list.', 'flash');
        $this->assertSame([], $sharing->memberIds((int)$submission->id));

        $this->post('/reports/submissions/share/' . $submission->id, ['tell_member' => $devon->public_id]);
        $this->assertRedirectContains($view);
        $this->assertFlashMessage(
            $devon->sca_name . ' was emailed that this report was filed, and can now read it.',
            'flash',
        );
        $this->assertSame([(int)$devon->id], $sharing->memberIds((int)$submission->id));
        $this->post('/reports/submissions/share/' . $submission->id, ['tell_member' => $devon->public_id]);
        $this->assertFlashMessage($devon->sca_name . ' was already told about this report.', 'flash');

        $this->get($view);
        $this->assertResponseContains('aria-label="Remove ' . h($devon->sca_name) . '"');

        $this->authenticateAsMember(self::TEST_MEMBER_DEVON_ID);
        $this->get($view);
        $this->assertResponseOk();
        $this->post('/reports/submissions/unshare/' . $submission->id, ['member_id' => $devon->id]);
        $this->assertRedirectContains('/pages/unauthorized');

        $this->authenticateAsMember(self::FILER);
        $this->post('/reports/submissions/unshare/' . $submission->id, ['member_id' => $devon->id]);
        $this->assertRedirectContains($view);
        $this->assertSame([], $sharing->memberIds((int)$submission->id));
        $this->authenticateAsMember(self::TEST_MEMBER_DEVON_ID);
        $this->get($view);
        $this->assertRedirectContains('/pages/unauthorized');
    }

    public function testAReportWhoseContentsWereRemovedCanNotBeReturnedOrChanged(): void
    {
        $submission = $this->submitted();
        $this->assertTrue((new RetentionService())->removeWhole(
            $submission,
            RetentionService::REASON_MANUAL,
            self::ADMIN_MEMBER_ID,
            'Filed in error',
        ));

        $this->authenticateAsMember(self::CAROLINE);
        $this->post('/reports/submissions/return-report/' . $submission->id, ['comment' => 'Send it again.']);
        $this->assertRedirectContains('/pages/unauthorized');

        $saved = $this->submissionFor($this->obligation());
        $this->assertSame(Submission::STATUS_SUBMITTED, $saved->status, 'The compliance record stays');
        $this->assertSame([], (array)$saved->answers);
        $this->assertNotNull($saved->submitted_at);
    }

    public function testEveryFilingProblemLinksToAControlThatTakesFocusAndNamesItsError(): void
    {
        $formId = $this->wideForm();
        $obligation = (new ObligationService())->ensureCurrent($this->scheduleFor($formId), self::ELFSEA);
        $this->assertNotNull($obligation);
        $this->authenticateAsMember(self::FILER);

        $this->post('/reports/submissions/file/' . $obligation->id, [
            'state' => $this->filingState($obligation),
            'intent' => 'submit',
            'answers' => [
                'kit' => [
                    ['item' => 'Loaner sword', 'count' => 'many', 'holder' => '999999999'],
                    ['item' => '', 'count' => '2'],
                ],
                'deputy' => '999999999',
            ],
        ]);

        $this->assertResponseOk();
        $document = new DOMDocument();
        // The page is HTML5, which libxml reports as unknown tags; they are not what this test is about.
        $before = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . (string)$this->_response->getBody());
        libxml_clear_errors();
        libxml_use_internal_errors($before);
        $xpath = new DOMXPath($document);
        $links = $xpath->query('//*[@id="report-errors"]//a');
        $this->assertNotFalse($links);
        $targets = [];
        foreach ($links as $link) {
            assert($link instanceof DOMElement);
            $targets[] = ltrim($link->getAttribute('href'), '#');
        }
        // One problem per question: the eight required questions plus the table.
        $this->assertCount(10, $targets, implode(', ', $targets));
        foreach ($targets as $id) {
            $control = $document->getElementById($id);
            $this->assertNotNull($control, "The summary links to #$id, which is not on the page");
            $this->assertContains($control->tagName, ['input', 'select', 'textarea', 'button'], "#$id can't take focus");
            $this->assertNotSame('hidden', $control->getAttribute('type'), "#$id is a hidden input");
            $this->assertFalse($control->hasAttribute('disabled'), "#$id is disabled");
            // The control, or the group it is in, points at an error message that is on the page.
            $described = trim($control->getAttribute('aria-describedby'));
            $errors = array_filter(
                $described === '' ? [] : explode(' ', $described),
                fn(string $ref): bool => str_ends_with($ref, '-error'),
            );
            $this->assertNotSame([], $errors, "#$id does not name its error message");
            foreach ($errors as $ref) {
                $message = $document->getElementById($ref);
                $this->assertNotNull($message, "#$id is described by #$ref, which is not on the page");
                $this->assertNotSame('', trim($message->textContent));
            }
        }
        // The first marked cell of the table is where its link goes, and that cell is marked invalid.
        $this->assertContains('report-kit-0-count', $targets);
        $this->assertSame('true', $document->getElementById('report-kit-0-count')->getAttribute('aria-invalid'));
        $this->assertSame('true', $document->getElementById('report-kit-0-holder-disp')->getAttribute('aria-invalid'));
        $this->assertStringContainsString(
            'not available any more',
            $document->getElementById('report-kit-0-holder-error')->textContent,
        );
        $this->assertSame('true', $document->getElementById('report-kit-1-item')->getAttribute('aria-invalid'));
        // Pickers and radio groups are marked where assistive technology reads it.
        $this->assertContains('report-deputy-disp', $targets);
        $this->assertSame('true', $document->getElementById('report-deputy-disp')->getAttribute('aria-invalid'));
        $this->assertContains('report-mood-0', $targets);
        $group = $xpath->query('//fieldset[@role="radiogroup"][@aria-labelledby="report-mood-legend"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $group);
        $this->assertSame('true', $group->getAttribute('aria-invalid'));
        $this->assertContains('report-home-pickers__home-disp', $targets);
    }

    public function testATableWithNoRowsLinksItsProblemToTheAddRowButton(): void
    {
        $formId = $this->wideForm();
        $obligation = (new ObligationService())->ensureCurrent($this->scheduleFor($formId), self::ELFSEA);
        $this->assertNotNull($obligation);
        $this->authenticateAsMember(self::FILER);

        $this->post('/reports/submissions/file/' . $obligation->id, [
            'state' => $this->filingState($obligation),
            'intent' => 'submit',
            'answers' => [],
        ]);

        $this->assertResponseOk();
        $this->assertResponseContains('href="#report-kit-add"');
        // The button names the table's problem when the link lands on it.
        $this->assertResponseRegExp('/<button[^>]*id="report-kit-add"[^>]*aria-describedby="report-kit-error"/');
        $this->assertResponseContains('id="report-kit-error"');
        // The summary is where focus starts on the page that reports the problems.
        $this->assertResponseRegExp('/<div[^>]*id="report-errors"[^>]*autofocus/');
    }

    /**
     * End the filer's appointment, leaving the office vacant.
     */
    private function vacateFilersOffice(): void
    {
        $ended = $this->getTableLocator()->get('Officers.Officers')->updateAll(
            ['status' => 'Released', 'expires_on' => DateTime::now()->subDays(1)->format('Y-m-d H:i:s')],
            ['member_id' => self::FILER, 'branch_id' => self::ELFSEA, 'status' => 'Current'],
        );
        $this->assertGreaterThan(0, $ended);
    }

    /**
     * The state token on the filing page just shown.
     */
    private function postedState(): string
    {
        $found = preg_match('/name="state" value="([0-9a-f]{64})"/', (string)$this->_response->getBody(), $match);
        $this->assertSame(1, $found, 'The filing page carries the state of the report it shows');

        return $match[1];
    }

    /**
     * A published form with one required question of every kind of control.
     */
    private function wideForm(): int
    {
        $service = new FormVersionService();
        $form = $service->create(['name' => 'Every Control Report']);
        $this->assertSame([], $service->saveDraft($form, ['sections' => [[
            'key' => 'all',
            'title' => 'Everything',
            'fields' => [
                ['key' => 'title', 'type' => 'text', 'label' => 'Title', 'required' => true],
                ['key' => 'mood', 'type' => 'radio', 'label' => 'Mood', 'options' => ['Good', 'Bad'], 'required' => true],
                ['key' => 'held', 'type' => 'yes_no', 'label' => 'Held a meeting', 'required' => true],
                ['key' => 'ready', 'type' => 'checklist', 'label' => 'Ready', 'options' => ['Tent', 'Gear'], 'required' => true],
                ['key' => 'deputy', 'type' => 'member', 'label' => 'Deputy', 'required' => true],
                ['key' => 'event', 'type' => 'gathering', 'label' => 'Event', 'required' => true],
                ['key' => 'home', 'type' => 'branch', 'label' => 'Home branch', 'required' => true],
                ['key' => 'seat', 'type' => 'office', 'label' => 'Office', 'required' => true],
                ['key' => 'sure', 'type' => 'attestation', 'statement' => 'This is accurate.'],
                [
                    'key' => 'kit',
                    'type' => 'table',
                    'label' => 'Loaner kit',
                    'required' => true,
                    'columns' => [
                        ['key' => 'item', 'type' => 'text', 'label' => 'Item', 'required' => true],
                        ['key' => 'count', 'type' => 'number', 'label' => 'Count'],
                        ['key' => 'holder', 'type' => 'member', 'label' => 'Holder'],
                    ],
                ],
            ],
        ]]]));
        $this->assertSame([], $service->publish($form, 'First', self::ADMIN_MEMBER_ID));

        return (int)$form->id;
    }

    private function publishedForm(): int
    {
        $service = new FormVersionService();
        $form = $service->create(['name' => 'Seneschal Test Report']);
        $this->assertSame([], $service->saveDraft($form, ['sections' => [[
            'key' => 'health',
            'title' => 'Group health',
            'fields' => [
                ['key' => 'filer', 'type' => 'data_block', 'label' => 'Filer details', 'source' => 'core.submitter'],
                ['key' => 'newcomers', 'type' => 'number', 'label' => 'Newcomers', 'required' => true],
                ['key' => 'summary', 'type' => 'textarea', 'label' => 'Summary'],
                ['key' => 'concerns', 'type' => 'textarea', 'label' => 'Concerns', 'sensitive' => true],
            ],
        ]]]));
        $this->assertSame([], $service->publish($form, 'First', self::ADMIN_MEMBER_ID));

        return (int)$form->id;
    }

    private function scheduleFor(int $formId): Schedule
    {
        $schedules = $this->getTableLocator()->get('Reports.Schedules');
        $schedule = $schedules->newEntity([
            'office_id' => self::LOCAL_SENESCHAL,
            'cadence' => 'monthly',
            'due_offset_days' => 10,
            'todo_lead_days' => 14,
            'stand_in_policy' => 'upline_only',
            'active' => true,
        ]);
        $schedule->form_id = $formId;

        return $schedules->saveOrFail($schedule);
    }

    private function obligation(): Obligation
    {
        $obligation = (new ObligationService())->ensureCurrent($this->schedule, self::ELFSEA);
        $this->assertNotNull($obligation);

        return $obligation;
    }

    private function filingState(Obligation $obligation): string
    {
        $service = new SubmissionService();

        return $service->stateToken($service->forObligation($obligation));
    }

    private function submissionFor(Obligation $obligation): Submission
    {
        /** @var \Reports\Model\Entity\Submission */
        return $this->getTableLocator()->get('Reports.Submissions')->find()
            ->where(['obligation_id' => $obligation->id])
            ->firstOrFail();
    }

    private function submitted(): Submission
    {
        $obligation = $this->obligation();
        $this->authenticateAsMember(self::FILER);
        $this->post('/reports/submissions/file/' . $obligation->id, [
            'state' => $this->filingState($obligation),
            'intent' => 'submit',
            'answers' => ['newcomers' => '4', 'summary' => 'Quiet month', 'concerns' => 'A private matter'],
        ]);
        $this->assertRedirectContains('/reports/submissions/view/');

        return $this->submissionFor($obligation);
    }

    private function switchReports(bool $on): void
    {
        $settings = $this->getTableLocator()->get('AppSettings');
        assert($settings instanceof AppSettingsTable);
        $settings->setAppSetting('Plugin.Reports.Active', $on ? 'yes' : 'no', null, true);
        Cache::clear('default');
        AppSettingsTable::clearRequestCaches();
    }
}
