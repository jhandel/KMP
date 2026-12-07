<?php
declare(strict_types=1);

namespace Reports\Test\TestCase\Policy;

use App\KMP\KmpIdentityInterface;
use App\Services\AuthorizationService;
use App\Test\TestCase\BaseTestCase;
use Authorization\Policy\OrmResolver;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\DateTime;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Schedule;
use Reports\Model\Entity\Submission;
use Reports\Policy\SubmissionPolicy;
use Reports\Policy\SubmissionsTablePolicy;
use Reports\Services\DataBlocks;
use Reports\Services\DataBlockSnapshot;
use Reports\Services\FormVersionService;
use Reports\Services\ObligationService;
use Reports\Services\ReportEligibilityService;
use Reports\Services\ReportNotifier;
use Reports\Services\ReportSharing;
use Reports\Services\SubmissionAnswers;
use Reports\Services\SubmissionConflictException;
use Reports\Services\SubmissionService;

/**
 * Who files and who reads scheduled reports (design sections 9 and 11), over the seeded seneschal tree
 * (Ansteorra → Central Region → Barony of Elfsea, and Southern Region → Barony of Stargate) and a second
 * kingdom created here.
 */
class SubmissionPolicyTest extends BaseTestCase
{
    private const KINGDOM_SENESCHAL = 28;

    private const REGIONAL_SENESCHAL = 30;

    private const LOCAL_SENESCHAL = 31;

    /** Role granting "Manage Officers And Deputies Under Me" (Branch and Children). */
    private const OFFICER_MANAGEMENT_ROLE = 1118;

    private const ELFSEA = 29;

    private const GLASLYN = 28;

    /** Local Seneschal of Elfsea. */
    private const ELFSEA_SENESCHAL = 2908;

    /** Regional Seneschal of Central Region. */
    private const CAROLINE = 2873;

    /** Local Seneschal Deputy at Stargate. */
    private const PAM = 2888;

    private Schedule $schedule;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schedule = $this->scheduleFor($this->publishedForm(), self::LOCAL_SENESCHAL);
    }

    public function testOfficerAndEmergencyReplacementFile(): void
    {
        $obligation = $this->obligationAt(self::ELFSEA);
        $this->appoint(self::TEST_MEMBER_DEVON_ID, self::LOCAL_SENESCHAL, self::ELFSEA, er: true);

        $this->assertSame('officer', $this->capacity(self::ELFSEA_SENESCHAL, $obligation));
        $this->assertSame('emergency_replacement', $this->capacity(self::TEST_MEMBER_DEVON_ID, $obligation));
        $this->assertNull($this->capacity(self::CAROLINE, $obligation), 'Uplines only stand in for an empty office.');
        $this->assertNull($this->capacity(self::TEST_MEMBER_BRYCE_ID, $obligation));
    }

    public function testDeputyFilesOnlyWhenTheScheduleAllowsIt(): void
    {
        $obligation = $this->obligationAt(self::TEST_BRANCH_STARGATE_ID);
        $this->assertSame('officer', $this->capacity(self::TEST_MEMBER_BRYCE_ID, $obligation));
        $this->assertNull($this->capacity(self::PAM, $obligation));

        $this->updateSchedule(['allow_deputies' => true]);
        $this->assertSame('deputy', $this->capacity(self::PAM, $this->reload($obligation)));
    }

    public function testPastHolderFilesThePeriodTheyHeld(): void
    {
        $obligation = $this->obligationAt(self::ELFSEA);
        $this->appoint(
            self::TEST_MEMBER_AGATHA_ID,
            self::LOCAL_SENESCHAL,
            self::ELFSEA,
            start: DateTime::now()->subYears(2),
            expires: new DateTime($obligation->period_start->format('Y-m-d') . ' 12:00:00'),
        );

        $this->assertSame('past_holder', $this->capacity(self::TEST_MEMBER_AGATHA_ID, $obligation));
    }

    public function testStandInsFileOnlyWhileTheOfficeIsEmpty(): void
    {
        // Nobody holds Local Seneschal at Glaslyn, under Steppes, under Central Region.
        $obligation = $this->obligationAt(self::GLASLYN);
        $this->assertSame('upline', $this->capacity(self::CAROLINE, $obligation));
        $this->assertNull($this->capacity(self::TEST_MEMBER_BRYCE_ID, $obligation), 'Southern Region is not above Glaslyn.');
        $this->assertNull($this->capacity(self::TEST_MEMBER_AGATHA_ID, $obligation));

        $this->moveHome(self::TEST_MEMBER_AGATHA_ID, self::GLASLYN);
        $this->updateSchedule(['stand_in_policy' => 'any_member']);
        $this->assertSame('member', $this->capacity(self::TEST_MEMBER_AGATHA_ID, $this->reload($obligation)));
        $this->assertSame('upline', $this->capacity(self::CAROLINE, $this->reload($obligation)));

        $this->updateSchedule(['stand_in_policy' => 'no_one']);
        $this->assertNull($this->capacity(self::CAROLINE, $this->reload($obligation)));

        $this->updateSchedule(['stand_in_policy' => 'any_member']);
        $this->appoint(self::TEST_MEMBER_DEVON_ID, self::LOCAL_SENESCHAL, self::GLASLYN);
        $this->assertSame('officer', $this->capacity(self::TEST_MEMBER_DEVON_ID, $this->reload($obligation)));
        $this->assertNull($this->capacity(self::CAROLINE, $this->reload($obligation)));
        $this->assertNull($this->capacity(self::TEST_MEMBER_AGATHA_ID, $this->reload($obligation)));
    }

    public function testFileableOpensTheCurrentPeriodOnce(): void
    {
        $user = $this->identity(self::ELFSEA_SENESCHAL);
        $first = (new ReportEligibilityService())->fileable($user);
        $second = (new ReportEligibilityService())->fileable($user);

        $ours = array_values(array_filter($first, fn($row) => $row['obligation']->schedule_id === $this->schedule->id));
        $this->assertCount(1, $ours);
        $this->assertSame('officer', $ours[0]['capacity']);
        $this->assertSame(self::ELFSEA, $ours[0]['obligation']->branch_id);
        $this->assertSame(count($first), count($second));
        $this->assertSame(1, $this->getTableLocator()->get('Reports.Obligations')->find()
            ->where(['schedule_id' => $this->schedule->id, 'branch_id' => self::ELFSEA])->count());

        $again = (new ObligationService())->ensureCurrent($this->schedule, self::ELFSEA);
        $this->assertSame($ours[0]['obligation']->id, $again?->id);
    }

    public function testEveryLevelAboveTheOfficeReadsAndReviews(): void
    {
        $this->grantKingdomOfficerManagement();
        $submission = $this->submitted(self::ELFSEA, self::ELFSEA_SENESCHAL);
        $policy = new SubmissionPolicy();

        $filer = $this->identity(self::ELFSEA_SENESCHAL);
        $this->assertTrue($policy->canView($filer, $submission));
        $this->assertFalse($policy->canReturn($filer, $submission), 'Filers do not review their own report.');

        foreach ([self::CAROLINE, self::TEST_MEMBER_EIRIK_ID] as $memberId) {
            $upline = $this->identity($memberId);
            $this->assertTrue($policy->canView($upline, $submission), "Member $memberId reads it.");
            $this->assertTrue($policy->canReturn($upline, $submission), "Member $memberId can return it.");
            $this->assertTrue($policy->canMarkReviewed($upline, $submission));
        }

        foreach ([self::TEST_MEMBER_BRYCE_ID, self::PAM, self::TEST_MEMBER_AGATHA_ID] as $memberId) {
            $this->assertFalse($policy->canView($this->identity($memberId), $submission), "Member $memberId can't read it.");
        }

        $stargate = $this->submitted(self::TEST_BRANCH_STARGATE_ID, self::TEST_MEMBER_BRYCE_ID);
        $this->assertFalse($policy->canView($this->identity(self::CAROLINE), $stargate), 'Central Region does not read Southern reports.');
        $this->assertTrue($policy->canView($this->identity(self::TEST_MEMBER_EIRIK_ID), $stargate));
    }

    public function testListsFollowTheSameReaders(): void
    {
        $this->grantKingdomOfficerManagement();
        $elfsea = $this->submitted(self::ELFSEA, self::ELFSEA_SENESCHAL);
        $stargate = $this->submitted(self::TEST_BRANCH_STARGATE_ID, self::TEST_MEMBER_BRYCE_ID);

        $this->assertSame([$elfsea->id], $this->listed(self::CAROLINE, [$elfsea->id, $stargate->id]));
        $this->assertSame([$stargate->id], $this->listed(self::TEST_MEMBER_BRYCE_ID, [$elfsea->id, $stargate->id]));
        $this->assertSame(
            [$elfsea->id, $stargate->id],
            $this->listed(self::TEST_MEMBER_EIRIK_ID, [$elfsea->id, $stargate->id]),
        );
        $this->assertSame([], $this->listed(self::PAM, [$elfsea->id, $stargate->id]));
    }

    public function testAnotherKingdomIsSeparate(): void
    {
        $this->grantKingdomOfficerManagement();
        $branches = $this->getTableLocator()->get('Branches');
        $kingdom = $branches->newEmptyEntity();
        $kingdom->patch(['name' => 'Kingdom of Testmark', 'location' => 'Testmark', 'type' => 'Kingdom'], ['guard' => false]);
        $branches->saveOrFail($kingdom);
        $shire = $branches->newEmptyEntity();
        $shire->patch([
            'name' => 'Shire of Testholm',
            'location' => 'Testholm',
            'type' => 'Local Group',
            'parent_id' => $kingdom->id,
        ], ['guard' => false]);
        $branches->saveOrFail($shire);

        $kingdomOfficer = $this->appoint(self::TEST_MEMBER_AGATHA_ID, self::KINGDOM_SENESCHAL, $kingdom->id);
        $this->grantRole(self::TEST_MEMBER_AGATHA_ID, self::OFFICER_MANAGEMENT_ROLE, $kingdomOfficer, $kingdom->id);
        $this->appoint(self::TEST_MEMBER_DEVON_ID, self::LOCAL_SENESCHAL, $shire->id);

        $ours = $this->submitted(self::ELFSEA, self::ELFSEA_SENESCHAL);
        $theirs = $this->submitted($shire->id, self::TEST_MEMBER_DEVON_ID);
        $policy = new SubmissionPolicy();

        $agatha = $this->identity(self::TEST_MEMBER_AGATHA_ID);
        $this->assertTrue($policy->canView($agatha, $theirs));
        $this->assertTrue($policy->canReturn($agatha, $theirs));
        $this->assertFalse($policy->canView($agatha, $ours));
        $this->assertFalse($policy->canReturn($agatha, $ours));

        $eirik = $this->identity(self::TEST_MEMBER_EIRIK_ID);
        $this->assertTrue($policy->canView($eirik, $ours));
        $this->assertFalse($policy->canView($eirik, $theirs));
        $this->assertFalse($policy->canReturn($eirik, $theirs));

        $ids = [$ours->id, $theirs->id];
        $this->assertSame([$theirs->id], $this->listed(self::TEST_MEMBER_AGATHA_ID, $ids));
        $this->assertSame([$ours->id], $this->listed(self::TEST_MEMBER_EIRIK_ID, $ids));
    }

    public function testDraftsStayWithThePeopleWhoCanFileThem(): void
    {
        $obligation = $this->obligationAt(self::ELFSEA);
        $draft = (new SubmissionService())->forObligation($obligation);
        $policy = new SubmissionPolicy();

        $this->assertTrue($policy->canView($this->identity(self::ELFSEA_SENESCHAL), $draft));
        $this->assertTrue($policy->canFile($this->identity(self::ELFSEA_SENESCHAL), $draft));
        $this->assertFalse($policy->canView($this->identity(self::CAROLINE), $draft));
        $this->assertFalse($policy->canFile($this->identity(self::CAROLINE), $draft));
        $this->assertSame([], $this->listed(self::CAROLINE, [$draft->id]));
    }

    public function testSubmitReturnResubmitAndReviewKeepTheHistory(): void
    {
        $obligation = $this->obligationAt(self::ELFSEA);
        $service = new SubmissionService();
        $filer = $this->identity(self::ELFSEA_SENESCHAL);
        $reviewer = $this->identity(self::CAROLINE);
        $submission = $service->forObligation($obligation);
        $this->assertSame($submission->id, $service->forObligation($obligation)->id);

        $this->assertSame([], $service->saveDraft($submission, ['newcomers' => '3']));
        $this->assertSame(['newcomers' => 3], $submission->answers);
        $errors = $service->submit($submission, ['summary' => 'Quiet month'], $filer, 'officer');
        $this->assertArrayHasKey('newcomers', $errors);
        $this->assertSame(Submission::STATUS_DRAFT, $this->getTableLocator()->get('Reports.Submissions')->get($submission->id)->status);

        $this->assertSame([], $service->submit($submission, $this->answers(), $filer, 'officer'));
        $this->assertSame(Submission::STATUS_SUBMITTED, $submission->status);
        $this->assertSame(self::ELFSEA_SENESCHAL, $submission->submitted_by_member_id);
        $this->assertSame(992, $submission->officer_id);
        $this->assertSame(Obligation::STATUS_SUBMITTED, $this->reload($obligation)->status);
        $this->assertFalse((new SubmissionPolicy())->canFile($filer, $submission));

        $service->returnToFiler($submission, $reviewer, 'Add the demo date.');
        $this->assertSame(Submission::STATUS_RETURNED, $submission->status);
        $this->assertSame(Obligation::STATUS_OPEN, $this->reload($obligation)->status);
        $this->assertTrue((new SubmissionPolicy())->canFile($filer, $submission));

        $this->assertSame([], $service->submit($submission, ['summary' => 'Demo on 9 January'] + $this->answers(), $filer, 'officer'));
        $service->markReviewed($submission, $reviewer);
        $this->assertSame(self::CAROLINE, $submission->reviewed_by_member_id);

        $revisions = $this->getTableLocator()->get('Reports.SubmissionRevisions')->find()
            ->where(['submission_id' => $submission->id])
            ->orderBy(['revision' => 'ASC'])
            ->all()
            ->toList();
        $this->assertSame(
            ['submitted', 'returned', 'resubmitted', 'reviewed'],
            array_map(fn($r) => $r->action, $revisions),
        );
        $this->assertSame('Add the demo date.', $revisions[1]->comment);
        $this->assertSame('Demo on 9 January', $revisions[2]->answers['summary']);
        $this->assertNull($revisions[3]->answers);
    }

    public function testSensitiveAnswersStayWithTheFilerAndPermissionHolders(): void
    {
        $submission = $this->submitted(self::ELFSEA, self::ELFSEA_SENESCHAL);
        $schema = (new SubmissionService())->schemaOf($submission);
        $policy = new SubmissionPolicy();
        $answers = new SubmissionAnswers();

        $this->assertTrue($policy->canViewSensitive($this->identity(self::ELFSEA_SENESCHAL), $submission));
        $this->assertFalse($policy->canViewSensitive($this->identity(self::CAROLINE), $submission));
        $this->assertTrue($answers->hasSensitiveAnswers($schema, $submission->answers));

        $this->assertArrayNotHasKey('concerns', $answers->forExport($schema, $submission->answers));
        $this->assertArrayHasKey('summary', $answers->forExport($schema, $submission->answers));
        $this->assertStringNotContainsString('private matter', $answers->searchText($schema, $submission->answers));
        $this->assertStringContainsString('Quiet month', $answers->searchText($schema, $submission->answers));
        $this->assertArrayNotHasKey('concerns', $answers->visible($schema, $submission->answers, false));

        $withheld = $this->answerItem($answers->forReading($schema, $submission->answers, false), 'concerns');
        $this->assertTrue($withheld['withheld']);
        $this->assertNull($withheld['value']);
        $shown = $this->answerItem($answers->forReading($schema, $submission->answers, true), 'concerns');
        $this->assertSame('A private matter', $shown['value']);
    }

    public function testAMemberToldAboutAReportReadsItButCanNotPassItOn(): void
    {
        $submission = $this->submitted(self::ELFSEA, self::ELFSEA_SENESCHAL);
        $policy = new SubmissionPolicy();
        $service = new SubmissionService();
        $filer = $this->identity(self::ELFSEA_SENESCHAL);
        $agatha = self::TEST_MEMBER_AGATHA_ID;

        $this->assertFalse($policy->canView($this->identity($agatha), $submission));
        $this->assertTrue($policy->canShare($filer, $submission));
        $this->assertTrue($policy->canShare($this->identity(self::CAROLINE), $submission), 'The office above can.');
        $this->assertFalse($policy->canShare($this->identity($agatha), $submission));

        $this->assertSame(ReportSharing::ADDED, $service->share($submission, $agatha, $filer));
        $this->assertSame(ReportSharing::ALREADY, $service->share($submission, $agatha, $filer));

        $told = $this->identity($agatha);
        $this->assertTrue($policy->canView($told, $submission));
        $this->assertFalse($policy->canViewSensitive($told, $submission), 'Sensitive answers stay hidden.');
        $this->assertFalse($policy->canShare($told, $submission), 'A reader can\'t pass the report on.');
        $this->assertFalse($policy->canReturn($told, $submission));
        $this->assertFalse($policy->canFile($told, $submission));
        $this->assertSame([$submission->id], $this->listed($agatha, [$submission->id]));
        $this->assertFalse($policy->canView($this->identity(self::TEST_MEMBER_DEVON_ID), $submission));

        // Taking them off the list ends it.
        $this->assertTrue($service->unshare($submission, $agatha));
        $this->assertFalse($service->unshare($submission, $agatha));
        $this->assertFalse((new SubmissionPolicy())->canView($this->identity($agatha), $submission));
        $this->assertSame([], $this->listed($agatha, [$submission->id]));
    }

    public function testTheMembersToTellAreSavedWithTheReportAndReadItOnlyOnceItIsSubmitted(): void
    {
        $obligation = $this->obligationAt(self::ELFSEA);
        $service = new SubmissionService();
        $sharing = new ReportSharing();
        $submission = $service->forObligation($obligation);
        $filer = $this->identity(self::ELFSEA_SENESCHAL);
        $agatha = self::TEST_MEMBER_AGATHA_ID;
        $devon = self::TEST_MEMBER_DEVON_ID;

        // The member search posts public ids; unknown values, row ids and the filer are left out.
        $members = $this->getTableLocator()->get('Members');
        $publicId = fn(int $id): string => (string)$members->get($id)->public_id;
        $tell = $sharing->resolve(
            [
                $publicId($agatha),
                $publicId($devon),
                'no-such-member',
                $publicId($devon),
                (string)self::CAROLINE,
                $publicId(self::ELFSEA_SENESCHAL),
            ],
            self::ELFSEA_SENESCHAL,
        );
        $this->assertSame([$agatha, $devon], $tell);

        $this->assertSame([], $service->saveDraft($submission, $this->answers(), $filer, null, null, $tell));
        $this->assertSame([$agatha, $devon], $sharing->memberIds((int)$submission->id));
        $this->assertFalse((new SubmissionPolicy())->canView($this->identity($agatha), $submission), 'A draft is private.');
        $this->assertSame([], $this->listed($agatha, [$submission->id]));

        // A submit that is refused keeps the saved list; one that goes through saves the list sent with it.
        $this->assertNotSame([], $service->submit($submission, [], $filer, 'officer', null, null, [$agatha]));
        $this->assertSame([$agatha, $devon], $sharing->memberIds((int)$submission->id));
        $this->assertSame([], $service->submit($submission, $this->answers(), $filer, 'officer', null, null, [$agatha]));
        $this->assertSame([$agatha], $sharing->memberIds((int)$submission->id));
        $this->assertTrue((new SubmissionPolicy())->canView($this->identity($agatha), $submission));
        $this->assertFalse((new SubmissionPolicy())->canView($this->identity($devon), $submission));

        // A returned report is a working copy again: nobody told reads it, or is told, until it is sent again.
        $service->returnToFiler($submission, $this->identity(self::CAROLINE), 'Add the newcomer names.');
        $this->assertFalse((new SubmissionPolicy())->canView($this->identity($agatha), $submission));
        $this->assertSame([], $this->listed($agatha, [$submission->id]));
        $this->assertFalse((new SubmissionPolicy())->canShare($filer, $submission));
        $this->expectException(SubmissionConflictException::class);
        $service->share($submission, $devon, $filer);
    }

    public function testWhoeverHoldsAnOfficeTheReportWasSentToReadsIt(): void
    {
        $nobility = (int)$this->getTableLocator()->get('Officers.Offices')->find()
            ->where(['name' => 'Landed Nobility'])
            ->firstOrFail()
            ->id;
        $this->updateSchedule(['extra_recipients' => [['office_id' => $nobility, 'branch' => 'same_branch']]]);
        $agatha = self::TEST_MEMBER_AGATHA_ID;
        $devon = self::TEST_MEMBER_DEVON_ID;
        $this->appoint($agatha, $nobility, self::ELFSEA);
        $this->appoint($devon, $nobility, self::TEST_BRANCH_STARGATE_ID);

        $service = new SubmissionService(null, null, null, new ReportNotifier(null, null, false));
        $submission = $service->forObligation($this->obligationAt(self::ELFSEA));
        $this->assertSame(
            [],
            $service->submit($submission, $this->answers(), $this->identity(self::ELFSEA_SENESCHAL), 'officer'),
        );

        $recorded = $this->getTableLocator()->get('Reports.SubmissionRecipients')->find()
            ->where(['submission_id' => $submission->id, 'event' => 'submitted', 'office_id' => $nobility])
            ->all();
        $this->assertCount(1, $recorded, 'The office is recorded whether or not it has an address.');
        $this->assertSame(self::ELFSEA, (int)$recorded->first()->branch_id);
        $this->assertSame('extra', $recorded->first()->reason);

        $policy = new SubmissionPolicy();
        $baroness = $this->identity($agatha);
        $this->assertTrue($policy->canView($baroness, $submission));
        $this->assertFalse($policy->canViewSensitive($baroness, $submission));
        $this->assertFalse($policy->canShare($baroness, $submission));
        $this->assertFalse($policy->canReturn($baroness, $submission));
        $this->assertSame([$submission->id], $this->listed($agatha, [$submission->id]));

        // The same office at another branch was not sent this report.
        $this->assertFalse($policy->canView($this->identity($devon), $submission));
        $this->assertSame([], $this->listed($devon, [$submission->id]));
    }

    public function testDataBlocksHidePersonalDataAndKeepWhatWasFiled(): void
    {
        $submission = $this->submitted(self::ELFSEA, self::ELFSEA_SENESCHAL, snapshot: true);
        $schema = (new SubmissionService())->schemaOf($submission);
        $submission = $this->getTableLocator()->get('Reports.Submissions')
            ->get($submission->id, contain: ['SubmissionReferences', 'SubmissionValues']);

        $references = $submission->submission_references;
        $this->assertCount(1, $references);
        $this->assertSame('Members', $references[0]->entity_type);
        $this->assertSame(self::ELFSEA_SENESCHAL, $references[0]->entity_id);

        $blocks = new DataBlocks();
        $own = $blocks->forSubmission($schema, $submission, $this->identity(self::ELFSEA_SENESCHAL))['filer'];
        $this->assertTrue($own['as_filed']);
        $this->assertNotSame('Hidden', $own['rows'][0]['cells']['membership_number']);
        $this->assertEmpty($own['pii_hidden'] ?? false);

        $other = $blocks->forSubmission($schema, $submission, $this->identity(self::PAM))['filer'];
        $this->assertSame('Eiríkr of Birka', $other['rows'][0]['cells']['sca_name']);
        $this->assertSame('Hidden', $other['rows'][0]['cells']['legal_name']);
        $this->assertSame('Hidden', $other['rows'][0]['cells']['membership_number']);
        $this->assertTrue($other['pii_hidden']);
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        return ['sections' => [[
            'key' => 'health',
            'title' => 'Group health',
            'fields' => [
                ['key' => 'filer', 'type' => 'data_block', 'label' => 'Filer details', 'source' => 'core.submitter'],
                ['key' => 'newcomers', 'type' => 'number', 'label' => 'Newcomers', 'required' => true],
                ['key' => 'summary', 'type' => 'textarea', 'label' => 'Summary'],
                ['key' => 'concerns', 'type' => 'textarea', 'label' => 'Concerns', 'sensitive' => true],
            ],
        ]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function answers(): array
    {
        return ['newcomers' => '4', 'summary' => 'Quiet month', 'concerns' => 'A private matter'];
    }

    private function publishedForm(): int
    {
        $service = new FormVersionService();
        $departmentId = $this->getTableLocator()->get('Officers.Offices')->get(self::LOCAL_SENESCHAL)->department_id;
        $form = $service->create(['name' => 'Seneschal Test Report', 'department_id' => $departmentId]);
        $this->assertSame([], $service->saveDraft($form, $this->schema()));
        $this->assertSame([], $service->publish($form, 'First', self::ADMIN_MEMBER_ID));

        return (int)$form->id;
    }

    private function scheduleFor(int $formId, int $officeId): Schedule
    {
        $schedules = $this->getTableLocator()->get('Reports.Schedules');
        $schedule = $schedules->newEntity([
            'office_id' => $officeId,
            'cadence' => 'monthly',
            'due_offset_days' => 10,
            'todo_lead_days' => 14,
            'stand_in_policy' => 'upline_only',
            'active' => true,
        ]);
        $schedule->form_id = $formId;

        return $schedules->saveOrFail($schedule);
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function updateSchedule(array $changes): void
    {
        $schedules = $this->getTableLocator()->get('Reports.Schedules');
        $this->schedule->patch($changes, ['guard' => false]);
        $schedules->saveOrFail($this->schedule);
    }

    private function obligationAt(int $branchId): Obligation
    {
        $obligation = (new ObligationService())->ensureCurrent($this->schedule, $branchId);
        $this->assertNotNull($obligation);

        return $obligation;
    }

    private function reload(Obligation $obligation): Obligation
    {
        return $this->getTableLocator()->get('Reports.Obligations')->get($obligation->id);
    }

    private function capacity(int $memberId, Obligation $obligation): ?string
    {
        return (new ReportEligibilityService())->capacityFor($this->identity($memberId), $obligation);
    }

    /**
     * A submitted report at a branch, filed by a member.
     */
    private function submitted(int $branchId, int $memberId, bool $snapshot = false): Submission
    {
        $obligation = $this->obligationAt($branchId);
        $service = new SubmissionService(null, $snapshot ? new DataBlockSnapshot() : null);
        $submission = $service->forObligation($obligation);
        $this->assertSame([], $service->submit($submission, $this->answers(), $this->identity($memberId), 'officer'));

        return $submission;
    }

    /**
     * Which of the given reports a member's Reports list shows, by id.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    private function listed(int $memberId, array $ids): array
    {
        $query = $this->getTableLocator()->get('Reports.Submissions')->find()
            ->select(['Submissions.id'])
            ->where(['Submissions.id IN' => $ids])
            ->orderBy(['Submissions.id' => 'ASC']);

        return array_map(
            'intval',
            (new SubmissionsTablePolicy())->scopeIndex($this->identity($memberId), $query)
                ->all()
                ->extract('id')
                ->toList(),
        );
    }

    /**
     * @param list<array{title: string, items: list<array<string, mixed>>}> $sections
     * @return array<string, mixed>
     */
    private function answerItem(array $sections, string $key): array
    {
        foreach ($sections as $section) {
            foreach ($section['items'] as $item) {
                if (($item['field']['key'] ?? null) === $key) {
                    return $item;
                }
            }
        }
        $this->fail("No question $key.");
    }

    private function identity(int $memberId): KmpIdentityInterface
    {
        /** @var \App\Model\Entity\Member $member */
        $member = $this->getTableLocator()->get('Members')->get($memberId);
        $member->setAuthorization(new AuthorizationService(new OrmResolver()));

        return $member;
    }

    private function moveHome(int $memberId, int $branchId): void
    {
        ConnectionManager::get('test')->update('members', ['branch_id' => $branchId], ['id' => $memberId]);
    }

    /**
     * Give Eirik, Kingdom Seneschal, officer management under his office.
     */
    private function grantKingdomOfficerManagement(): void
    {
        $this->grantRole(self::TEST_MEMBER_EIRIK_ID, self::OFFICER_MANAGEMENT_ROLE, 952, self::KINGDOM_BRANCH_ID);
    }

    private function appoint(
        int $memberId,
        int $officeId,
        int $branchId,
        bool $er = false,
        ?DateTime $start = null,
        ?DateTime $expires = null,
    ): int {
        $now = DateTime::now();
        $expires ??= $now->addYears(1);

        return (int)ConnectionManager::get('test')->insertQuery('officers_officers', [
            'member_id' => $memberId,
            'branch_id' => $branchId,
            'office_id' => $officeId,
            'status' => $expires < $now ? 'Expired' : 'Current',
            'start_on' => ($start ?? $now->subMonths(6))->format('Y-m-d H:i:s'),
            'expires_on' => $expires->format('Y-m-d H:i:s'),
            'is_emergency_replacement' => $er,
            'approver_id' => self::ADMIN_MEMBER_ID,
            'approval_date' => $now->format('Y-m-d H:i:s'),
            'created' => $now->format('Y-m-d H:i:s'),
        ], ['is_emergency_replacement' => 'boolean'])->epilog('RETURNING id')->execute()->fetchColumn(0);
    }

    private function grantRole(int $memberId, int $roleId, int $officerId, int $branchId): void
    {
        $now = DateTime::now();
        ConnectionManager::get('test')->insert('member_roles', [
            'member_id' => $memberId,
            'role_id' => $roleId,
            'start_on' => $now->subMonths(6)->format('Y-m-d H:i:s'),
            'expires_on' => $now->addYears(1)->format('Y-m-d H:i:s'),
            'entity_type' => 'Officers.Officers',
            'entity_id' => $officerId,
            'branch_id' => $branchId,
            'approver_id' => self::ADMIN_MEMBER_ID,
            'created' => $now->format('Y-m-d H:i:s'),
        ]);
    }
}
