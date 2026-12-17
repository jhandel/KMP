<?php
declare(strict_types=1);

namespace Reports\Test\TestCase\Services;

use App\KMP\KmpIdentityInterface;
use App\Model\Table\AppSettingsTable;
use App\Services\AuthorizationService;
use App\Test\TestCase\BaseTestCase;
use Authorization\Policy\OrmResolver;
use Cake\Cache\Cache;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Reports\Model\Entity\Form;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Submission;
use Reports\Services\Compliance;
use Reports\Services\DataBlocks;
use Reports\Services\DataBlockSnapshot;
use Reports\Services\FormVersionService;
use Reports\Services\ObligationService;
use Reports\Services\ReportDataSources;
use Reports\Services\RetentionService;
use Reports\Services\SubmissionAnswerExport;

/**
 * Oversight (design sections 10 and 11): compliance counts, the regional rollup and previous-report data
 * blocks, excusing, and retention removals.
 */
class OversightTest extends BaseTestCase
{
    private const LOCAL_SENESCHAL = 31;

    private const REGIONAL_SENESCHAL = 30;

    private const CENTRAL_REGION = 12;

    private const SOUTHERN_REGION = 13;

    private const GLASLYN = 28;

    private const ELFSEA = 29;

    private const ELFSEA_SENESCHAL = 2908;

    /** A member without an office: nothing lets them read a seneschal's report. */
    private const OUTSIDER = 2878;

    /** Regional Seneschal of Central Region, above Elfsea. */
    private const CAROLINE = 2873;

    private DateTime $now;

    private Form $form;

    protected function setUp(): void
    {
        parent::setUp();
        $settings = $this->getTableLocator()->get('AppSettings');
        assert($settings instanceof AppSettingsTable);
        $settings->setAppSetting('Plugin.Reports.Active', 'yes', null, true);
        Cache::clear('default');
        AppSettingsTable::clearRequestCaches();
        $this->now = new DateTime('2026-06-20 12:00:00');
        $this->form = $this->publishedForm('Local Seneschal Report');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Cache::clear('default');
        AppSettingsTable::clearRequestCaches();
    }

    public function testComplianceCountsMatchTheObligations(): void
    {
        $this->obligation(self::ELFSEA, '2026-03-01', Obligation::STATUS_OPEN);
        $this->obligation(self::GLASLYN, '2026-03-01', Obligation::STATUS_OPEN);
        $this->obligation(
            self::ELFSEA,
            '2026-06-01',
            Obligation::STATUS_OPEN,
            opensAt: '2026-06-01 00:00:00',
            dueAt: '2026-06-25 23:59:00',
        );
        $this->filed($this->obligation(self::ELFSEA, '2026-04-01', Obligation::STATUS_OPEN), '2026-05-05 10:00:00');
        $this->filed($this->obligation(self::GLASLYN, '2026-04-01', Obligation::STATUS_OPEN), '2026-05-20 10:00:00');
        $this->obligation(self::GLASLYN, '2026-05-01', Obligation::STATUS_EXCUSED);
        $this->obligation(self::ELFSEA, '2026-07-01', Obligation::STATUS_UPCOMING, opensAt: '2026-07-01 00:00:00');
        $this->obligation(self::ELFSEA, '2026-02-01', Obligation::STATUS_CANCELLED);
        $this->obligation(self::ELFSEA, '2026-01-01', Obligation::STATUS_REPORT_REMOVED);

        $compliance = new Compliance();
        $counts = $compliance->counts($compliance->baseQuery($this->now), $this->now);

        $this->assertSame([
            Compliance::OVERDUE => 2,
            Compliance::NOT_DUE => 1,
            Compliance::LATE => 1,
            Compliance::ON_TIME => 1,
            Compliance::EXCUSED => 1,
            Compliance::REMOVED => 1,
        ], $counts);
        $statuses = [];
        foreach ($compliance->baseQuery($this->now)->all() as $obligation) {
            $status = Compliance::status($obligation, $obligation->submission?->submitted_at, $this->now);
            $statuses[$status] = ($statuses[$status] ?? 0) + 1;
        }
        foreach ($counts as $status => $count) {
            $this->assertSame($count, $statuses[$status] ?? 0, $status);
        }
        $this->assertEquals(
            [self::LOCAL_SENESCHAL . ':' . self::ELFSEA => 1, self::LOCAL_SENESCHAL . ':' . self::GLASLYN => 1],
            $compliance->overdueBySeat(
                [[self::LOCAL_SENESCHAL, self::ELFSEA], [self::LOCAL_SENESCHAL, self::GLASLYN]],
                $this->now,
            ),
        );
    }

    public function testExcuseAndReinstate(): void
    {
        $obligation = $this->obligation(self::ELFSEA, '2026-03-01', Obligation::STATUS_OPEN);
        $service = new ObligationService();

        $this->assertFalse($service->excuse($obligation, self::ADMIN_MEMBER_ID, '  '));
        $this->assertTrue($service->excuse($obligation, self::ADMIN_MEMBER_ID, 'Group went dormant'));
        $obligation = $this->getTableLocator()->get('Reports.Obligations')->get($obligation->id);
        $this->assertSame(Obligation::STATUS_EXCUSED, $obligation->status);
        $this->assertSame('Group went dormant', $obligation->excused_reason);
        $this->assertFalse($service->excuse($obligation, self::ADMIN_MEMBER_ID, 'Again'));

        $this->assertTrue($service->reinstate($obligation, self::ADMIN_MEMBER_ID));
        $obligation = $this->getTableLocator()->get('Reports.Obligations')->get($obligation->id);
        $this->assertSame(Obligation::STATUS_OPEN, $obligation->status);
        $this->assertNull($obligation->excused_reason);
    }

    public function testRegionalRollupListsTheReportsOfBranchesInTheRegion(): void
    {
        $this->filed($this->obligation(self::ELFSEA, '2026-04-01', Obligation::STATUS_OPEN), '2026-05-05 10:00:00');
        $this->obligation(self::GLASLYN, '2026-04-01', Obligation::STATUS_OPEN);
        $this->obligation(self::ELFSEA, '2026-01-01', Obligation::STATUS_OPEN);
        $outside = $this->outsideCentral();
        $this->obligation($outside, '2026-04-01', Obligation::STATUS_OPEN);
        $own = $this->obligation(self::CENTRAL_REGION, '2026-04-01', Obligation::STATUS_OPEN, self::REGIONAL_SENESCHAL);
        $own->period_end = new Date('2026-06-30');

        $block = [
            'key' => 'locals',
            'type' => 'data_block',
            'source' => 'reports.child_submissions',
            'scope' => 'region',
            'period' => 'report_period',
            'filters' => ['form_ids' => [(int)$this->form->id]],
        ];
        $context = (new DataBlocks())->context($own, self::ADMIN_MEMBER_ID, $this->now);
        $rows = (new ReportDataSources())->rows($block, $context);

        $byBranch = [];
        foreach ($rows as $row) {
            $byBranch[$row['cells']['branch']] = $row['values']['status'];
        }
        $branches = $this->getTableLocator()->get('Branches');
        $this->assertSame([
            $branches->get(self::ELFSEA)->name => 'Filed on time',
            $branches->get(self::GLASLYN)->name => 'Overdue',
        ], array_intersect_key($byBranch, array_flip([
            $branches->get(self::ELFSEA)->name,
            $branches->get(self::GLASLYN)->name,
        ])));
        $this->assertArrayNotHasKey($branches->get($outside)->name, $byBranch);
        $this->assertArrayNotHasKey($branches->get(self::CENTRAL_REGION)->name, $byBranch, 'Own report left out');
        $this->assertCount(count($byBranch), $rows, 'One row per branch: the January report is outside the period');
        $summary = (new ReportDataSources())->summarize($block, $rows);
        $this->assertSame(count($rows), $summary['count']);
    }

    public function testOwnOfficeFiltersFollowTheReportsOffice(): void
    {
        $offices = $this->getTableLocator()->get('Officers.Offices');
        $other = $offices->find()
            ->where(['reports_to_id IS NOT' => null, 'reports_to_id !=' => self::REGIONAL_SENESCHAL])
            ->firstOrFail();
        $this->assertSame(self::REGIONAL_SENESCHAL, $offices->get(self::LOCAL_SENESCHAL)->reports_to_id);
        $this->obligation(self::ELFSEA, '2026-04-01', Obligation::STATUS_OPEN);
        $this->obligation(self::GLASLYN, '2026-04-01', Obligation::STATUS_OPEN, (int)$other->id);
        $own = $this->obligation(self::CENTRAL_REGION, '2026-04-01', Obligation::STATUS_OPEN, self::REGIONAL_SENESCHAL);
        $sources = new ReportDataSources();
        $context = (new DataBlocks())->context($own, self::ADMIN_MEMBER_ID, $this->now);

        $block = [
            'key' => 'locals',
            'type' => 'data_block',
            'source' => 'reports.child_submissions',
            'scope' => 'region',
            'period' => 'report_period',
            'filters' => ['reports_to_own_office' => true],
        ];
        $rows = $sources->rows($block, $context);
        $this->assertNotSame([], $rows);
        $this->assertSame([$offices->get(self::LOCAL_SENESCHAL)->name], array_values(array_unique(
            array_column(array_column($rows, 'cells'), 'office'),
        )));

        $deputy = $this->getTableLocator()->get('Officers.Officers')->find('current')
            ->contain(['Offices'])
            ->where(['Offices.deputy_to_id IS NOT' => null])
            ->firstOrFail();
        $seat = $this->obligation((int)$deputy->branch_id, '2026-04-01', Obligation::STATUS_OPEN);
        $seat->office_id = (int)$deputy->office->deputy_to_id;
        $roster = [
            'key' => 'deputies',
            'type' => 'data_block',
            'source' => 'officers.roster',
            'scope' => 'branch',
            'filters' => ['own_deputies' => true],
        ];
        $rows = $sources->rows($roster, (new DataBlocks())->context($seat, self::ADMIN_MEMBER_ID, $this->now));
        $this->assertContains((int)$deputy->id, array_column($rows, 'entity_id'));
        $deputyOffices = $offices->find()->where(['deputy_to_id' => $seat->office_id])->all()->extract('id')->toList();
        $listed = $this->getTableLocator()->get('Officers.Officers')->find()
            ->where(['id IN' => array_column($rows, 'entity_id')])
            ->all();
        foreach ($listed as $officer) {
            $this->assertContains((int)$officer->office_id, $deputyOffices);
        }
    }

    public function testPreviousReportShowsChosenAnswersButNeverSensitiveOnes(): void
    {
        $earlier = $this->filed(
            $this->obligation(self::ELFSEA, '2026-04-01', Obligation::STATUS_OPEN),
            '2026-05-05 10:00:00',
            ['newcomers' => 4, 'summary' => 'Quiet month', 'concerns' => 'A private matter'],
        );
        $current = $this->obligation(self::ELFSEA, '2026-05-01', Obligation::STATUS_OPEN);
        $context = (new DataBlocks())->context($current, self::ELFSEA_SENESCHAL, $this->now);
        $sources = new ReportDataSources();
        $block = ['key' => 'last', 'type' => 'data_block', 'source' => 'reports.previous_submission'];

        // Nothing is read without a viewer, or for a viewer who may not open the earlier report.
        $this->assertSame([], $sources->rows($block, $context));
        $this->assertSame([], $sources->rows($block, ['viewer' => $this->identity(self::OUTSIDER)] + $context));
        $this->assertFalse($sources->mayReadReport($context, $earlier));
        $context['viewer'] = $this->identity(self::ELFSEA_SENESCHAL);
        $this->assertTrue($sources->mayReadReport($context, $earlier));

        $rows = $sources->rows($block, $context);
        $answers = array_column(array_column($rows, 'cells'), 'answer', 'question');
        $this->assertSame(['Newcomers' => '4', 'Summary' => 'Quiet month'], $answers);
        $this->assertSame([$earlier->id], array_values(array_unique(array_column($rows, 'entity_id'))));

        $block['filters'] = ['question_keys' => ['summary', 'concerns']];
        $rows = $sources->rows($block, $context);
        $this->assertSame(['Summary' => 'Quiet month'], array_column(array_column($rows, 'cells'), 'answer', 'question'));

        $first = $this->obligation(self::ELFSEA, '2026-03-01', Obligation::STATUS_OPEN);
        $this->assertSame([], $sources->rows($block, (new DataBlocks())->context($first, null, $this->now)));
    }

    public function testAPreviousReportBlockShowsOnlyWhatItsReaderMayOpen(): void
    {
        $this->form = $this->formOf('Seneschal Follow-up', [
            ['key' => 'last', 'type' => 'data_block', 'label' => 'Last report', 'source' => 'reports.previous_submission'],
            ['key' => 'summary', 'type' => 'textarea', 'label' => 'Summary'],
            ['key' => 'concerns', 'type' => 'textarea', 'label' => 'Concerns', 'sensitive' => true],
        ]);
        $schema = (array)$this->getTableLocator()->get('Reports.FormVersions')->get($this->form->current_version_id)->schema;
        $earlier = $this->filed(
            $this->obligation(self::ELFSEA, '2026-04-01', Obligation::STATUS_OPEN),
            '2026-05-05 10:00:00',
            ['summary' => 'Quiet month', 'concerns' => 'A private matter'],
        );
        $current = $this->filed(
            $this->obligation(self::ELFSEA, '2026-05-01', Obligation::STATUS_OPEN),
            '2026-06-05 10:00:00',
            ['summary' => 'Busy month'],
        );
        $snapshot = new DataBlockSnapshot();
        $blocks = new DataBlocks();
        $withBlocks = fn(): Submission => $this->getTableLocator()->get('Reports.Submissions')
            ->get($current->id, contain: ['SubmissionReferences', 'SubmissionValues']);
        $noAccess = 'You don\'t have access to the report this would show.';

        // Saved by nobody in particular, or by someone who can't open the earlier report: nothing is kept.
        foreach ([null, $this->identity(self::OUTSIDER)] as $filer) {
            $snapshot->save($current, $filer);
            $this->assertRecordNotExists('reports_submission_references', ['submission_id' => $current->id, 'field_key' => 'last']);
        }
        // Saved by the seneschal who filed both: the earlier report is kept as a reference, not as a copy.
        $snapshot->save($current, $this->identity(self::ELFSEA_SENESCHAL));
        $this->assertRecordExists('reports_submission_references', [
            'submission_id' => $current->id,
            'field_key' => 'last',
            'entity_id' => $earlier->id,
        ]);

        // Reading the filed report, each viewer gets the earlier one only if they may open it themselves.
        $own = $blocks->forSubmission($schema, $withBlocks(), $this->identity(self::ELFSEA_SENESCHAL))['last'];
        $this->assertSame([['Summary', 'Quiet month']], array_map(
            fn(array $row): array => [$row['cells']['question'], $row['cells']['answer']],
            $own['rows'],
        ));
        $outsider = $blocks->forSubmission($schema, $withBlocks(), $this->identity(self::OUTSIDER))['last'];
        $this->assertSame([], $outsider['rows']);
        $this->assertSame($noAccess, $outsider['empty']);

        // The officer above reads it while she holds the office, and not after she leaves it.
        $upline = $blocks->forSubmission($schema, $withBlocks(), $this->identity(self::CAROLINE))['last'];
        $this->assertCount(1, $upline['rows']);
        $next = $this->obligation(self::ELFSEA, '2026-06-01', Obligation::STATUS_OPEN);
        $field = DataBlocks::fieldsOf($schema)['last'];
        $live = $blocks->live($field, $blocks->context($next, self::CAROLINE, $this->now), $this->identity(self::CAROLINE));
        $this->assertNotSame([], $live['rows']);

        ConnectionManager::get('test')->update(
            'officers_officers',
            ['status' => 'Released', 'expires_on' => DateTime::now()->subDays(1)->format('Y-m-d H:i:s')],
            ['member_id' => self::CAROLINE, 'status' => 'Current'],
        );
        Cache::clear('default');
        Cache::clear('member_permissions');
        $after = $blocks->forSubmission($schema, $withBlocks(), $this->identity(self::CAROLINE))['last'];
        $this->assertSame([], $after['rows']);
        $this->assertSame($noAccess, $after['empty']);
        $live = (new DataBlocks())->live(
            $field,
            $blocks->context($next, self::CAROLINE, $this->now),
            $this->identity(self::CAROLINE),
        );
        $this->assertSame([], $live['rows']);
        $this->assertSame($noAccess, $live['empty']);
        // Sensitive answers are never in the block, whoever reads it.
        $this->assertStringNotContainsString('A private matter', (string)json_encode([$own, $upline]));
    }

    public function testAVacancySnapshotKeepsEachBranchAndItsOwnStatus(): void
    {
        $this->form = $this->formOf('Regional Vacancy Report', [
            [
                'key' => 'vacant',
                'type' => 'data_block',
                'label' => 'Vacant offices',
                'source' => 'officers.vacancies',
                'scope' => 'branch_and_children',
            ],
            ['key' => 'summary', 'type' => 'textarea', 'label' => 'Summary'],
        ]);
        $schema = (array)$this->getTableLocator()->get('Reports.FormVersions')->get($this->form->current_version_id)->schema;
        $obligation = $this->obligation(self::CENTRAL_REGION, '2026-04-01', Obligation::STATUS_OPEN, self::REGIONAL_SENESCHAL);
        $submission = $this->filed($obligation, DateTime::now()->format('Y-m-d H:i:s'));
        (new DataBlockSnapshot())->save($submission, $this->identity(self::CAROLINE));
        $read = fn(): array => (new DataBlocks())->forSubmission(
            $schema,
            $this->getTableLocator()->get('Reports.Submissions')
                ->get($submission->id, contain: ['SubmissionReferences', 'SubmissionValues']),
            $this->identity(self::ADMIN_MEMBER_ID),
        )['vacant']['rows'];

        // One office vacant in two branches is two rows, each saved with its own branch.
        $references = $this->getTableLocator()->get('Reports.SubmissionReferences')->find()
            ->where(['submission_id' => $submission->id, 'field_key' => 'vacant'])
            ->orderBy(['position' => 'ASC'])->all()->toList();
        $branchAt = [];
        foreach (
            $this->getTableLocator()->get('Reports.SubmissionValues')->find()
                ->where(['submission_id' => $submission->id, 'field_key' => 'vacant', 'name' => 'branch_id']) as $value
        ) {
            $this->assertNotNull($value->position, 'A value belongs to its row');
            $branchAt[(int)$value->position] = (int)$value->value;
        }
        $this->assertCount(count($references), $branchAt, 'Every row kept its branch');
        $rowsOf = [];
        foreach ($references as $reference) {
            $rowsOf[(int)$reference->entity_id][] = (int)$reference->position;
        }
        $shared = array_values(array_filter($rowsOf, fn(array $positions): bool => count($positions) > 1));
        $this->assertNotSame([], $shared, 'The seed has an office vacant in two branches of the region');
        [$first, $second] = $shared[0];
        $officeId = (int)array_search($shared[0], $rowsOf, true);
        $this->assertNotSame($branchAt[$first], $branchAt[$second]);

        $names = $this->getTableLocator()->get('Branches')->find('list', valueField: 'name')
            ->where(['id IN' => [$branchAt[$first], $branchAt[$second]]])->toArray();
        $rows = $read();
        $this->assertCount(count($references), $rows);
        $this->assertSame($names[$branchAt[$first]], $rows[$first]['cells']['branch']);
        $this->assertSame($names[$branchAt[$second]], $rows[$second]['cells']['branch']);
        $this->assertSame($rows[$first]['cells']['office'], $rows[$second]['cells']['office']);
        $this->assertSame([], $rows[$first]['now']);
        $this->assertSame([], $rows[$second]['now']);

        // Filling the office in one branch marks that row alone.
        $now = DateTime::now();
        ConnectionManager::get('test')->insertQuery('officers_officers', [
            'member_id' => self::OUTSIDER,
            'branch_id' => $branchAt[$first],
            'office_id' => $officeId,
            'status' => 'Current',
            'start_on' => $now->subMonths(1)->format('Y-m-d H:i:s'),
            'expires_on' => $now->addYears(1)->format('Y-m-d H:i:s'),
            'is_emergency_replacement' => false,
            'approver_id' => self::ADMIN_MEMBER_ID,
            'approval_date' => $now->format('Y-m-d H:i:s'),
            'created' => $now->format('Y-m-d H:i:s'),
        ], ['is_emergency_replacement' => 'boolean'])->execute();
        $rows = $read();
        $this->assertSame(['office' => 'filled since'], $rows[$first]['now']);
        $this->assertSame([], $rows[$second]['now']);
        $this->assertSame($names[$branchAt[$first]], $rows[$first]['cells']['branch'], 'It still shows where it was vacant');
    }

    public function testAnswerColumnsNeverCollideAndRemovedAnswersStayOut(): void
    {
        $fixed = ['Period', 'Office', 'Branch', 'Filed by', 'Filed', 'On time', 'Status'];
        // A label the file already uses gets its key; a label that looks like such a heading gets one too.
        $this->assertSame(
            [
                'home' => 'Branch (home)',
                'notes' => 'Notes',
                'more' => 'Notes (more)',
                'literal' => 'Notes (more) (literal)',
                'state' => 'STATUS (state)',
            ],
            SubmissionAnswerExport::headings(
                ['home' => 'Branch', 'notes' => 'Notes', 'more' => 'Notes', 'literal' => 'Notes (more)', 'state' => 'STATUS'],
                $fixed,
            ),
        );
        $this->assertSame(
            ['x' => 'Notes (a)', 'y' => 'Notes', 'a' => 'Notes (a) 2'],
            SubmissionAnswerExport::headings(['x' => 'Notes (a)', 'y' => 'Notes', 'a' => 'Notes'], $fixed),
        );

        $this->form = $this->formOf('Collision Report', [
            ['key' => 'home', 'type' => 'text', 'label' => 'Branch'],
            ['key' => 'notes', 'type' => 'text', 'label' => 'Notes'],
            ['key' => 'more', 'type' => 'text', 'label' => 'Notes'],
            ['key' => 'secret', 'type' => 'text', 'label' => 'Secret', 'sensitive' => true],
        ], [['key' => 'extra', 'title' => 'Extra', 'fields' => [
            ['key' => 'literal', 'type' => 'text', 'label' => 'Notes (more)'],
        ]]]);
        $answers = ['home' => 'Home answer', 'notes' => 'First', 'more' => 'Second', 'secret' => 'Hidden', 'literal' => 'Third'];
        $kept = $this->filed($this->obligation(self::ELFSEA, '2026-04-01', Obligation::STATUS_OPEN), '2026-05-05 10:00:00', $answers);
        $part = $this->filed($this->obligation(self::GLASLYN, '2026-04-01', Obligation::STATUS_OPEN), '2026-05-06 10:00:00', $answers);
        $gone = $this->filed($this->obligation(self::ELFSEA, '2026-03-01', Obligation::STATUS_OPEN), '2026-04-05 10:00:00', $answers);
        $retention = new RetentionService();
        $this->assertTrue($retention->removeSection($part, 'extra', RetentionService::REASON_MANUAL, self::ADMIN_MEMBER_ID, 'Not needed'));
        $this->assertTrue($retention->removeWhole($gone, RetentionService::REASON_MANUAL, self::ADMIN_MEMBER_ID, 'Filed in error'));

        $submissions = $this->getTableLocator()->get('Reports.Submissions')->find()
            ->contain(['Offices', 'Branches', 'SubmittedBy', 'Obligations'])
            ->where(['Submissions.id IN' => [$kept->id, $part->id, $gone->id]])
            ->orderBy(['Submissions.id' => 'ASC'])->all()->toList();
        $rows = (new SubmissionAnswerExport())->rows($submissions);

        $headings = array_merge($fixed, ['Branch (home)', 'Notes', 'Notes (more)', 'Notes (more) (literal)']);
        foreach ($rows as $row) {
            $this->assertSame($headings, array_keys($row), 'Every row has every column once, and no sensitive one');
            $this->assertNotContains('Hidden', $row);
        }
        $this->assertSame(
            ['Barony of Elfsea', 'Home answer', 'First', 'Second', 'Third'],
            [$rows[0]['Branch'], $rows[0]['Branch (home)'], $rows[0]['Notes'], $rows[0]['Notes (more)'], $rows[0]['Notes (more) (literal)']],
        );
        // A removed section's answers are empty; the rest of that report is still there.
        $this->assertSame(['Home answer', 'First', ''], [$rows[1]['Branch (home)'], $rows[1]['Notes'], $rows[1]['Notes (more) (literal)']]);
        // A report removed whole keeps its line (who filed what, and when) with no answers.
        $this->assertSame(
            ['', '', '', ''],
            [$rows[2]['Branch (home)'], $rows[2]['Notes'], $rows[2]['Notes (more)'], $rows[2]['Notes (more) (literal)']],
        );
        $this->assertSame('Barony of Elfsea', $rows[2]['Branch']);
        $this->assertSame('2026-04-05', $rows[2]['Filed']);
        $this->assertNotSame('', $rows[2]['Filed by']);
    }

    public function testExportHonorsSensitiveKeysEvenWhenNoRowUsesTheNewVersion(): void
    {
        $old = $this->filed(
            $this->obligation(self::ELFSEA, '2026-04-01', Obligation::STATUS_OPEN),
            '2026-05-05 10:00:00',
            ['summary' => 'Confidential', 'newcomers' => 2],
        );
        $versions = new FormVersionService();
        $schema = $versions->liveSchema($this->form);
        $schema['sections'][0]['fields'][2]['sensitive'] = true;
        $this->assertSame([], $versions->saveDraft($this->form, $schema));
        $this->assertSame([], $versions->publish($this->form, 'Protect summary', self::ADMIN_MEMBER_ID));

        $row = (new SubmissionAnswerExport())->rows([$old])[0];
        $this->assertArrayNotHasKey('Summary', $row);
        $this->assertNotContains('Confidential', $row);
        $this->assertSame('2', $row['Newcomers']);
    }

    public function testRetentionPolicyInputIsChecked(): void
    {
        $sections = ['health' => 'Group health', 'medical' => 'Medical details'];

        [$policy, $errors] = RetentionService::fromInput(['report' => '84', 'sections' => ['medical' => '24']], $sections);
        $this->assertSame(['report' => 84, 'sections' => ['medical' => 24]], $policy);
        $this->assertSame([], $errors);

        [$policy] = RetentionService::fromInput(['report' => '', 'sections' => ['medical' => '']], $sections);
        $this->assertNull($policy);

        [, $errors] = RetentionService::fromInput(['report' => '12', 'sections' => ['medical' => '24']], $sections);
        $this->assertArrayHasKey('sections.medical', $errors);
        [, $errors] = RetentionService::fromInput(['report' => '-3'], $sections);
        $this->assertArrayHasKey('report', $errors);
        [$policy] = RetentionService::fromInput(['sections' => ['unknown' => '5']], $sections);
        $this->assertNull($policy);
    }

    public function testSectionRemovalClearsAnswersRevisionsAndSavedValues(): void
    {
        $submission = $this->filed(
            $this->obligation(self::ELFSEA, '2024-01-01', Obligation::STATUS_OPEN),
            '2024-02-05 10:00:00',
            ['newcomers' => 4, 'summary' => 'Quiet month', 'diagnosis' => 'Sprained ankle'],
        );
        $this->snapshotRows($submission, 'medical_block');
        $this->snapshotRows($submission, 'filer');
        $retention = new RetentionService();
        $policy = ['report' => null, 'sections' => ['medical' => 12]];

        $this->assertSame(['report' => 0, 'sections' => ['medical' => 1], 'total' => 1], $retention->affected(
            $this->form,
            $policy,
            $this->now,
        ));
        $this->setRetention($policy);
        $this->assertSame(1, $retention->applyDue($this->now));
        $this->assertSame(0, $retention->applyDue($this->now), 'A removal is never repeated');

        $submission = $this->getTableLocator()->get('Reports.Submissions')->get($submission->id);
        $this->assertEquals(['newcomers' => 4, 'summary' => 'Quiet month'], $submission->answers);
        foreach ($this->getTableLocator()->get('Reports.SubmissionRevisions')->find()->where(['submission_id' => $submission->id]) as $revision) {
            $this->assertArrayNotHasKey('diagnosis', (array)$revision->answers);
        }
        $this->assertRecordNotExists('reports_submission_values', ['submission_id' => $submission->id, 'field_key' => 'medical_block']);
        $this->assertRecordNotExists('reports_submission_references', ['submission_id' => $submission->id, 'field_key' => 'medical_block']);
        $this->assertRecordExists('reports_submission_values', ['submission_id' => $submission->id, 'field_key' => 'filer']);
        $this->assertRecordExists('reports_submission_removals', [
            'submission_id' => $submission->id,
            'section_key' => 'medical',
            'reason' => RetentionService::REASON_RETENTION,
        ]);
        $this->assertSame(['medical'], array_keys($retention->removals((int)$submission->id)));
    }

    public function testScheduledRemovalRechecksThePolicyAndSubmissionTimeUnderLock(): void
    {
        $candidate = $this->filed(
            $this->obligation(self::ELFSEA, '2018-01-01', Obligation::STATUS_OPEN),
            '2018-02-05 10:00:00',
            ['diagnosis' => 'Keep this'],
        );
        $retention = new RetentionService();
        $this->setRetention(['report' => 24, 'sections' => ['medical' => 18]]);
        $this->assertFalse($retention->removeSection(
            $candidate,
            'medical',
            RetentionService::REASON_RETENTION,
            now: $this->now,
            scheduledMonths: 12,
        ));

        $reports = $this->getTableLocator()->get('Reports.Submissions');
        $reports->updateAll(['submitted_at' => $this->now], ['id' => $candidate->id]);
        $this->assertFalse($retention->removeWhole(
            $candidate,
            RetentionService::REASON_RETENTION,
            now: $this->now,
            scheduledMonths: 24,
        ));
        $this->assertSame(['diagnosis' => 'Keep this'], $reports->get($candidate->id)->answers);
        $this->assertSame([], $retention->removals((int)$candidate->id));
    }

    public function testWholeRemovalKeepsOnlyTheBareRecord(): void
    {
        $recent = $this->filed($this->obligation(self::GLASLYN, '2026-04-01', Obligation::STATUS_OPEN), '2026-05-05 10:00:00');
        $old = $this->filed(
            $this->obligation(self::ELFSEA, '2018-01-01', Obligation::STATUS_OPEN),
            '2018-02-05 10:00:00',
            ['newcomers' => 4, 'summary' => 'Quiet month'],
        );
        $this->snapshotRows($old, 'filer');
        $log = $this->getTableLocator()->get('Reports.ViewLog');
        $entry = $log->newEmptyEntity();
        $entry->patch(['submission_id' => $old->id, 'member_id' => 1, 'viewed_at' => $this->now, 'showed_sensitive' => true], ['guard' => false]);
        $log->saveOrFail($entry);
        $this->setRetention(['report' => 84, 'sections' => []]);

        $this->assertSame(1, (new RetentionService())->applyDue($this->now));

        $bare = $this->getTableLocator()->get('Reports.Submissions')->get($old->id);
        $this->assertSame([], $bare->answers);
        $this->assertSame(self::ELFSEA_SENESCHAL, $bare->submitted_by_member_id);
        $this->assertNotNull($bare->submitted_at);
        $this->assertSame(self::ELFSEA, $bare->branch_id);
        $this->assertSame('2018-01-01', $bare->period_start->format('Y-m-d'));
        foreach (['reports_submission_revisions', 'reports_submission_values', 'reports_submission_references', 'reports_view_log'] as $table) {
            $this->assertRecordNotExists($table, ['submission_id' => $old->id]);
        }
        $this->assertRecordExists('reports_submission_removals', ['submission_id' => $old->id, 'section_key IS' => null]);
        $this->assertNotSame([], $this->getTableLocator()->get('Reports.Submissions')->get($recent->id)->answers);
        $this->assertSame(Obligation::STATUS_SUBMITTED, $this->getTableLocator()->get('Reports.Obligations')
            ->get($bare->obligation_id)->status, 'Compliance history still shows it was filed');
    }

    public function testManualRemovalIsRecordedWithItsReason(): void
    {
        $submission = $this->filed($this->obligation(self::ELFSEA, '2026-04-01', Obligation::STATUS_OPEN), '2026-05-05 10:00:00');
        $retention = new RetentionService();

        $this->assertTrue($retention->removeSection($submission, 'health', RetentionService::REASON_MANUAL, self::ADMIN_MEMBER_ID, 'Filed in error'));
        $this->assertFalse($retention->removeSection($submission, 'health', RetentionService::REASON_MANUAL, self::ADMIN_MEMBER_ID, 'Again'));
        $this->assertFalse($retention->removeSection($submission, 'nope', RetentionService::REASON_MANUAL, self::ADMIN_MEMBER_ID, 'No such section'));
        $this->assertRecordExists('reports_submission_removals', [
            'submission_id' => $submission->id,
            'section_key' => 'health',
            'reason' => RetentionService::REASON_MANUAL,
            'actor_member_id' => self::ADMIN_MEMBER_ID,
            'note' => 'Filed in error',
        ]);
    }

    /**
     * A published form with a health section (one sensitive question) and a medical section.
     */
    private function publishedForm(string $name): Form
    {
        $service = new FormVersionService();
        $form = $service->create(['name' => $name]);
        $this->assertSame([], $service->saveDraft($form, ['sections' => [
            [
                'key' => 'health',
                'title' => 'Group health',
                'fields' => [
                    ['key' => 'filer', 'type' => 'data_block', 'label' => 'Filer', 'source' => 'core.submitter'],
                    ['key' => 'newcomers', 'type' => 'number', 'label' => 'Newcomers'],
                    ['key' => 'summary', 'type' => 'textarea', 'label' => 'Summary'],
                    ['key' => 'concerns', 'type' => 'textarea', 'label' => 'Concerns', 'sensitive' => true],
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
        ]]));
        $this->assertSame([], $service->publish($form, 'First', self::ADMIN_MEMBER_ID));

        /** @var \Reports\Model\Entity\Form */
        return $this->getTableLocator()->get('Reports.Forms')->get($form->id);
    }

    /**
     * A published form whose first section holds the given fields.
     *
     * @param list<array<string, mixed>> $fields
     * @param list<array<string, mixed>> $moreSections
     */
    private function formOf(string $name, array $fields, array $moreSections = []): Form
    {
        $service = new FormVersionService();
        $form = $service->create(['name' => $name]);
        $this->assertSame([], $service->saveDraft($form, ['sections' => array_merge(
            [['key' => 'main', 'title' => 'Main', 'fields' => $fields]],
            $moreSections,
        )]));
        $this->assertSame([], $service->publish($form, 'First', self::ADMIN_MEMBER_ID));

        /** @var \Reports\Model\Entity\Form */
        return $this->getTableLocator()->get('Reports.Forms')->get($form->id);
    }

    /**
     * A monthly obligation of the local seneschal at a branch, due ten days after the month ends.
     */
    private function obligation(
        int $branchId,
        string $periodStart,
        string $status,
        int $officeId = self::LOCAL_SENESCHAL,
        ?string $opensAt = null,
        ?string $dueAt = null,
    ): Obligation {
        $start = new Date($periodStart);
        $end = $start->addMonths(1)->subDays(1);
        $obligations = $this->getTableLocator()->get('Reports.Obligations');
        $obligation = $obligations->newEmptyEntity();
        $obligation->patch([
            'form_id' => $this->form->id,
            'office_id' => $officeId,
            'branch_id' => $branchId,
            'period_start' => $start,
            'period_end' => $end,
            'opens_at' => new DateTime($opensAt ?? $end->format('Y-m-d') . ' 00:00:00'),
            'due_at' => new DateTime($dueAt ?? $end->addDays(10)->format('Y-m-d') . ' 23:59:00'),
            'status' => $status,
        ], ['guard' => false]);

        return $obligations->saveOrFail($obligation);
    }

    /**
     * File an obligation's report at a time, with a revision holding the answers.
     *
     * @param array<string, mixed> $answers Answers.
     */
    private function filed(Obligation $obligation, string $at, array $answers = ['newcomers' => 2]): Submission
    {
        $submissions = $this->getTableLocator()->get('Reports.Submissions');
        $submission = $submissions->newEmptyEntity();
        $submission->patch([
            'form_id' => $this->form->id,
            'form_version_id' => $this->form->current_version_id,
            'obligation_id' => $obligation->id,
            'office_id' => $obligation->office_id,
            'branch_id' => $obligation->branch_id,
            'submitted_by_member_id' => self::ELFSEA_SENESCHAL,
            'submitted_capacity' => 'officer',
            'status' => Submission::STATUS_SUBMITTED,
            'answers' => $answers,
            'period_start' => $obligation->period_start,
            'period_end' => $obligation->period_end,
            'submitted_at' => new DateTime($at),
        ], ['guard' => false]);
        $submissions->saveOrFail($submission);
        $revisions = $this->getTableLocator()->get('Reports.SubmissionRevisions');
        $revision = $revisions->newEmptyEntity();
        $revision->patch([
            'submission_id' => $submission->id,
            'revision' => 1,
            'action' => 'submitted',
            'answers' => $answers,
            'actor_member_id' => self::ELFSEA_SENESCHAL,
        ], ['guard' => false]);
        $revisions->saveOrFail($revision);
        $obligation->patch(['status' => Obligation::STATUS_SUBMITTED, 'submission_id' => $submission->id], ['guard' => false]);
        $this->getTableLocator()->get('Reports.Obligations')->saveOrFail($obligation);

        return $submission;
    }

    /**
     * A saved reference and value for a data block of a submission.
     */
    private function snapshotRows(Submission $submission, string $fieldKey): void
    {
        foreach (['Reports.SubmissionReferences', 'Reports.SubmissionValues'] as $tableName) {
            $table = $this->getTableLocator()->get($tableName);
            $row = $table->newEmptyEntity();
            $data = ['submission_id' => $submission->id, 'field_key' => $fieldKey, 'entity_type' => 'Members', 'entity_id' => 1];
            $data += $tableName === 'Reports.SubmissionValues' ? ['name' => 'warrantable', 'value' => true] : ['position' => 0];
            $row->patch($data, ['guard' => false]);
            $table->saveOrFail($row);
        }
    }

    private function identity(int $memberId): KmpIdentityInterface
    {
        /** @var \App\Model\Entity\Member $member */
        $member = $this->getTableLocator()->get('Members')->get($memberId);
        $member->setAuthorization(new AuthorizationService(new OrmResolver()));

        return $member;
    }

    /**
     * @param array<string, mixed> $policy Retention policy.
     */
    private function setRetention(array $policy): void
    {
        $this->form->patch(['retention' => $policy], ['guard' => false]);
        $this->getTableLocator()->get('Reports.Forms')->saveOrFail($this->form);
    }

    /**
     * A branch outside Central Region.
     */
    private function outsideCentral(): int
    {
        $branches = $this->getTableLocator()->get('Branches');
        $inside = array_map('intval', $branches->getAllDecendentIds(self::CENTRAL_REGION));
        $inside[] = self::CENTRAL_REGION;
        $outside = array_values(array_diff(
            array_map('intval', $branches->getAllDecendentIds(self::SOUTHERN_REGION)),
            $inside,
        ));
        $this->assertNotSame([], $outside);

        return $outside[0];
    }
}
