<?php
declare(strict_types=1);

namespace Reports\Test\TestCase\Controller;

use App\Model\Table\AppSettingsTable;
use App\Test\TestCase\Support\HttpIntegrationTestCase;
use Cake\Cache\Cache;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Submission;
use Reports\Services\FormVersionService;

/**
 * Oversight pages: the compliance view and excusing, the reports grid and exports, manual removal, the
 * designer Retention tab and the officer roster's overdue badge.
 *
 * @uses \Reports\Controller\ObligationsController
 * @uses \Reports\Controller\SubmissionsController
 * @uses \Reports\Controller\FormsController
 */
class OversightControllerTest extends HttpIntegrationTestCase
{
    private const LOCAL_SENESCHAL = 31;

    private const ELFSEA = 29;

    /** Local Seneschal of Elfsea. */
    private const FILER = 2908;

    /** Regional Seneschal of Central Region, above Elfsea. */
    private const CAROLINE = 2873;

    /** A deputy with no office below theirs. */
    private const PAM = 2888;

    private int $formId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $settings = $this->getTableLocator()->get('AppSettings');
        assert($settings instanceof AppSettingsTable);
        $settings->setAppSetting('Plugin.Reports.Active', 'yes', null, true);
        Cache::clear('default');
        AppSettingsTable::clearRequestCaches();
        $this->formId = $this->publishedForm();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Cache::clear('default');
        AppSettingsTable::clearRequestCaches();
    }

    public function testComplianceViewIsForMembersWhoOverseeOffices(): void
    {
        $this->overdueObligation();

        $this->authenticateAsMember(self::CAROLINE);
        $this->get('/reports/obligations');
        $this->assertResponseOk();
        $this->assertResponseContains('Report Compliance');
        $this->assertResponseContains('report-compliance-grid');

        $this->configRequest(['headers' => ['Turbo-Frame' => 'report-compliance-grid-table']]);
        $this->get('/reports/obligations/grid-data');
        $this->assertResponseOk();
        $this->assertResponseContains('Oversight Test Report');
        $this->assertResponseContains('Overdue');
        $this->assertResponseContains('aria-label="Excuse Oversight Test Report, Barony of Elfsea"');

        $this->authenticateAsMember(self::PAM);
        $this->get('/reports/obligations');
        $this->assertRedirectContains('/pages/unauthorized');
    }

    public function testComplianceCsvExport(): void
    {
        $this->overdueObligation();
        $this->authenticateAsMember(self::CAROLINE);

        $this->get('/reports/obligations/grid-data?export=csv');

        $this->assertResponseOk();
        $this->assertContentType('text/csv');
        $this->assertResponseContains('Oversight Test Report');
        $this->assertResponseContains('Overdue');
    }

    public function testExcuseNeedsAReasonAndCanBeUndone(): void
    {
        $obligation = $this->overdueObligation();
        $this->authenticateAsMember(self::PAM);
        $this->post('/reports/obligations/excuse/' . $obligation->id, ['reason' => 'No group']);
        $this->assertRedirectContains('/pages/unauthorized');

        $this->authenticateAsMember(self::CAROLINE);
        $this->get('/reports/obligations/excuse/' . $obligation->id);
        $this->assertResponseOk();
        $this->assertResponseContains('Why isn\'t this report needed?');

        $this->post('/reports/obligations/excuse/' . $obligation->id, ['reason' => ' ']);
        $this->assertResponseOk();
        $this->assertResponseContains('aria-invalid="true"');
        $this->assertSame(Obligation::STATUS_OPEN, $this->reload($obligation)->status);

        $this->post('/reports/obligations/excuse/' . $obligation->id, ['reason' => 'Group went dormant']);
        $this->assertRedirectContains('/reports/obligations');
        $this->assertSame(Obligation::STATUS_EXCUSED, $this->reload($obligation)->status);
        $this->assertSame(self::CAROLINE, $this->reload($obligation)->excused_by);

        $this->post('/reports/obligations/reinstate/' . $obligation->id);
        $this->assertRedirectContains('/reports/obligations');
        $this->assertSame(Obligation::STATUS_OPEN, $this->reload($obligation)->status);
    }

    public function testAReturnedReportRemovedWholeIsListedAsRemovedWhileReturned(): void
    {
        $submission = $this->submitted();
        $obligation = $this->getTableLocator()->get('Reports.Obligations')->get($submission->obligation_id);
        $this->authenticateAsMember(self::CAROLINE);
        $this->post('/reports/submissions/return-report/' . $submission->id, ['comment' => 'Add the numbers.']);
        $this->assertSame(Obligation::STATUS_OPEN, $this->reload($obligation)->status);

        $this->authenticateAsSuperUser();
        $this->post('/reports/submissions/remove-data/' . $submission->id, [
            'part' => '',
            'reason' => 'Held private details',
        ]);
        $this->assertSame(Obligation::STATUS_REPORT_REMOVED, $this->reload($obligation)->status);

        // The officer above sees the exception with its explanation, and the report it came from.
        $this->authenticateAsMember(self::CAROLINE);
        $this->get('/reports/obligations');
        $this->assertResponseOk();
        $this->assertResponseContains('Removed while returned');
        $this->assertResponseContains('Nothing more can be filed for it, so it is not counted as overdue.');
        $this->get('/reports/submissions/view/' . $submission->id);
        $this->assertResponseOk();
        $this->assertResponseContains('Returned, then removed');
        $this->assertResponseContains('nothing more can be filed for it');
        $this->assertResponseNotContains('Returned to the filer');
        $this->get('/reports/submissions/export-answers?form_id=' . $this->formId);
        $this->assertResponseOk();
        $this->assertResponseContains('Returned, then removed');

        // The filer is not asked to continue a report that can't be sent.
        $this->authenticateAsMember(self::FILER);
        $this->get('/reports/submissions/mine');
        $this->assertResponseOk();
        $this->assertResponseNotContains('Returned to you');
        $this->get('/reports/submissions/view/' . $submission->id);
        $this->assertResponseOk();
        $this->assertResponseNotContains('Change and submit again');
        $this->get('/reports/submissions/file/' . $obligation->id);
        $this->assertRedirectContains('/pages/unauthorized');

        $this->authenticateAsMember(self::CAROLINE);
        $this->configRequest(['headers' => ['Turbo-Frame' => 'report-compliance-grid-table']]);
        $this->get('/reports/obligations/grid-data');
        $this->assertResponseOk();
        $this->assertResponseNotContains('Oversight Test Report', 'It is not in the overdue list');
        $this->get('/reports/obligations/grid-data?view_id=sys-compliance-removed');
        $this->assertResponseOk();
        $this->assertResponseContains('Oversight Test Report');
        $this->assertResponseContains('text-bg-dark">Removed while returned</span>');
        $this->assertResponseContains('View report');
        $this->assertResponseNotContains('aria-label="Excuse Oversight Test Report');
        $this->configRequest(['headers' => ['Turbo-Frame' => 'reports-grid-table']]);
        $this->get('/reports/submissions/grid-data');
        $this->assertResponseOk();
        $this->assertResponseContains('Returned, then removed');

        // The roster shows nothing overdue for the office.
        $this->authenticateAsSuperUser();
        $this->configRequest(['headers' => ['Turbo-Frame' => 'branch-officers-grid-table']]);
        $this->get(sprintf('/officers/officers/grid-data?branch_id=%d&view_id=sys-officers-current', self::ELFSEA));
        $this->assertResponseOk();
        $this->assertResponseNotContains('report overdue');
    }

    public function testUndoingAnExcuseSaysWhenTheReportCanNotBeExpectedAgain(): void
    {
        $submission = $this->submitted();
        $obligation = $this->getTableLocator()->get('Reports.Obligations')->get($submission->obligation_id);
        $this->authenticateAsMember(self::CAROLINE);
        $this->post('/reports/submissions/return-report/' . $submission->id, ['comment' => 'Add the numbers.']);
        $this->post('/reports/obligations/excuse/' . $obligation->id, ['reason' => 'Group went dormant']);
        $this->assertSame(Obligation::STATUS_EXCUSED, $this->reload($obligation)->status);
        $this->authenticateAsSuperUser();
        $this->post('/reports/submissions/remove-data/' . $submission->id, ['part' => '', 'reason' => 'Private']);
        $this->assertSame(Obligation::STATUS_EXCUSED, $this->reload($obligation)->status);

        $this->authenticateAsMember(self::CAROLINE);
        $this->post('/reports/obligations/reinstate/' . $obligation->id);

        $this->assertRedirectContains('/reports/obligations');
        $this->assertFlashMessage(
            'The excuse was undone. The report filed for it was removed while it was returned to its filer, '
            . 'so nothing more can be filed and it is listed as "Removed while returned".',
            'flash',
        );
        $this->assertSame(Obligation::STATUS_REPORT_REMOVED, $this->reload($obligation)->status);
    }

    public function testReportsGridAndAnswerExportLeaveOutSensitiveAnswers(): void
    {
        $this->submitted();
        $this->authenticateAsMember(self::CAROLINE);

        $this->get('/reports/submissions');
        $this->assertResponseOk();
        $this->assertResponseContains('reports-grid');
        $this->assertResponseContains('Download answers (CSV)');

        $this->configRequest(['headers' => ['Turbo-Frame' => 'reports-grid-table']]);
        $this->get('/reports/submissions/grid-data');
        $this->assertResponseOk();
        $this->assertResponseContains('Oversight Test Report');

        $this->get('/reports/submissions/export-answers?form_id=' . $this->formId);
        $this->assertResponseOk();
        $this->assertContentType('text/csv');
        $this->assertResponseContains('Summary');
        $this->assertResponseContains('Quiet month');
        $this->assertResponseNotContains('Concerns');
        $this->assertResponseNotContains('A private matter');
    }

    public function testRemovingReportDataNeedsThePermissionAndAReason(): void
    {
        $submission = $this->submitted();
        $this->authenticateAsMember(self::CAROLINE);
        $this->get('/reports/submissions/view/' . $submission->id);
        $this->assertResponseNotContains('Remove report data');
        $this->post('/reports/submissions/remove-data/' . $submission->id, ['part' => '', 'reason' => 'Mistake']);
        $this->assertRedirectContains('/pages/unauthorized');

        $this->authenticateAsSuperUser();
        $this->get('/reports/submissions/view/' . $submission->id);
        $this->assertResponseContains('Remove report data');
        $this->post('/reports/submissions/remove-data/' . $submission->id, ['part' => 'health', 'reason' => '']);
        $this->assertFlashMessage('Say why the data is being removed.', 'flash');
        $this->assertRecordNotExists('reports_submission_removals', ['submission_id' => $submission->id]);

        $this->post('/reports/submissions/remove-data/' . $submission->id, ['part' => '', 'reason' => 'Filed for the wrong group']);
        $this->assertRedirectContains('/reports/submissions/view/' . $submission->id);
        $this->get('/reports/submissions/view/' . $submission->id);
        $this->assertResponseContains('Only the record that this report was filed is kept.');
        $this->assertResponseNotContains('Quiet month');
    }

    public function testRetentionChangeShowsWhatItRemovesBeforeSaving(): void
    {
        $submission = $this->submitted();
        $this->getTableLocator()->get('Reports.Submissions')->updateAll(
            ['submitted_at' => new DateTime('-3 years')],
            ['id' => $submission->id],
        );
        $this->authenticateAsSuperUser();

        $this->get('/reports/forms/view/' . $this->formId);
        $this->assertResponseOk();
        $this->assertResponseContains('id="nav-retention"');
        $this->assertResponseContains('Whole report, in months');

        $this->post('/reports/forms/retention/' . $this->formId, ['report' => '12', 'sections' => ['health' => '']]);
        $this->assertResponseOk();
        $this->assertResponseContains('1 report would be removed');
        preg_match('/name="confirmed" value="([0-9a-f]{64})"/', (string)$this->_response->getBody(), $shown);
        $this->assertArrayHasKey(1, $shown);
        $this->assertNull($this->getTableLocator()->get('Reports.Forms')->get($this->formId)->retention);

        // An edited period requires a new confirmation even if the count happens to be the same.
        $this->post('/reports/forms/retention/' . $this->formId, ['report' => '1', 'confirmed' => $shown[1]]);
        $this->assertResponseOk();
        $this->assertResponseContains('1 report would be removed');
        $this->assertNull($this->getTableLocator()->get('Reports.Forms')->get($this->formId)->retention);

        $this->post('/reports/forms/retention/' . $this->formId, ['report' => '12', 'confirmed' => $shown[1]]);
        $this->assertRedirectContains('/reports/forms/view/' . $this->formId);
        $this->assertEquals(
            ['report' => 12, 'sections' => []],
            $this->getTableLocator()->get('Reports.Forms')->get($this->formId)->retention,
        );

        $this->post('/reports/forms/retention/' . $this->formId, ['report' => 'soon']);
        $this->assertResponseOk();
        $this->assertResponseContains('Enter a whole number of months');
    }

    public function testRetentionNeedsAGlobalGrant(): void
    {
        $this->authenticateAsMember(self::CAROLINE);

        $this->post('/reports/forms/retention/' . $this->formId, ['report' => '12']);

        $this->assertRedirectContains('/pages/unauthorized');
    }

    public function testOfficerRosterShowsOverdueReports(): void
    {
        $this->overdueObligation();
        $this->authenticateAsSuperUser();
        $this->configRequest(['headers' => ['Turbo-Frame' => 'branch-officers-grid-table']]);

        $this->get(sprintf('/officers/officers/grid-data?branch_id=%d&view_id=sys-officers-current', self::ELFSEA));

        $this->assertResponseOk();
        $this->assertResponseContains('1 report overdue');
    }

    private function publishedForm(): int
    {
        $service = new FormVersionService();
        $form = $service->create(['name' => 'Oversight Test Report']);
        $this->assertSame([], $service->saveDraft($form, ['sections' => [[
            'key' => 'health',
            'title' => 'Group health',
            'fields' => [
                ['key' => 'newcomers', 'type' => 'number', 'label' => 'Newcomers', 'required' => true],
                ['key' => 'summary', 'type' => 'textarea', 'label' => 'Summary'],
                ['key' => 'concerns', 'type' => 'textarea', 'label' => 'Concerns', 'sensitive' => true],
            ],
        ]]]));
        $this->assertSame([], $service->publish($form, 'First', self::ADMIN_MEMBER_ID));

        return (int)$form->id;
    }

    /**
     * An open report of the Elfsea seneschal that was due last month.
     */
    private function overdueObligation(): Obligation
    {
        $start = new Date('first day of -2 months');
        $obligations = $this->getTableLocator()->get('Reports.Obligations');
        $obligation = $obligations->newEmptyEntity();
        $obligation->patch([
            'form_id' => $this->formId,
            'office_id' => self::LOCAL_SENESCHAL,
            'branch_id' => self::ELFSEA,
            'period_start' => $start,
            'period_end' => $start->addMonths(1)->subDays(1),
            'opens_at' => new DateTime($start->addMonths(1)->format('Y-m-d')),
            'due_at' => new DateTime($start->addMonths(1)->addDays(10)->format('Y-m-d') . ' 23:59:00'),
            'status' => Obligation::STATUS_OPEN,
        ], ['guard' => false]);

        return $obligations->saveOrFail($obligation);
    }

    private function submitted(): Submission
    {
        $obligation = $this->overdueObligation();
        $this->authenticateAsMember(self::FILER);
        $this->get('/reports/submissions/file/' . $obligation->id);
        preg_match('/name="state" value="([0-9a-f]{64})"/', (string)$this->_response->getBody(), $state);
        $this->assertArrayHasKey(1, $state);
        $this->post('/reports/submissions/file/' . $obligation->id, [
            'state' => $state[1],
            'intent' => 'submit',
            'answers' => ['newcomers' => '4', 'summary' => 'Quiet month', 'concerns' => 'A private matter'],
        ]);
        $this->assertRedirectContains('/reports/submissions/view/');

        /** @var \Reports\Model\Entity\Submission */
        return $this->getTableLocator()->get('Reports.Submissions')->find()
            ->where(['obligation_id' => $obligation->id])
            ->firstOrFail();
    }

    private function reload(Obligation $obligation): Obligation
    {
        /** @var \Reports\Model\Entity\Obligation */
        return $this->getTableLocator()->get('Reports.Obligations')->get($obligation->id);
    }
}
