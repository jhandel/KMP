<?php
declare(strict_types=1);

namespace Reports\Test\TestCase\Services;

use App\KMP\KmpIdentityInterface;
use App\Model\Entity\ActionItem;
use App\Model\Entity\Member;
use App\Model\Table\AppSettingsTable;
use App\Services\AuthorizationService;
use App\Test\TestCase\BaseTestCase;
use Authorization\Policy\OrmResolver;
use Cake\Cache\Cache;
use Cake\Database\Connection;
use Cake\Database\Exception\QueryException;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Reports\Model\Entity\Form;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Submission;
use Reports\Services\AnswerValidator;
use Reports\Services\Compliance;
use Reports\Services\DataBlockSnapshot;
use Reports\Services\FormVersionConflictException;
use Reports\Services\FormVersionService;
use Reports\Services\ObligationService;
use Reports\Services\ReportSharing;
use Reports\Services\ReportTodos;
use Reports\Services\RetentionService;
use Reports\Services\SubmissionConflictException;
use Reports\Services\SubmissionService;
use Throwable;

/**
 * A report keeps one consistent state when requests overlap or arrive late: a save or submit typed against
 * an older report is refused, one of two submits wins outright, an obligation that is excused, cancelled or
 * not open takes no answers, and data that was removed never comes back through a return and resubmission.
 * A report removed whole while it is returned leaves its obligation noted as removed, not overdue for good.
 */
class SubmissionIntegrityTest extends BaseTestCase
{
    private const LOCAL_SENESCHAL = 31;

    private const ELFSEA = 29;

    /** Local Seneschal of Elfsea. */
    private const FILER = 2908;

    /** Regional Seneschal of Central Region, above Elfsea. */
    private const CAROLINE = 2873;

    private Form $form;

    protected function setUp(): void
    {
        parent::setUp();
        $settings = $this->getTableLocator()->get('AppSettings');
        assert($settings instanceof AppSettingsTable);
        $settings->setAppSetting('Plugin.Reports.Active', 'yes', null, true);
        Cache::clear('default');
        AppSettingsTable::clearRequestCaches();
        $this->form = $this->publishedForm('Integrity Report');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Cache::clear('default');
        AppSettingsTable::clearRequestCaches();
    }

    public function testASaveTypedAgainstAnOlderReportIsRefused(): void
    {
        $service = new SubmissionService();
        $obligation = $this->obligation();
        $mine = $service->forObligation($obligation);
        $opened = $service->stateToken($mine);

        // Someone else who can file the same report saves it first.
        $theirs = $this->reload($mine);
        $this->assertSame([], (new SubmissionService())->saveDraft($theirs, ['newcomers' => '9']));

        try {
            $service->saveDraft($mine, ['newcomers' => '2', 'summary' => 'Mine'], null, $opened);
            $this->fail('A save typed against the older report went through');
        } catch (SubmissionConflictException $e) {
            $this->assertSame(SubmissionConflictException::CHANGED, $e->reason());
        }
        try {
            $service->submit($mine, ['newcomers' => '2'], $this->identity(self::FILER), 'officer', null, $opened);
            $this->fail('A submit typed against the older report went through');
        } catch (SubmissionConflictException $e) {
            $this->assertSame(SubmissionConflictException::CHANGED, $e->reason());
        }
        $saved = $this->reload($mine);
        $this->assertEquals(['newcomers' => 9], $saved->answers);
        $this->assertSame(Submission::STATUS_DRAFT, $saved->status);

        // The refusal left the service holding the report as it is now, so saving again is deliberate.
        $current = $service->stateToken($mine);
        $this->assertNotSame($opened, $current);
        $this->assertSame([], $service->saveDraft($mine, ['newcomers' => '2', 'summary' => 'Mine'], null, $current));
        $this->assertEquals(['newcomers' => 2, 'summary' => 'Mine'], $this->reload($mine)->answers);
        // Saving moved the token on; the one the service hands back is good for the next save.
        $this->assertNotSame($current, $service->stateToken($mine));
        $this->assertSame([], $service->saveDraft($mine, ['newcomers' => '3'], null, $service->stateToken($mine)));
    }

    public function testRecipientOnlyChangeInvalidatesAnOpenFilingPage(): void
    {
        $service = new SubmissionService();
        $mine = $service->forObligation($this->obligation());
        $opened = $service->stateToken($mine);
        $user = $this->identity(self::FILER);
        $this->assertSame([], (new SubmissionService())->saveDraft(
            $this->reload($mine),
            [],
            $user,
            tell: [self::CAROLINE],
        ));

        try {
            $service->submit($mine, ['newcomers' => '2'], $user, 'officer', token: $opened, tell: []);
            $this->fail('An older page replaced the recipients and submitted the report.');
        } catch (SubmissionConflictException $e) {
            $this->assertSame(SubmissionConflictException::CHANGED, $e->reason());
        }
        $this->assertSame([self::CAROLINE], (new ReportSharing())->memberIds((int)$mine->id));
        $this->assertSame(Submission::STATUS_DRAFT, $this->reload($mine)->status);
    }

    public function testOneOfTwoSubmitsWinsAndTheReportAgreesWithIt(): void
    {
        $obligation = $this->obligation();
        $first = (new SubmissionService())->forObligation($obligation);
        // A second request read the same draft before the first one submitted it.
        $second = $this->reload($first);
        $service = new SubmissionService(null, new DataBlockSnapshot());

        $this->assertSame([], $service->submit(
            $first,
            ['newcomers' => '4', 'summary' => 'The winner'],
            $this->identity(self::FILER),
            'officer',
        ));
        foreach (['submit', 'saveDraft'] as $late) {
            try {
                $late === 'submit'
                    ? $service->submit($second, ['newcomers' => '7', 'summary' => 'Late'], $this->identity(self::CAROLINE), 'upline')
                    : $service->saveDraft($second, ['newcomers' => '7', 'summary' => 'Late']);
                $this->fail("A late $late changed a submitted report");
            } catch (SubmissionConflictException $e) {
                $this->assertSame(SubmissionConflictException::STATE, $e->reason());
                $this->assertStringContainsString('already submitted', $e->getMessage());
            }
        }

        $saved = $this->reload($first);
        $this->assertSame(Submission::STATUS_SUBMITTED, $saved->status);
        $this->assertEquals(['newcomers' => 4, 'summary' => 'The winner'], $saved->answers);
        $this->assertSame(self::FILER, $saved->submitted_by_member_id);
        $this->assertSame('officer', $saved->submitted_capacity);
        $revisions = $this->getTableLocator()->get('Reports.SubmissionRevisions')->find()
            ->where(['submission_id' => $saved->id])->all()->toList();
        $this->assertCount(1, $revisions);
        $this->assertSame(self::FILER, $revisions[0]->actor_member_id);
        $this->assertEquals($saved->answers, $revisions[0]->answers);
        // The data block was saved for the winner, once.
        $filers = $this->getTableLocator()->get('Reports.SubmissionReferences')->find()
            ->where(['submission_id' => $saved->id, 'field_key' => 'filer'])->all()->toList();
        $this->assertCount(1, $filers);
        $this->assertSame(self::FILER, $filers[0]->entity_id);
        $after = $this->getTableLocator()->get('Reports.Obligations')->get($obligation->id);
        $this->assertSame(Obligation::STATUS_SUBMITTED, $after->status);
        $this->assertSame($saved->id, $after->submission_id);
        // The late request's copy of the report was brought up to date by the refusal.
        $this->assertSame(Submission::STATUS_SUBMITTED, $second->status);
    }

    public function testAReturnOrReviewOfAReportThatMovedOnIsRefused(): void
    {
        $submission = $this->submitted();
        $stale = $this->reload($submission);
        $service = new SubmissionService();
        $caroline = $this->identity(self::CAROLINE);

        $service->returnToFiler($submission, $caroline, 'Add the demo date.');
        foreach (['review', 'return'] as $late) {
            try {
                $late === 'review'
                    ? $service->markReviewed($stale, $caroline)
                    : $service->returnToFiler($stale, $caroline, 'Again.');
                $this->fail("A late $late changed a returned report");
            } catch (SubmissionConflictException $e) {
                $this->assertStringContainsString('no longer waiting for review', $e->getMessage());
            }
        }
        $saved = $this->reload($submission);
        $this->assertSame(Submission::STATUS_RETURNED, $saved->status);
        $this->assertNull($saved->reviewed_at);
        $this->assertSame(1, $this->getTableLocator()->get('Reports.SubmissionRevisions')->find()
            ->where(['submission_id' => $saved->id, 'action' => 'returned'])->count());

        // Marking reviewed twice records the first reviewer only.
        $service->submit($saved, ['newcomers' => '4'], $this->identity(self::FILER), 'officer');
        $again = $this->reload($saved);
        $service->markReviewed($saved, $caroline);
        try {
            $service->markReviewed($again, $this->identity(self::ADMIN_MEMBER_ID));
            $this->fail('A second review replaced the first');
        } catch (SubmissionConflictException $e) {
            $this->assertStringContainsString('already marked reviewed', $e->getMessage());
        }
        $this->assertSame(self::CAROLINE, $this->reload($saved)->reviewed_by_member_id);
    }

    public function testAnObligationThatIsNotOpenTakesNoAnswers(): void
    {
        $service = new SubmissionService();
        $obligations = $this->getTableLocator()->get('Reports.Obligations');
        $filer = $this->identity(self::FILER);
        $caroline = $this->identity(self::CAROLINE);

        $obligation = $this->obligation();
        $draft = $service->forObligation($obligation);
        $this->assertTrue($filer->checkCan('file', $obligation));

        // Excused while the filer had the page open.
        $this->assertTrue((new ObligationService())->excuse($obligation, self::CAROLINE, 'Group went dormant'));
        $this->refused($service, $draft, $filer, 'was excused', SubmissionConflictException::CLOSED);
        $this->assertFalse($filer->checkCan('file', $obligations->get($obligation->id)));

        // No longer expected.
        $obligations->updateAll(['status' => Obligation::STATUS_CANCELLED], ['id' => $obligation->id]);
        $this->refused($service, $draft, $filer, 'no longer expected', SubmissionConflictException::CLOSED);

        // Not open yet: nobody files, but the officer above can still excuse it.
        $opens = DateTime::now()->addDays(3);
        $obligations->updateAll(
            ['status' => Obligation::STATUS_UPCOMING, 'opens_at' => $opens, 'excused_reason' => null],
            ['id' => $obligation->id],
        );
        $upcoming = $obligations->get($obligation->id);
        $this->refused($service, $draft, $filer, 'can\'t be filed until', SubmissionConflictException::CLOSED);
        $this->assertFalse($filer->checkCan('file', $upcoming));
        $this->assertFalse($caroline->checkCan('file', $upcoming));
        $this->assertTrue($caroline->checkCan('excuse', $upcoming));
        // The moment it opens, it can be filed.
        $this->assertSame([], $service->saveDraft($draft, ['newcomers' => '1'], $filer, null, $opens));

        $this->assertSame(Submission::STATUS_DRAFT, $this->reload($draft)->status);
        $this->assertSame(0, $this->getTableLocator()->get('Reports.SubmissionRevisions')->find()
            ->where(['submission_id' => $draft->id])->count());
    }

    public function testRemovedAnswersStayRemovedThroughReturnSaveAndResubmission(): void
    {
        $service = new SubmissionService(null, new DataBlockSnapshot());
        $filer = $this->identity(self::FILER);
        $submission = $service->forObligation($this->obligation());
        $answers = ['newcomers' => '4', 'summary' => 'Quiet month', 'diagnosis' => 'Sprained ankle'];
        $this->assertSame([], $service->submit($submission, $answers, $filer, 'officer'));
        $this->assertRecordExists('reports_submission_references', ['submission_id' => $submission->id, 'field_key' => 'medical_block']);

        $retention = new RetentionService();
        $this->assertTrue($retention->removeSection(
            $submission,
            'medical',
            RetentionService::REASON_MANUAL,
            self::ADMIN_MEMBER_ID,
            'Not ours to keep',
        ));
        $this->assertSame(['medical'], $service->removedSections($submission));

        // Returned, saved and resubmitted with the removed answer posted again each time.
        $service->returnToFiler($submission, $this->identity(self::CAROLINE), 'Check the count.');
        $this->assertSame([], $service->saveDraft($submission, ['diagnosis' => 'Put back'] + $answers, $filer));
        $this->assertEquals(['newcomers' => 4, 'summary' => 'Quiet month'], $this->reload($submission)->answers);
        $this->assertArrayNotHasKey('diagnosis', $service->answersFor($submission, ['diagnosis' => 'Put back'], $filer));
        $this->assertSame([], $service->submit($submission, ['diagnosis' => 'Put back'] + $answers, $filer, 'officer'));

        $saved = $this->reload($submission);
        $this->assertSame(Submission::STATUS_SUBMITTED, $saved->status);
        $this->assertEquals(['newcomers' => 4, 'summary' => 'Quiet month'], $saved->answers);
        $revisions = $this->getTableLocator()->get('Reports.SubmissionRevisions')->find()
            ->where(['submission_id' => $saved->id])->all()->toList();
        $this->assertCount(3, $revisions, 'Submitted, returned and resubmitted');
        foreach ($revisions as $revision) {
            $this->assertArrayNotHasKey('diagnosis', (array)$revision->answers, $revision->action);
        }
        // The new snapshot leaves the removed section's block out and keeps the others.
        $this->assertRecordNotExists('reports_submission_references', ['submission_id' => $saved->id, 'field_key' => 'medical_block']);
        $this->assertRecordNotExists('reports_submission_values', ['submission_id' => $saved->id, 'field_key' => 'medical_block']);
        $this->assertRecordExists('reports_submission_references', ['submission_id' => $saved->id, 'field_key' => 'filer']);
        $this->assertSame(['medical'], array_keys($retention->removals((int)$saved->id)));
    }

    public function testAReportRemovedWholeCanNotBeChangedReturnedOrReviewed(): void
    {
        $submission = $this->submitted(['newcomers' => '4', 'summary' => 'Quiet month']);
        $obligationId = (int)$submission->obligation_id;
        $service = new SubmissionService(null, new DataBlockSnapshot());
        $caroline = $this->identity(self::CAROLINE);
        $filedAt = $this->reload($submission)->submitted_at;

        // A reviewer returns it in one request while it is removed in another; the removal comes first.
        $stale = $this->reload($submission);
        $this->assertTrue((new RetentionService())->removeWhole(
            $submission,
            RetentionService::REASON_MANUAL,
            self::ADMIN_MEMBER_ID,
            'Filed in error',
        ));
        foreach (['return', 'review', 'save', 'submit'] as $late) {
            try {
                match ($late) {
                    'return' => $service->returnToFiler($stale, $caroline, 'Send it again.'),
                    'review' => $service->markReviewed($stale, $caroline),
                    'save' => $service->saveDraft($stale, ['summary' => 'Back again']),
                    'submit' => $service->submit($stale, ['newcomers' => '4'], $this->identity(self::FILER), 'officer'),
                };
                $this->fail("A $late went through on a report whose contents were removed");
            } catch (SubmissionConflictException $e) {
                $this->assertStringContainsString('contents were removed', $e->getMessage(), $late);
            }
        }
        $this->assertFalse($caroline->checkCan('return', $this->reload($submission)));
        $this->assertFalse($this->identity(self::FILER)->checkCan('file', $this->reload($submission)));

        // What stays is the compliance record: who filed, when, for which office and period.
        $bare = $this->reload($submission);
        $this->assertSame([], (array)$bare->answers);
        $this->assertSame(Submission::STATUS_SUBMITTED, $bare->status);
        $this->assertSame(self::FILER, $bare->submitted_by_member_id);
        $this->assertEquals($filedAt, $bare->submitted_at);
        $this->assertSame(Obligation::STATUS_SUBMITTED, $this->getTableLocator()->get('Reports.Obligations')
            ->get($obligationId)->status);
        foreach (['reports_submission_revisions', 'reports_submission_values', 'reports_submission_references'] as $table) {
            $this->assertRecordNotExists($table, ['submission_id' => $bare->id]);
        }
    }

    public function testWithheldAnswersAndWhatDependsOnThemAreKept(): void
    {
        $service = new SubmissionService();
        $filer = $this->identity(self::FILER);
        $caroline = $this->identity(self::CAROLINE);
        $submission = $service->forObligation($this->obligation());
        $answers = ['newcomers' => '4', 'concerns' => 'A private matter', 'followup' => 'Call the family'];

        // A draft is shared by the people who can file it, so nothing is withheld yet.
        $this->assertSame([], $service->saveDraft($submission, $answers, $caroline));
        $this->assertSame([], $service->withheldKeys($submission, $caroline));
        $this->assertSame([], $service->submit($submission, $answers, $filer, 'officer'));
        $service->returnToFiler($submission, $caroline, 'Check the count.');

        // The filer still reads and changes their own answer; the officer above does not.
        $this->assertSame([], $service->withheldKeys($submission, $filer));
        $this->assertSame(['concerns'], $service->withheldKeys($submission, $caroline));
        $this->assertSame(['followup'], $service->dependentKeys($submission, ['concerns']));
        $posted = ['newcomers' => '5', 'concerns' => '', 'followup' => 'Overwritten', 'summary' => 'Corrected'];
        $this->assertEquals(
            ['newcomers' => 5, 'summary' => 'Corrected', 'concerns' => 'A private matter', 'followup' => 'Call the family'],
            $service->answersFor($submission, $posted, $caroline),
        );
        $this->assertSame([], $service->saveDraft($submission, $posted, $caroline));
        $this->assertSame('A private matter', $this->reload($submission)->answers['concerns']);
        $this->assertSame([], $service->submit($submission, $posted, $caroline, 'upline'));

        $saved = $this->reload($submission);
        $this->assertEquals(
            ['newcomers' => 5, 'summary' => 'Corrected', 'concerns' => 'A private matter', 'followup' => 'Call the family'],
            $saved->answers,
        );
        $this->assertSame(self::CAROLINE, $saved->submitted_by_member_id);
        // Filing the report did not make its sensitive answers hers to read, now or if it comes back again.
        $this->assertFalse($caroline->checkCan('viewSensitive', $saved));
        $service->returnToFiler($saved, $this->identity(self::ADMIN_MEMBER_ID), 'One more thing.');
        $this->assertSame(['concerns'], $service->withheldKeys($saved, $caroline));
    }

    public function testAPickerAnswerMustBeARecordThePickerOffers(): void
    {
        $gatherings = $this->getTableLocator()->get('Gatherings');
        $here = $gatherings->saveOrFail($gatherings->newEntity([
            'branch_id' => self::ELFSEA,
            'gathering_type_id' => 1,
            'name' => 'Picker Test Here',
            'start_date' => DateTime::now()->subDays(3),
            'end_date' => DateTime::now()->subDays(2),
            'timezone' => 'America/Chicago',
            'created_by' => self::ADMIN_MEMBER_ID,
        ]));
        $elsewhere = $gatherings->saveOrFail($gatherings->newEntity([
            'branch_id' => self::TEST_BRANCH_STARGATE_ID,
            'gathering_type_id' => 1,
            'name' => 'Picker Test Elsewhere',
            'start_date' => DateTime::now()->subDays(3),
            'end_date' => DateTime::now()->subDays(2),
            'timezone' => 'America/Chicago',
            'created_by' => self::ADMIN_MEMBER_ID,
        ]));
        $this->getTableLocator()->get('Members')->updateAll(
            ['status' => Member::STATUS_DEACTIVATED],
            ['id' => self::TEST_MEMBER_DEVON_ID],
        );
        $schema = ['sections' => [['key' => 'main', 'title' => 'Main', 'fields' => [
            ['key' => 'who', 'type' => 'member', 'label' => 'Who'],
            ['key' => 'home', 'type' => 'branch', 'label' => 'Home', 'filter' => ['branch_types' => ['Local Group']]],
            ['key' => 'seat', 'type' => 'office', 'label' => 'Office', 'filter' => ['department_ids' => [3]]],
            ['key' => 'event', 'type' => 'gathering', 'label' => 'Event', 'filter' => ['same_branch' => true]],
            ['key' => 'any_event', 'type' => 'gathering', 'label' => 'Any event'],
            ['key' => 'style', 'type' => 'activity', 'label' => 'Style', 'filter' => ['activity_group_ids' => [2]]],
            ['key' => 'crew', 'type' => 'table', 'label' => 'Crew', 'columns' => [
                ['key' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true],
                ['key' => 'member', 'type' => 'member', 'label' => 'Member'],
            ]],
        ]]]];
        $context = ['branch_id' => self::ELFSEA];
        $gone = 'That choice is not available any more. Choose from the list.';
        $validator = new AnswerValidator();

        // What each picker offers is accepted: Local Rapier Marshal (Marshallate) and Rapier (the rapier group).
        $offered = $validator->check($schema, [
            'who' => (string)self::FILER,
            'home' => (string)self::ELFSEA,
            'seat' => '5',
            'event' => (string)$here->id,
            'any_event' => (string)$elsewhere->id,
            'style' => '4',
            'crew' => [['name' => 'Marshal', 'member' => (string)self::CAROLINE]],
        ], true, $context);
        $this->assertSame([], $offered['errors']);
        $this->assertSame([], $offered['cells']);
        $this->assertEquals([
            'who' => self::FILER,
            'home' => self::ELFSEA,
            'seat' => 5,
            'event' => $here->id,
            'any_event' => $elsewhere->id,
            'style' => 4,
            'crew' => [['name' => 'Marshal', 'member' => self::CAROLINE]],
        ], $offered['answers']);

        // A posted id the picker would never offer is refused on its own question and not stored: a
        // deactivated member, the kingdom in a list of local groups, the seneschal among marshals, another
        // branch's gathering, an armored activity among rapier ones, and records that don't exist.
        $refused = (new AnswerValidator())->check($schema, [
            'who' => (string)self::TEST_MEMBER_DEVON_ID,
            'home' => (string)self::KINGDOM_BRANCH_ID,
            'seat' => (string)self::LOCAL_SENESCHAL,
            'event' => (string)$elsewhere->id,
            'any_event' => '999999999',
            'style' => '1',
            'crew' => [
                ['name' => 'Marshal', 'member' => '999999999'],
                ['name' => '', 'member' => (string)self::CAROLINE],
            ],
        ], true, $context);
        $this->assertSame(
            ['who' => [$gone], 'home' => [$gone], 'seat' => [$gone], 'event' => [$gone], 'any_event' => [$gone], 'style' => [$gone]],
            array_diff_key($refused['errors'], ['crew' => true]),
        );
        $this->assertSame(["Row 1, Member: $gone", 'Row 2: fill in Name.'], $refused['errors']['crew']);
        $this->assertSame(
            ['crew' => [0 => ['member' => [$gone]], 1 => ['name' => ['Fill this in.']]]],
            $refused['cells'],
        );
        $this->assertEquals(
            ['crew' => [['name' => 'Marshal'], ['member' => self::CAROLINE]]],
            $refused['answers'],
        );
        // Without the report's branch, a picker limited to it can't be checked against one, so any gathering passes.
        $this->assertSame([], (new AnswerValidator())->check($schema, ['event' => (string)$elsewhere->id], false)['errors']);
    }

    public function testASecondWriterWaitsForTheFirstAndThenSeesItsWork(): void
    {
        // Row locks only show between connections, so this test commits its rows and removes them itself.
        $this->disableTransactions();
        $main = ConnectionManager::get('test');
        assert($main instanceof Connection);
        $other = new Connection(['name' => 'reports_lock_probe'] + $main->config());
        $formId = null;
        try {
            $form = $this->publishedForm('Integrity Lock Report ' . bin2hex(random_bytes(4)));
            $formId = (int)$form->id;
            $this->form = $form;
            $service = new SubmissionService();
            $submission = $service->forObligation($this->obligation());
            $opened = $service->stateToken($submission);
            $versions = new FormVersionService();
            $designerState = $versions->stateToken($form);

            // Another request is part-way through changing the report and the form.
            $other->begin();
            $other->execute('SELECT id FROM reports_submissions WHERE id = ? FOR UPDATE', [$submission->id]);
            $other->execute('SELECT id FROM reports_forms WHERE id = ? FOR UPDATE', [$formId]);
            $other->execute(
                'UPDATE reports_submissions SET answers = ? WHERE id = ?',
                ['{"newcomers": 9}', $submission->id],
            );
            $main->execute("SET lock_timeout = '250ms'");

            // This one has to wait its turn; here the wait is cut short instead of read as a pass.
            foreach (
                [
                    fn() => $service->saveDraft($submission, ['newcomers' => '2'], null, $opened),
                    fn() => $versions->saveDraft($form, $this->schema(), $designerState),
                ] as $write
            ) {
                try {
                    $write();
                    $this->fail('A write went ahead while another request held the row');
                } catch (QueryException $e) {
                    $this->assertStringContainsString('lock timeout', $e->getMessage());
                }
            }
            $this->assertFalse($main->inTransaction(), 'The refused write rolled back');

            // Once the first request commits, the waiting one reads its work and is told about it.
            $other->commit();
            try {
                $service->saveDraft($submission, ['newcomers' => '2'], null, $opened);
                $this->fail('A save typed against the older report went through');
            } catch (SubmissionConflictException $e) {
                $this->assertSame(SubmissionConflictException::CHANGED, $e->reason());
            }
            $this->assertEquals(['newcomers' => 9], $this->reload($submission)->answers);
            // The form itself did not change, so the designer's save is still good.
            $this->assertSame([], $versions->saveDraft($form, $this->schema(), $designerState));
            $this->assertNotSame($designerState, $versions->stateToken($form));
        } finally {
            try {
                if ($other->inTransaction()) {
                    $other->rollback();
                }
            } catch (Throwable) {
                // Nothing to undo.
            }
            $other->getDriver()->disconnect();
            $main->execute('RESET lock_timeout');
            if ($formId !== null) {
                $main->execute('DELETE FROM reports_submissions WHERE form_id = ?', [$formId]);
                $main->execute('DELETE FROM reports_obligations WHERE form_id = ?', [$formId]);
                $main->execute('UPDATE reports_forms SET current_version_id = NULL WHERE id = ?', [$formId]);
                $main->execute('DELETE FROM reports_form_versions WHERE form_id = ?', [$formId]);
                $main->execute('DELETE FROM reports_forms WHERE id = ?', [$formId]);
            }
        }
    }

    public function testADraftSaveNeverReplacesAPublishedVersion(): void
    {
        $versions = new FormVersionService();
        $forms = $this->getTableLocator()->get('Reports.Forms');
        $form = $versions->create(['name' => 'Raced Report']);
        $this->assertSame([], $versions->saveDraft($form, $this->schema()));
        // A designer has the draft open in the browser...
        $opened = $versions->stateToken($form);
        $theirs = $forms->get($form->id);
        $late = $this->schema();
        $late['sections'][0]['fields'][1]['label'] = 'Changed after publication';

        // ...while someone else publishes it.
        $this->assertSame([], $versions->publish($forms->get($form->id), 'First', self::ADMIN_MEMBER_ID));
        $publishedId = (int)$forms->get($form->id)->current_version_id;
        $published = $this->getTableLocator()->get('Reports.FormVersions')->get($publishedId);

        foreach (['save', 'publish'] as $action) {
            try {
                $action === 'save'
                    ? $versions->saveDraft($theirs, $late, $opened)
                    : $versions->publish($theirs, 'Second', self::ADMIN_MEMBER_ID, $opened);
                $this->fail("A late $action went through");
            } catch (FormVersionConflictException $e) {
                $this->assertStringContainsString('Nothing of yours was saved', $e->getMessage());
            }
        }
        $after = $this->getTableLocator()->get('Reports.FormVersions')->get($publishedId);
        $this->assertEquals($published->schema, $after->schema, 'The published version is untouched');
        $this->assertSame($publishedId, (int)$forms->get($form->id)->current_version_id);
        $this->assertNull($versions->draft($forms->get($form->id)), 'No draft was made from the late save');

        // With the form as it is now, the designer's changes start a new draft and leave the version alone.
        $this->assertSame([], $versions->saveDraft($theirs, $late, $versions->stateToken($theirs)));
        $this->assertEquals(
            $published->schema,
            $this->getTableLocator()->get('Reports.FormVersions')->get($publishedId)->schema,
        );
        $this->assertSame(
            'Changed after publication',
            $versions->draft($forms->get($form->id))?->schema['sections'][0]['fields'][1]['label'],
        );
    }

    /**
     * Expect a save and a submit of the draft to be refused, with nothing stored.
     */
    private function refused(
        SubmissionService $service,
        Submission $draft,
        KmpIdentityInterface $user,
        string $message,
        string $reason,
    ): void {
        foreach (['save', 'submit'] as $action) {
            try {
                $action === 'save'
                    ? $service->saveDraft($draft, ['newcomers' => '7'], $user)
                    : $service->submit($draft, ['newcomers' => '7'], $user, 'officer');
                $this->fail("A $action went through: expected \"$message\"");
            } catch (SubmissionConflictException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
                $this->assertSame($reason, $e->reason());
            }
        }
        $this->assertSame([], (array)$this->reload($draft)->answers);
    }

    /**
     * A report submitted by the Elfsea seneschal.
     *
     * @param array<string, mixed> $answers
     */
    private function submitted(array $answers = ['newcomers' => '4']): Submission
    {
        $service = new SubmissionService(null, new DataBlockSnapshot());
        $submission = $service->forObligation($this->obligation());
        $this->assertSame([], $service->submit($submission, $answers, $this->identity(self::FILER), 'officer'));

        return $submission;
    }

    private function reload(Submission $submission): Submission
    {
        /** @var \Reports\Model\Entity\Submission */
        return $this->getTableLocator()->get('Reports.Submissions')->get($submission->id);
    }

    private function identity(int $memberId): KmpIdentityInterface
    {
        /** @var \App\Model\Entity\Member $member */
        $member = $this->getTableLocator()->get('Members')->get($memberId);
        $member->setAuthorization(new AuthorizationService(new OrmResolver()));

        return $member;
    }

    /**
     * Last month's obligation of the Elfsea seneschal, open now.
     */
    private function obligation(int $monthsEarlier = 0): Obligation
    {
        $start = Date::now()->subMonths(1 + $monthsEarlier)->firstOfMonth();
        $obligations = $this->getTableLocator()->get('Reports.Obligations');
        $obligation = $obligations->newEmptyEntity();
        $obligation->patch([
            'form_id' => $this->form->id,
            'office_id' => self::LOCAL_SENESCHAL,
            'branch_id' => self::ELFSEA,
            'period_start' => $start,
            'period_end' => $start->lastOfMonth(),
            'opens_at' => DateTime::now()->subDays(2),
            'due_at' => DateTime::now()->addDays(10),
            'status' => Obligation::STATUS_OPEN,
        ], ['guard' => false]);

        return $obligations->saveOrFail($obligation);
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        return ['sections' => [
            [
                'key' => 'health',
                'title' => 'Group health',
                'fields' => [
                    ['key' => 'filer', 'type' => 'data_block', 'label' => 'Filer', 'source' => 'core.submitter'],
                    ['key' => 'newcomers', 'type' => 'number', 'label' => 'Newcomers', 'required' => true],
                    ['key' => 'summary', 'type' => 'textarea', 'label' => 'Summary'],
                    ['key' => 'concerns', 'type' => 'textarea', 'label' => 'Concerns', 'sensitive' => true],
                    [
                        'key' => 'followup',
                        'type' => 'textarea',
                        'label' => 'Follow-up',
                        'show_if' => ['field' => 'concerns', 'not_empty' => true],
                    ],
                ],
            ],
            [
                'key' => 'medical',
                'title' => 'Medical details',
                'fields' => [
                    ['key' => 'diagnosis', 'type' => 'textarea', 'label' => 'Diagnosis'],
                    ['key' => 'medical_block', 'type' => 'data_block', 'label' => 'Officers', 'source' => 'officers.roster'],
                ],
            ],
        ]];
    }

    private function publishedForm(string $name): Form
    {
        $service = new FormVersionService();
        $form = $service->create(['name' => $name]);
        $this->assertSame([], $service->saveDraft($form, $this->schema()));
        $this->assertSame([], $service->publish($form, 'First', self::ADMIN_MEMBER_ID));

        /** @var \Reports\Model\Entity\Form */
        return $this->getTableLocator()->get('Reports.Forms')->get($form->id);
    }

    public function testAnExcuseOrReinstatementDecidedOnAnOlderCopyChangesNothing(): void
    {
        $obligations = $this->getTableLocator()->get('Reports.Obligations');
        $service = new SubmissionService(null, new DataBlockSnapshot());
        $excuses = new ObligationService();
        $obligation = $this->obligation();
        // The officer above has the excuse page open...
        $older = $obligations->get($obligation->id);
        // ...when the report is filed.
        $submission = $service->forObligation($obligation);
        $this->assertSame([], $service->submit($submission, ['newcomers' => '4'], $this->identity(self::FILER), 'officer'));

        $this->assertFalse($excuses->excuse($older, self::CAROLINE, 'Group went dormant'));
        $saved = $obligations->get($obligation->id);
        $this->assertSame(Obligation::STATUS_SUBMITTED, $saved->status);
        $this->assertNull($saved->excused_at);
        $this->assertSame(Obligation::STATUS_SUBMITTED, $older->status, 'The older copy was brought up to date');

        // The same for undoing an excuse that something else already replaced.
        $second = $this->obligation(1);
        $this->assertTrue($excuses->excuse($second, self::CAROLINE, 'Group went dormant'));
        $excused = $obligations->get($second->id);
        $obligations->updateAll(['status' => Obligation::STATUS_CANCELLED], ['id' => $second->id]);
        $this->assertFalse($excuses->reinstate($excused, self::CAROLINE));
        $this->assertSame(Obligation::STATUS_CANCELLED, $obligations->get($second->id)->status);
    }

    public function testAReturnedReportRemovedWholeIsNotedAsRemovedNotOverdue(): void
    {
        $obligations = $this->getTableLocator()->get('Reports.Obligations');
        $todos = new ReportTodos();
        $service = new SubmissionService(null, new DataBlockSnapshot(), $todos);
        $retention = new RetentionService();
        $compliance = new Compliance();
        $filer = $this->identity(self::FILER);
        $seat = self::LOCAL_SENESCHAL . ':' . self::ELFSEA;
        $overdueAtSeat = fn(): int => $compliance->overdueBySeat([[self::LOCAL_SENESCHAL, self::ELFSEA]])[$seat] ?? 0;
        $missed = fn(): array => array_map(
            fn(Obligation $o): int => (int)$o->id,
            $compliance->missedBetween(self::LOCAL_SENESCHAL, self::ELFSEA, DateTime::now()->subYears(1)),
        );
        $before = $overdueAtSeat();

        // Filed, sent back for changes, and then its due date passes while it waits for the filer.
        $obligation = $this->obligation();
        $todos->materialize($obligation);
        $submission = $service->forObligation($obligation);
        $this->assertSame([], $service->submit($submission, ['newcomers' => '4'], $filer, 'officer'));
        $service->returnToFiler($submission, $this->identity(self::CAROLINE), 'Add the missing numbers.');
        $obligations->updateAll(['due_at' => DateTime::now()->subDays(1)], ['id' => $obligation->id]);
        $this->assertSame(Compliance::OVERDUE, Compliance::status($obligations->get($obligation->id), null));
        $this->assertSame($before + 1, $overdueAtSeat());
        $this->assertContains((int)$obligation->id, $missed());
        $this->assertSame(ActionItem::STATUS_OPEN, $todos->item((int)$obligation->id)->status);
        $this->assertFalse($retention->returnedReportRemoved((int)$obligation->id));

        // Retention removes it before it is sent again.
        $this->assertTrue($retention->removeWhole($this->reload($submission), RetentionService::REASON_RETENTION));

        $saved = $obligations->get($obligation->id);
        $this->assertSame(Obligation::STATUS_REPORT_REMOVED, $saved->status);
        $this->assertTrue($retention->returnedReportRemoved((int)$obligation->id));
        $this->assertSame(Compliance::REMOVED, Compliance::status($saved, null));
        $this->assertFalse($saved->isOverdue());
        $this->assertSame($before, $overdueAtSeat(), 'The roster no longer counts it as overdue');
        $this->assertNotContains((int)$obligation->id, $missed(), 'Nor does the warrant warning');
        $counts = $compliance->counts($compliance->baseQuery()->where(['Obligations.id' => $obligation->id]));
        $this->assertSame(1, $counts[Compliance::REMOVED]);
        $this->assertSame(1, array_sum($counts), 'It is counted once, as the exception');
        $this->assertSame(ActionItem::STATUS_CANCELLED, $todos->item((int)$obligation->id)->status);

        // Nothing opens it again, and the record that it was once filed stays.
        $this->assertFalse($filer->checkCan('file', $saved));
        $this->assertFalse((new ObligationService())->excuse($saved, self::CAROLINE, 'Not needed'));
        $this->assertSame(Obligation::STATUS_REPORT_REMOVED, $obligations->get($obligation->id)->status);
        $bare = $this->reload($submission);
        $this->assertSame(Submission::STATUS_RETURNED, $bare->status);
        $this->assertSame(self::FILER, $bare->submitted_by_member_id);
        $this->assertNotNull($bare->submitted_at);
    }

    public function testUndoingAnExcuseDoesNotReopenAReportRemovedWhileReturned(): void
    {
        $obligations = $this->getTableLocator()->get('Reports.Obligations');
        $todos = new ReportTodos();
        $service = new SubmissionService(null, new DataBlockSnapshot(), $todos);
        $excuses = new ObligationService();

        $obligation = $this->obligation();
        $todos->materialize($obligation);
        $submission = $service->forObligation($obligation);
        $this->assertSame([], $service->submit($submission, ['newcomers' => '4'], $this->identity(self::FILER), 'officer'));
        $service->returnToFiler($submission, $this->identity(self::CAROLINE), 'Add the missing numbers.');
        $this->assertTrue($excuses->excuse($obligations->get($obligation->id), self::CAROLINE, 'Group went dormant', $todos));

        // An excused report keeps its excuse when its returned report is removed...
        $this->assertTrue((new RetentionService())->removeWhole(
            $this->reload($submission),
            RetentionService::REASON_MANUAL,
            self::ADMIN_MEMBER_ID,
            'Held private details',
        ));
        $this->assertSame(Obligation::STATUS_EXCUSED, $obligations->get($obligation->id)->status);

        // ...and undoing the excuse does not expect a report nobody can send.
        $excused = $obligations->get($obligation->id);
        $this->assertTrue($excuses->reinstate($excused, self::CAROLINE, $todos));
        $this->assertSame(Obligation::STATUS_REPORT_REMOVED, $excused->status);
        $saved = $obligations->get($obligation->id);
        $this->assertSame(Obligation::STATUS_REPORT_REMOVED, $saved->status);
        $this->assertNull($saved->excused_at);
        $this->assertSame(ActionItem::STATUS_CANCELLED, $todos->item((int)$obligation->id)->status);
    }

    public function testAToDoIsNotReopenedForAReportThatStoppedBeingExpectedMeanwhile(): void
    {
        $obligations = $this->getTableLocator()->get('Reports.Obligations');
        $todos = new ReportTodos();
        $obligation = $this->obligation();
        $todos->materialize($obligation);
        $filing = new SubmissionService(null, new DataBlockSnapshot(), $todos);
        $submission = $filing->forObligation($obligation);
        $this->assertSame([], $filing->submit($submission, ['newcomers' => '4'], $this->identity(self::FILER), 'officer'));
        $this->assertSame(ActionItem::STATUS_COMPLETED, $todos->item((int)$obligation->id)->status);

        // The return is saved, and before its follow-up reopens the to-do the report is removed.
        $returning = new SubmissionService(null, new DataBlockSnapshot());
        $returning->returnToFiler($this->reload($submission), $this->identity(self::CAROLINE), 'Add the numbers.');
        $this->assertTrue((new RetentionService())->removeWhole(
            $this->reload($submission),
            RetentionService::REASON_RETENTION,
            null,
            null,
            null,
            $todos,
        ));
        $this->assertSame(Obligation::STATUS_REPORT_REMOVED, $obligations->get($obligation->id)->status);

        $todos->reopen((int)$obligation->id, self::CAROLINE);

        $this->assertSame(ActionItem::STATUS_COMPLETED, $todos->item((int)$obligation->id)->status);

        // While the report is still expected, the same call does reopen it.
        $second = $this->obligation(1);
        $todos->materialize($second);
        $again = $filing->forObligation($second);
        $this->assertSame([], $filing->submit($again, ['newcomers' => '4'], $this->identity(self::FILER), 'officer'));
        $returning->returnToFiler($this->reload($again), $this->identity(self::CAROLINE), 'Add the numbers.');
        $todos->reopen((int)$second->id, self::CAROLINE);
        $this->assertSame(ActionItem::STATUS_OPEN, $todos->item((int)$second->id)->status);
    }
}
