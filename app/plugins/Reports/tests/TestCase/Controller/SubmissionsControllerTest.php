<?php
declare(strict_types=1);

namespace Reports\Test\TestCase\Controller;

use App\Model\Table\AppSettingsTable;
use App\Test\TestCase\Support\HttpIntegrationTestCase;
use Cake\Cache\Cache;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Schedule;
use Reports\Model\Entity\Submission;
use Reports\Services\FormVersionService;
use Reports\Services\ObligationService;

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

    public function testDraftThenSubmit(): void
    {
        $obligation = $this->obligation();
        $this->authenticateAsMember(self::FILER);

        $this->get('/reports/submissions/file/' . $obligation->id);
        $this->assertResponseOk();
        $this->assertResponseContains('name="answers[newcomers]"');

        $this->post('/reports/submissions/file/' . $obligation->id, [
            'intent' => 'save',
            'answers' => ['newcomers' => '2'],
        ]);
        $this->assertRedirect(['plugin' => 'Reports', 'controller' => 'Submissions', 'action' => 'file', $obligation->id]);

        $this->post('/reports/submissions/file/' . $obligation->id, [
            'intent' => 'submit',
            'answers' => ['summary' => 'No newcomer count'],
        ]);
        $this->assertResponseOk();
        $this->assertResponseContains('id="report-errors"');
        $this->assertResponseContains('Newcomers: Answer this question to submit the report.');

        $this->post('/reports/submissions/file/' . $obligation->id, [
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
