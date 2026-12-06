<?php
declare(strict_types=1);

namespace Reports\Test\TestCase\Services;

use AddReportsCatalog;
use AddReportsScheduling;
use App\KMP\KmpIdentityInterface;
use App\Services\AuthorizationService;
use App\Test\TestCase\BaseTestCase;
use Authorization\Policy\OrmResolver;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Migrations\Migration\Environment;
use Officers\Services\OfficeContactAddress;
use Reports\Model\Entity\Form;
use Reports\Model\Entity\Submission;
use Reports\Policy\SubmissionPolicy;
use Reports\Policy\SubmissionsTablePolicy;
use Reports\Services\CatalogSettings;
use Reports\Services\FilingRules;
use Reports\Services\FormVersionService;
use Reports\Services\ReportDataSources;
use Reports\Services\ReportNotifier;
use Reports\Services\ReportRecipients;
use Reports\Services\ReportRouting;
use Reports\Services\StarterForms;
use Reports\Services\SubmissionService;

/**
 * Catalog reports (design section 12): settings, filing rules, routing, recipients, filing and reading, over
 * the seeded branch tree (Ansteorra → Central Region → Barony of Elfsea, Ansteorra → Vindheim (a principality)
 * → Shire of Adlersruhe) and the seeded marshal, seneschal and nobility offices.
 */
class CatalogTest extends BaseTestCase
{
    private const CROWN = 1;

    private const KINGDOM_EARL_MARSHAL = 2;

    private const KINGDOM_RAPIER_MARSHAL = 3;

    private const REGIONAL_RAPIER_MARSHAL = 4;

    private const LOCAL_RAPIER_MARSHAL = 5;

    private const PRINCIPALITY_EARL_MARSHAL = 84;

    private const PRINCIPALITY_CORONET = 93;

    private const KINGDOM_SENESCHAL = 28;

    private const REGIONAL_SENESCHAL = 30;

    private const LOCAL_SENESCHAL = 31;

    private const RAPIER = 4;

    private const VINDHEIM = 11;

    private const ELFSEA = 29;

    /** A gathering in the Barony of Elfsea on 1 August 2026. */
    private const ELFSEA_GATHERING = 1123;

    /** A gathering Bryce is a steward of. */
    private const STEWARDED_GATHERING = 104;

    /** Local Seneschal of Elfsea. */
    private const ELFSEA_SENESCHAL = 2908;

    /** Regional Seneschal of Central Region. */
    private const CAROLINE = 2873;

    /** Local Seneschal Deputy at Stargate. */
    private const PAM = 2888;

    /** A member without an office or a membership. */
    private const IRIS = 2878;

    /** A member authorized for rapier. */
    private const RAPIER_FIGHTER = 2895;

    private const HAYLEE = 2877;

    private const FOREST = 2881;

    private const JAEL = 2879;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedTemplates();
    }

    public function testSettingsAreCleanedAndCheckedAgainstTheQuestions(): void
    {
        [$settings, $errors] = (new CatalogSettings())->fromInput([
            'catalog_enabled' => true,
            'filing_rules' => [
                ['type' => 'holds_office', 'office_ids' => [self::LOCAL_SENESCHAL, 999999], 'branch_types' => ['Local Group', 'Nowhere']],
                ['type' => 'any_member', 'require_membership' => '1'],
            ],
            'anchor' => ['type' => 'gathering', 'field' => 'event', 'branch_field' => 'place'],
            'route_to' => [
                'by' => 'answer',
                'field' => 'activity',
                'group_map' => ['2' => [self::LOCAL_RAPIER_MARSHAL, 'x', self::KINGDOM_RAPIER_MARSHAL]],
                'fallback_office_ids' => [self::KINGDOM_EARL_MARSHAL],
            ],
            'extra_recipients' => [
                ['office_id' => self::CROWN, 'branch' => 'kingdom', 'field' => 'place'],
                ['address' => 'safety@example.test', 'label' => 'Safety officer', 'when' => ['field' => 'kind', 'equals' => 'Tournament']],
            ],
            'steward_can_view' => '1',
            'confirmation_message' => '  Thanks.  ',
        ], $this->injurySchema());

        $this->assertSame([], $errors);
        $this->assertSame([
            'catalog_enabled' => true,
            'filing_rules' => [
                ['type' => 'holds_office', 'office_ids' => [self::LOCAL_SENESCHAL], 'include_deputies' => false, 'branch_types' => ['Local Group']],
                ['type' => 'any_member', 'require_membership' => true],
            ],
            'anchor' => ['type' => 'gathering', 'field' => 'event', 'branch_field' => 'place'],
            'route_to' => [
                'by' => 'answer',
                'field' => 'activity',
                'group_map' => ['2' => [self::LOCAL_RAPIER_MARSHAL, self::KINGDOM_RAPIER_MARSHAL]],
                'fallback_office_ids' => [self::KINGDOM_EARL_MARSHAL],
            ],
            'extra_recipients' => [
                ['office_id' => self::CROWN, 'branch' => 'kingdom'],
                ['address' => 'safety@example.test', 'label' => 'Safety officer', 'when' => ['field' => 'kind', 'equals' => 'Tournament']],
            ],
            'steward_can_view' => true,
            'confirmation_message' => 'Thanks.',
        ], $settings);
    }

    public function testSettingsReportEachProblemByTheSettingItBelongsTo(): void
    {
        [, $errors] = (new CatalogSettings())->fromInput([
            'catalog_enabled' => true,
            'filing_rules' => [['type' => 'holds_office', 'office_ids' => [999999]]],
            'anchor' => ['type' => 'gathering', 'field' => 'kind'],
            'route_to' => ['by' => 'answer', 'field' => 'notes', 'map' => ['a' => [self::CROWN]]],
            'extra_recipients' => [
                ['address' => 'not-an-address', 'label' => 'Box'],
                ['office_id' => self::CROWN, 'branch' => 'ancestor_of_type', 'branch_type' => 'Nowhere'],
                ['office_id' => self::CROWN, 'branch' => 'kingdom', 'when' => ['field' => 'missing', 'equals' => 'x']],
            ],
        ], $this->injurySchema());

        $this->assertNotEmpty($errors['filing_rules']);
        $this->assertStringContainsString('gathering picker with the key "kind"', implode(' ', $errors['anchor']));
        $this->assertStringContainsString('question with options', implode(' ', $errors['route_to']));
        $this->assertCount(3, $errors['extra_recipients']);

        [, $errors] = (new CatalogSettings())->fromInput(['catalog_enabled' => true, 'anchor' => ['type' => 'branch']], null);
        $this->assertArrayHasKey('filing_rules', $errors);
        $this->assertArrayHasKey('route_to', $errors, 'A branch anchor needs an owning office.');
        [, $errors] = (new CatalogSettings())->fromInput([
            'catalog_enabled' => true,
            'filing_rules' => [['type' => 'any_member']],
            'anchor' => ['type' => 'office'],
        ], null);
        $this->assertSame([], $errors, 'An office anchor owns its own reports.');
    }

    public function testPublishingRefusesAVersionWithoutTheQuestionsTheSettingsName(): void
    {
        $form = $this->catalogForm('Routed Report', $this->injurySchema(), [
            'catalog_enabled' => true,
            'filing_rules' => [['type' => 'any_member']],
            'anchor' => ['type' => 'gathering', 'field' => 'event'],
            'route_to' => ['by' => 'office', 'office_ids' => [self::KINGDOM_EARL_MARSHAL]],
        ]);
        $service = new FormVersionService();
        $schema = $this->injurySchema();
        array_splice($schema['sections'][0]['fields'], 1, 1);
        $this->assertSame([], $service->saveDraft($form, $schema));

        $problems = $service->publish($form, 'Second', self::ADMIN_MEMBER_ID);
        $this->assertNotSame([], $problems);
        $this->assertStringContainsString('Who files and who receives', implode(' ', array_column($problems, 'message')));
    }

    public function testFilingRulesGiveTheFirstMatchingCapacity(): void
    {
        $rules = new FilingRules();
        $form = $this->catalogForm('Anyone Report', $this->plainSchema(), [
            'catalog_enabled' => true,
            'filing_rules' => [['type' => 'any_member']],
            'anchor' => ['type' => 'office'],
        ]);
        $this->assertSame('member', $rules->capacityFor($this->identity(self::IRIS), $form));

        $this->settle($form, ['filing_rules' => [['type' => 'any_member', 'require_membership' => true]]]);
        $this->assertNull((new FilingRules())->capacityFor($this->identity(self::IRIS), $form), 'Iris has no membership.');
        $this->assertSame('member', (new FilingRules())->capacityFor($this->identity(self::TEST_MEMBER_AGATHA_ID), $form));

        $this->settle($form, ['filing_rules' => [['type' => 'holds_office', 'office_ids' => [self::LOCAL_SENESCHAL]]]]);
        $this->assertSame('officer', (new FilingRules())->capacityFor($this->identity(self::ELFSEA_SENESCHAL), $form));
        $this->assertNull((new FilingRules())->capacityFor($this->identity(self::PAM), $form));
        $this->assertNull((new FilingRules())->capacityFor($this->identity(self::TEST_MEMBER_AGATHA_ID), $form));

        $this->settle($form, ['filing_rules' => [['type' => 'holds_office', 'office_ids' => [self::LOCAL_SENESCHAL], 'include_deputies' => true]]]);
        $this->assertSame('deputy', (new FilingRules())->capacityFor($this->identity(self::PAM), $form));

        $this->settle($form, ['filing_rules' => [['type' => 'holds_office', 'office_ids' => [self::REGIONAL_SENESCHAL], 'branch_types' => ['Kingdom']]]]);
        $this->assertNull((new FilingRules())->capacityFor($this->identity(self::CAROLINE), $form), 'Caroline holds it at a region.');
        $this->settle($form, ['filing_rules' => [['type' => 'holds_office', 'office_ids' => [self::REGIONAL_SENESCHAL], 'branch_types' => ['Region']]]]);
        $this->assertSame('officer', (new FilingRules())->capacityFor($this->identity(self::CAROLINE), $form));

        $this->settle($form, ['filing_rules' => [['type' => 'authorized_for_activity', 'activity_ids' => [self::RAPIER]]]]);
        $this->assertSame('authorized', (new FilingRules())->capacityFor($this->identity(self::RAPIER_FIGHTER), $form));
        $this->assertNull((new FilingRules())->capacityFor($this->identity(self::TEST_MEMBER_AGATHA_ID), $form));

        $this->appoint(self::IRIS, self::LOCAL_SENESCHAL, self::TEST_BRANCH_LOCAL_ID, er: true);
        $this->settle($form, ['filing_rules' => [['type' => 'holds_office', 'office_ids' => [self::LOCAL_SENESCHAL]]]]);
        $this->assertSame('emergency_replacement', (new FilingRules())->capacityFor($this->identity(self::IRIS), $form));
    }

    public function testTheCatalogListsOnlyPublishedFormsThatAreSwitchedOn(): void
    {
        $this->catalogForm('Listed Report', $this->plainSchema(), [
            'catalog_enabled' => true,
            'filing_rules' => [['type' => 'any_member']],
            'anchor' => ['type' => 'office'],
        ]);
        $this->catalogForm('Hidden Report', $this->plainSchema(), [
            'catalog_enabled' => false,
            'filing_rules' => [['type' => 'any_member']],
            'anchor' => ['type' => 'office'],
        ]);
        $draft = (new FormVersionService())->create(['name' => 'Draft Report', 'department_id' => $this->departmentOf(self::LOCAL_SENESCHAL)]);
        $this->settle($draft, ['catalog_enabled' => true, 'filing_rules' => [['type' => 'any_member']], 'anchor' => ['type' => 'office']]);

        $names = array_map(fn($row) => $row['form']->name, (new FilingRules())->catalogFor($this->identity(self::IRIS)));
        $this->assertContains('Listed Report', $names);
        $this->assertNotContains('Hidden Report', $names);
        $this->assertNotContains('Draft Report', $names);
    }

    public function testOfficeListsFindTheFirstOfficeThatCanExistGoingUp(): void
    {
        $routing = new ReportRouting();
        $rapier = [self::LOCAL_RAPIER_MARSHAL, self::REGIONAL_RAPIER_MARSHAL, self::KINGDOM_RAPIER_MARSHAL];

        $this->assertSame(['office_id' => self::LOCAL_RAPIER_MARSHAL, 'branch_id' => self::ELFSEA], $routing->resolve($rapier, self::ELFSEA));
        $this->assertSame(
            ['office_id' => self::REGIONAL_RAPIER_MARSHAL, 'branch_id' => self::TEST_BRANCH_CENTRAL_REGION_ID],
            $routing->resolve(array_slice($rapier, 1), self::ELFSEA),
        );
        $this->assertSame(
            ['office_id' => self::KINGDOM_RAPIER_MARSHAL, 'branch_id' => self::KINGDOM_BRANCH_ID],
            $routing->resolve([self::KINGDOM_RAPIER_MARSHAL], self::ELFSEA),
        );
        $this->assertNull($routing->resolve([self::PRINCIPALITY_EARL_MARSHAL], self::ELFSEA), 'Elfsea is in no principality.');
        $this->assertSame(
            ['office_id' => self::PRINCIPALITY_EARL_MARSHAL, 'branch_id' => self::VINDHEIM],
            $routing->resolve([self::PRINCIPALITY_EARL_MARSHAL], self::TEST_BRANCH_LOCAL_ID),
        );
    }

    public function testAnswerRoutesFallBackWhenNoAnswerMatches(): void
    {
        $form = $this->catalogForm('Answer Routed', $this->injurySchema(), [
            'catalog_enabled' => true,
            'filing_rules' => [['type' => 'any_member']],
            'anchor' => ['type' => 'gathering', 'field' => 'event'],
            'route_to' => [
                'by' => 'answer',
                'field' => 'kind',
                'map' => ['Practice' => [self::LOCAL_SENESCHAL]],
                'fallback_office_ids' => [self::KINGDOM_EARL_MARSHAL],
            ],
        ]);
        $routing = new ReportRouting();

        $this->assertSame(
            ['office_id' => self::LOCAL_SENESCHAL, 'branch_id' => self::ELFSEA],
            $routing->owner($form, self::ELFSEA, ['kind' => 'Practice']),
        );
        $this->assertSame(
            ['office_id' => self::KINGDOM_EARL_MARSHAL, 'branch_id' => self::KINGDOM_BRANCH_ID],
            $routing->owner($form, self::ELFSEA, ['kind' => 'Tournament']),
        );
        $this->assertNull($routing->owner($form, null, ['kind' => 'Practice']), 'Nothing to route from yet.');
    }

    public function testRecipientConditionsTestAnswersAndTheOwningBranch(): void
    {
        $recipients = new ReportRecipients();

        $this->assertTrue($recipients->holds(['field' => 'kind', 'equals' => 'Tournament'], self::ELFSEA, ['kind' => 'Tournament']));
        $this->assertFalse($recipients->holds(['field' => 'kind', 'equals' => 'Tournament'], self::ELFSEA, ['kind' => 'Practice']));
        $this->assertTrue($recipients->holds(['branch_type_in' => ['Local Group']], self::ELFSEA, []));
        $this->assertFalse($recipients->holds(['branch_type_in' => ['Region']], self::ELFSEA, []));
        $this->assertTrue($recipients->holds(['branch_type_in' => ['Region'], 'field' => 'place'], self::ELFSEA, ['place' => self::TEST_BRANCH_CENTRAL_REGION_ID]));
        $this->assertTrue($recipients->holds(['under_branch' => self::TEST_BRANCH_CENTRAL_REGION_ID], self::ELFSEA, []));
        $this->assertFalse($recipients->holds(['under_branch' => self::VINDHEIM], self::ELFSEA, []));
        $this->assertTrue($recipients->holds(['any' => [
            ['under_branch' => self::VINDHEIM],
            ['field' => 'kind', 'equals' => 'Practice'],
        ]], self::ELFSEA, ['kind' => 'Practice']));
        $this->assertFalse($recipients->holds(['all' => [
            ['under_branch' => self::TEST_BRANCH_CENTRAL_REGION_ID],
            ['field' => 'kind', 'equals' => 'Tournament'],
        ]], self::ELFSEA, ['kind' => 'Practice']));

        $this->assertSame(
            ['office_id' => self::PRINCIPALITY_CORONET, 'branch_id' => self::VINDHEIM],
            $recipients->extraSeat(
                ['office_id' => self::PRINCIPALITY_CORONET, 'branch' => 'ancestor_of_type', 'branch_type' => 'Principality'],
                self::TEST_BRANCH_LOCAL_ID,
                [],
            ),
        );
        $this->assertNull($recipients->extraSeat(
            ['office_id' => self::PRINCIPALITY_CORONET, 'branch' => 'ancestor_of_type', 'branch_type' => 'Principality'],
            self::ELFSEA,
            [],
        ));
        $this->assertSame(
            ['office_id' => self::CROWN, 'branch_id' => self::KINGDOM_BRANCH_ID],
            $recipients->extraSeat(['office_id' => self::CROWN, 'branch' => 'kingdom'], self::ELFSEA, []),
        );
    }

    /**
     * Exit test: a member reports their own rapier injury at an Elfsea gathering. It belongs to Elfsea's Rapier
     * Marshal and the Crown gets a copy.
     */
    public function testSelfReportedInjuryGoesToTheRapierMarshalAndTheCrown(): void
    {
        $form = $this->starterForm('martial-injury');
        $this->appoint(self::HAYLEE, self::LOCAL_RAPIER_MARSHAL, self::ELFSEA);
        $this->appoint(self::FOREST, self::CROWN, self::KINGDOM_BRANCH_ID);
        $filer = $this->identity(self::TEST_MEMBER_AGATHA_ID);
        $this->assertSame('member', (new FilingRules())->capacityFor($filer, $form));

        $notifier = new ReportNotifier(null, null, false);
        $service = new SubmissionService(null, null, null, $notifier);
        $submission = $service->startCatalog($form, $filer);
        $this->assertTrue($submission->isCatalog());
        $this->assertSame([], $service->submit($submission, $this->injuryAnswers(), $filer, 'member'));

        $submission = $this->getTableLocator()->get('Reports.Submissions')->get($submission->id);
        $this->assertSame(Submission::STATUS_SUBMITTED, $submission->status);
        $this->assertSame(self::LOCAL_RAPIER_MARSHAL, $submission->office_id);
        $this->assertSame(self::ELFSEA, $submission->branch_id);
        $this->assertSame(self::ELFSEA, $submission->anchor_branch_id);
        $this->assertSame(self::ELFSEA_GATHERING, $submission->gathering_id);
        $this->assertSame('2026-08-01', $submission->period_start->format('Y-m-d'));

        $sent = $notifier->sent();
        $received = array_values(array_filter($sent, fn($m) => $m['template'] === ReportNotifier::RECEIVED));
        $this->assertSame(['agatha@ampdemo.com'], array_column($received, 'to'));
        $this->assertTrue($received[0]['vars']['hasConfirmation']);
        $submitted = array_column(array_filter($sent, fn($m) => $m['template'] === ReportNotifier::SUBMITTED), 'to');
        $addresses = new OfficeContactAddress();
        $this->assertContains($addresses->forSeat(self::LOCAL_RAPIER_MARSHAL, self::ELFSEA), $submitted);
        $this->assertContains($addresses->forSeat(self::CROWN, self::KINGDOM_BRANCH_ID), $submitted);

        $recorded = $this->getTableLocator()->get('Reports.SubmissionRecipients')->find()
            ->where(['submission_id' => $submission->id, 'event' => 'submitted'])
            ->all()
            ->map(fn($row) => [$row->reason, $row->office_id, $row->branch_id])
            ->toList();
        $this->assertContains(['owning', self::LOCAL_RAPIER_MARSHAL, self::ELFSEA], $recorded);
        $this->assertContains(['extra', self::CROWN, self::KINGDOM_BRANCH_ID], $recorded);

        $policy = new SubmissionPolicy();
        $this->assertTrue($policy->canView($this->identity(self::TEST_MEMBER_AGATHA_ID), $submission), 'The filer reads it.');
        $this->assertTrue($policy->canView($this->identity(self::HAYLEE), $submission), 'The owning marshal reads it.');
        $this->assertTrue($policy->canReturn($this->identity(self::HAYLEE), $submission));
        $this->assertFalse($policy->canView($this->identity(self::IRIS), $submission));
        $this->assertSame([(int)$submission->id], $this->listed(self::HAYLEE, [(int)$submission->id]));
        $this->assertSame([], $this->listed(self::IRIS, [(int)$submission->id]));
    }

    public function testPracticeInjuryGoesToThePracticeGroupsMarshal(): void
    {
        $form = $this->starterForm('martial-injury');
        $filer = $this->identity(self::TEST_MEMBER_AGATHA_ID);
        $service = new SubmissionService();
        $submission = $service->startCatalog($form, $filer);
        $answers = ['event' => '', 'occurred_during' => 'Practice', 'practice_branch' => (string)self::TEST_BRANCH_STARGATE_ID]
            + $this->injuryAnswers();

        $this->assertSame([], $service->submit($submission, $answers, $filer, 'member'));
        $this->assertSame(self::LOCAL_RAPIER_MARSHAL, $submission->office_id);
        $this->assertSame(self::TEST_BRANCH_STARGATE_ID, $submission->branch_id);
        $this->assertNull($submission->gathering_id);
        $this->assertNotNull($submission->period_start, 'A report about no gathering covers the day it was filed.');
    }

    public function testInjuryWithoutAnEventOrPracticeGroupAsksForOne(): void
    {
        $form = $this->starterForm('martial-injury');
        $filer = $this->identity(self::TEST_MEMBER_AGATHA_ID);
        $service = new SubmissionService();
        $submission = $service->startCatalog($form, $filer);

        $errors = $service->submit($submission, ['event' => ''] + $this->injuryAnswers(), $filer, 'member');
        $this->assertArrayHasKey('event', $errors);
        $this->assertSame(Submission::STATUS_DRAFT, $submission->status);
    }

    /**
     * Exit test: an application goes to the upline that appoints the office applied for, with Crown and
     * Coronet copies where the position calls for them.
     */
    public function testApplicationGoesToTheAppointingUpline(): void
    {
        $form = $this->starterForm('application-for-office');
        $applicant = $this->identity(self::IRIS);
        $this->assertSame('member', (new FilingRules())->capacityFor($applicant, $form));

        $notifier = new ReportNotifier(null, null, false);
        $service = new SubmissionService(null, null, null, $notifier);
        $submission = $service->startCatalog($form, $applicant, ['anchor_branch_id' => self::ELFSEA]);
        $answers = [
            'office' => (string)self::LOCAL_SENESCHAL,
            'branch' => (string)self::ELFSEA,
            'previous_offices' => 'None yet',
            'qualifications' => 'Organised',
            'accurate' => '1',
        ];
        $this->assertSame([], $service->submit($submission, $answers, $applicant, 'member'));
        $this->assertSame(self::REGIONAL_SENESCHAL, $submission->office_id);
        $this->assertSame(self::TEST_BRANCH_CENTRAL_REGION_ID, $submission->branch_id);
        $this->assertContains('caroline@ampdemo.com', array_column(array_filter(
            $notifier->sent(),
            fn($m) => $m['template'] === ReportNotifier::SUBMITTED,
        ), 'to'));
        $this->assertTrue((new SubmissionPolicy())->canView($this->identity(self::CAROLINE), $submission));
        $this->assertFalse((new SubmissionPolicy())->canView($this->identity(self::ELFSEA_SENESCHAL), $submission));
        $this->assertSame(
            'Thank you for applying.',
            substr((string)$this->getTableLocator()->get('Reports.Forms')->get($form->id)->confirmation_message, 0, 23),
        );

        $recipients = new ReportRecipients();
        $local = $recipients->previewAt($form, self::ELFSEA, $answers);
        $this->assertNotContains(self::CROWN, array_column($local['recipients'], 'office_id'), 'A local office gets no Crown copy.');

        $regional = $recipients->previewAt($form, self::TEST_BRANCH_CENTRAL_REGION_ID, [
            'office' => self::REGIONAL_SENESCHAL,
            'branch' => self::TEST_BRANCH_CENTRAL_REGION_ID,
        ]);
        $this->assertSame(['office_id' => self::KINGDOM_SENESCHAL, 'branch_id' => self::KINGDOM_BRANCH_ID], $regional['owner']);
        $this->assertContains(
            ['conditional', self::CROWN, self::KINGDOM_BRANCH_ID],
            array_map(fn($r) => [$r['reason'], $r['office_id'] ?? null, $r['branch_id'] ?? null], $regional['recipients']),
        );

        $principality = $recipients->previewAt($form, self::TEST_BRANCH_LOCAL_ID, [
            'office' => self::LOCAL_SENESCHAL,
            'branch' => self::TEST_BRANCH_LOCAL_ID,
        ]);
        $this->assertSame(['office_id' => self::REGIONAL_SENESCHAL, 'branch_id' => self::VINDHEIM], $principality['owner']);
        $this->assertContains(
            ['extra', self::PRINCIPALITY_CORONET, self::VINDHEIM],
            array_map(fn($r) => [$r['reason'], $r['office_id'] ?? null, $r['branch_id'] ?? null], $principality['recipients']),
        );
    }

    public function testStarterCatalogNamesAKingdomLacksAreReported(): void
    {
        $result = (new StarterForms())->load(['application-for-office', 'martial-injury']);

        $this->assertSame(['Application for Office', 'Martial Injury Report'], $result['created']);
        $this->assertStringContainsString(
            'Office Application Coordinator',
            implode(' ', $result['notes']['Application for Office'] ?? []),
        );
        $form = $this->getTableLocator()->get('Reports.Forms')->find()->where(['name' => 'Martial Injury Report'])->firstOrFail();
        $this->assertTrue($form->catalog_enabled);
        $this->assertEquals([['office_id' => self::CROWN, 'branch' => 'kingdom']], $form->extra_recipients);
        $this->assertSame(
            [self::LOCAL_RAPIER_MARSHAL, self::REGIONAL_RAPIER_MARSHAL, self::KINGDOM_RAPIER_MARSHAL],
            $form->route_to['group_map']['2'],
        );
    }

    public function testStewardsReadGatheringReportsOnlyWhenTheFormAllowsIt(): void
    {
        $form = $this->catalogForm('Gathering Report', $this->injurySchema(), [
            'catalog_enabled' => true,
            'filing_rules' => [['type' => 'any_member']],
            'anchor' => ['type' => 'gathering', 'field' => 'event'],
            'route_to' => ['by' => 'office', 'office_ids' => [self::KINGDOM_EARL_MARSHAL]],
            'steward_can_view' => false,
        ]);
        $filer = $this->identity(self::TEST_MEMBER_AGATHA_ID);
        $service = new SubmissionService();
        $submission = $service->startCatalog($form, $filer);
        $this->assertSame([], $service->submit($submission, [
            'event' => (string)self::STEWARDED_GATHERING,
            'kind' => 'Practice',
            'activity' => (string)self::RAPIER,
        ], $filer, 'member'));
        $id = (int)$submission->id;

        $policy = new SubmissionPolicy();
        $this->assertFalse($policy->canView($this->identity(self::TEST_MEMBER_BRYCE_ID), $submission));
        $this->assertSame([], $this->listed(self::TEST_MEMBER_BRYCE_ID, [$id]));

        $this->settle($form, ['steward_can_view' => true]);
        $submission = $this->getTableLocator()->get('Reports.Submissions')->get($id);
        $this->assertTrue((new SubmissionPolicy())->canView($this->identity(self::TEST_MEMBER_BRYCE_ID), $submission));
        $this->assertSame([$id], $this->listed(self::TEST_MEMBER_BRYCE_ID, [$id]));
        $this->assertFalse((new SubmissionPolicy())->canReturn($this->identity(self::TEST_MEMBER_BRYCE_ID), $submission));
    }

    public function testAwardsGivenListBestowalsAtTheGatheringOrInScope(): void
    {
        $given = $this->bestowal(self::ELFSEA_GATHERING, 'given');
        $this->bestowal(self::ELFSEA_GATHERING, 'cancelled');
        $sources = new ReportDataSources();
        $context = [
            'branch_id' => self::ELFSEA,
            'period_start' => new Date('2026-08-01'),
            'period_end' => new Date('2026-08-31'),
            'gathering_id' => self::ELFSEA_GATHERING,
            'now' => DateTime::now(),
        ];

        $atGathering = $sources->rows(['source' => 'awards.bestowals', 'scope' => 'gathering'], $context);
        $this->assertSame([$given], array_column($atGathering, 'entity_id'));
        $this->assertSame('Award of the Sable Falcon', $atGathering[0]['cells']['award']);
        $this->assertSame('2026-08-01', $atGathering[0]['values']['given_on']);

        $inBranch = $sources->rows(['source' => 'awards.bestowals', 'scope' => 'branch'], $context);
        $this->assertContains($given, array_column($inBranch, 'entity_id'));
        $later = $sources->rows(['source' => 'awards.bestowals', 'scope' => 'branch'], [
            'period_start' => new Date('2026-09-01'),
            'period_end' => new Date('2026-09-30'),
        ] + $context);
        $this->assertNotContains($given, array_column($later, 'entity_id'));
        $otherDomain = $sources->rows([
            'source' => 'awards.bestowals',
            'scope' => 'gathering',
            'filters' => ['award_domain_ids' => [2]],
        ], $context);
        $this->assertSame([], $otherDomain);
        $this->assertSame([$given], array_column($sources->rows(['source' => 'awards.bestowals'], $context, [$given]), 'entity_id'));
        $this->assertArrayHasKey('gathering', ReportDataSources::scopesFor('awards.bestowals'));
    }

    /**
     * @return array<string, mixed>
     */
    private function injurySchema(): array
    {
        return ['sections' => [[
            'key' => 'about',
            'title' => 'About',
            'fields' => [
                ['key' => 'activity', 'type' => 'activity', 'label' => 'Activity', 'required' => true],
                ['key' => 'event', 'type' => 'gathering', 'label' => 'Event'],
                ['key' => 'place', 'type' => 'branch', 'label' => 'Group'],
                ['key' => 'kind', 'type' => 'radio', 'label' => 'Kind', 'options' => ['Practice', 'Tournament']],
                ['key' => 'notes', 'type' => 'textarea', 'label' => 'Notes'],
            ],
        ]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function plainSchema(): array
    {
        return ['sections' => [[
            'key' => 'main',
            'title' => 'Main',
            'fields' => [['key' => 'notes', 'type' => 'textarea', 'label' => 'Notes']],
        ]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function injuryAnswers(): array
    {
        return [
            'activity' => (string)self::RAPIER,
            'event' => (string)self::ELFSEA_GATHERING,
            'injury_date' => '2026-08-01',
            'site' => 'The list field',
            'occurred_during' => 'Tournament or event',
            'injured_participants' => [['name' => 'Myself', 'comments' => 'Bruised wrist']],
            'injury' => 'Bruised wrist',
            'incident' => 'A blow landed on the wrist.',
            'causes' => ['Inadequate equipment'],
            'cause' => 'Thin gauntlet',
            'medical_care' => 'Ice',
            'prevention' => 'Better gauntlets',
        ];
    }

    /**
     * A published form with catalog settings.
     *
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $settings
     */
    private function catalogForm(string $name, array $schema, array $settings): Form
    {
        $service = new FormVersionService();
        $form = $service->create(['name' => $name, 'department_id' => $this->departmentOf(self::KINGDOM_EARL_MARSHAL)]);
        $this->assertSame([], $service->saveDraft($form, $schema));
        $this->settle($form, $settings);
        $this->assertSame([], $service->publish($form, 'First', self::ADMIN_MEMBER_ID));

        return $this->getTableLocator()->get('Reports.Forms')->get($form->id);
    }

    /**
     * Change some of a form's catalog settings, through the same checks the designer uses.
     *
     * @param array<string, mixed> $changes
     */
    private function settle(Form $form, array $changes): void
    {
        [$settings, $errors] = (new CatalogSettings())->fromInput($changes + CatalogSettings::of($form), null);
        $this->assertSame([], $errors);
        $form->patch($settings, ['guard' => false]);
        $this->getTableLocator()->get('Reports.Forms')->saveOrFail($form);
    }

    /**
     * Load a starter form and publish it.
     */
    private function starterForm(string $slug): Form
    {
        $definition = (new StarterForms())->definitions()[$slug];
        $result = (new StarterForms())->load([$slug]);
        $this->assertSame([$definition['name']], $result['created']);
        $forms = $this->getTableLocator()->get('Reports.Forms');
        $form = $forms->find()->where(['name' => $definition['name']])->firstOrFail();
        $this->assertSame([], (new FormVersionService())->publish($form, 'First', self::ADMIN_MEMBER_ID));

        return $forms->get($form->id);
    }

    private function departmentOf(int $officeId): int
    {
        return (int)$this->getTableLocator()->get('Officers.Offices')->get($officeId)->department_id;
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

        return array_map('intval', (new SubmissionsTablePolicy())->scopeIndex($this->identity($memberId), $query)
            ->all()
            ->extract('id')
            ->toList());
    }

    private function bestowal(int $gatheringId, string $status): int
    {
        $now = DateTime::now()->format('Y-m-d H:i:s');

        return (int)ConnectionManager::get('test')->insertQuery('awards_bestowals', [
            'member_id' => self::IRIS,
            'member_sca_name' => 'Iris Basic User Demoer',
            'gathering_id' => $gatheringId,
            'award_id' => 1,
            'lifecycle_status' => $status,
            'bestowed_at' => $status === 'given' ? '2026-08-01 15:00:00' : null,
            'created' => $now,
        ])->epilog('RETURNING id')->execute()->fetchColumn(0);
    }

    private function identity(int $memberId): KmpIdentityInterface
    {
        /** @var \App\Model\Entity\Member $member */
        $member = $this->getTableLocator()->get('Members')->get($memberId);
        $member->setAuthorization(new AuthorizationService(new OrmResolver()));

        return $member;
    }

    private function appoint(int $memberId, int $officeId, int $branchId, bool $er = false, bool $replaceExisting = true): void
    {
        $now = DateTime::now();
        $connection = ConnectionManager::get('test');
        if ($replaceExisting && !$er) {
            $connection->update(
                'officers_officers',
                ['status' => 'Released', 'expires_on' => $now->subDays(1)->format('Y-m-d H:i:s')],
                ['office_id' => $officeId, 'branch_id' => $branchId, 'status' => 'Current'],
            );
        }
        $connection->insertQuery('officers_officers', [
            'member_id' => $memberId,
            'branch_id' => $branchId,
            'office_id' => $officeId,
            'status' => 'Current',
            'start_on' => $now->subMonths(6)->format('Y-m-d H:i:s'),
            'expires_on' => $now->addYears(1)->format('Y-m-d H:i:s'),
            'is_emergency_replacement' => $er,
            'approver_id' => self::ADMIN_MEMBER_ID,
            'approval_date' => $now->format('Y-m-d H:i:s'),
            'created' => $now->format('Y-m-d H:i:s'),
        ], ['is_emergency_replacement' => 'boolean'])->execute();
    }

    /**
     * The test seed replaces `email_templates`, so put the report templates back the way the migrations do.
     */
    private function seedTemplates(): void
    {
        require_once ROOT . '/config/Migrations/20261206030000_AddReportsScheduling.php';
        require_once ROOT . '/config/Migrations/20261207000000_AddReportsCatalog.php';
        $environment = new Environment('reports-catalog-test', ['connection' => 'test']);
        (new AddReportsScheduling(20261206030000))->setAdapter($environment->getAdapter())->seedTemplates();
        (new AddReportsCatalog(20261207000000))->setAdapter($environment->getAdapter())->seedTemplates();
    }
}
