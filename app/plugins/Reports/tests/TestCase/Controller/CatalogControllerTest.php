<?php
declare(strict_types=1);

namespace Reports\Test\TestCase\Controller;

use App\Model\Table\AppSettingsTable;
use App\Test\TestCase\Support\HttpIntegrationTestCase;
use Cake\Cache\Cache;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\DateTime;
use Reports\Model\Entity\Form;
use Reports\Model\Entity\Submission;
use Reports\Services\CatalogSettings;
use Reports\Services\FormVersionService;
use Reports\Services\RetentionService;
use Reports\Services\SubmissionService;

/**
 * File a report (catalog, start, fill, recipient preview) and the designer's Who files and who receives and
 * Confirmation tabs.
 *
 * @uses \Reports\Controller\SubmissionsController
 * @uses \Reports\Controller\FormsController
 */
class CatalogControllerTest extends HttpIntegrationTestCase
{
    private const KINGDOM_EARL_MARSHAL = 2;

    private const LOCAL_SENESCHAL = 31;

    private const ELFSEA = 29;

    /** A gathering in the Barony of Elfsea. */
    private const ELFSEA_GATHERING = 1123;

    private const IRIS = 2878;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->switchReports(true);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Cache::clear('default');
        AppSettingsTable::clearRequestCaches();
    }

    public function testMemberFilesAGatheringReportFromTheCatalog(): void
    {
        $form = $this->catalogForm('Incident Report', [
            'catalog_enabled' => true,
            'filing_rules' => [['type' => 'any_member']],
            'anchor' => ['type' => 'gathering'],
            'route_to' => ['by' => 'office', 'office_ids' => [self::KINGDOM_EARL_MARSHAL]],
            'confirmation_message' => 'Email photos to the marshal.',
        ]);
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);

        $this->get('/reports/submissions/catalog');
        $this->assertResponseOk();
        $this->assertResponseContains('Incident Report');
        $this->assertResponseContains('/reports/submissions/start/' . $form->id);

        $this->get('/reports/submissions/start/' . $form->id);
        $this->assertResponseOk();
        $this->assertResponseContains('name="gathering_id"');

        $this->post('/reports/submissions/start/' . $form->id, ['gathering_id' => '']);
        $this->assertResponseOk();
        $this->assertResponseContains('Choose the gathering the report is about.');

        $this->post('/reports/submissions/start/' . $form->id, ['gathering_id' => (string)self::ELFSEA_GATHERING]);
        $this->assertRedirectContains('/reports/submissions/fill/');
        $submission = $this->latestSubmission($form);
        $this->assertSame(self::ELFSEA_GATHERING, $submission->gathering_id);
        $this->assertSame(self::ELFSEA, $submission->anchor_branch_id);

        $this->get('/reports/submissions/fill/' . $submission->id);
        $this->assertResponseOk();
        $this->assertResponseContains('name="answers[notes]"');
        $this->assertResponseContains('Who receives this report');
        $this->assertResponseContains('data-controller="reports-recipients"');

        $this->post('/reports/submissions/recipients/' . $submission->id, ['answers' => ['notes' => 'Draft']]);
        $this->assertResponseOk();
        $this->assertResponseContains('Kingdom Earl Marshal');

        // A saved picker answer is shown again by name when the draft reopens.
        $this->post('/reports/submissions/fill/' . $submission->id, [
            'state' => (new SubmissionService())->stateToken($this->latestSubmission($form)),
            'intent' => 'save',
            'answers' => ['event' => (string)self::ELFSEA_GATHERING, 'notes' => 'Draft'],
        ]);
        $this->assertRedirectContains('/reports/submissions/fill/' . $submission->id);
        $gathering = $this->getTableLocator()->get('Gatherings')->get(self::ELFSEA_GATHERING);
        $this->get('/reports/submissions/fill/' . $submission->id);
        $this->assertResponseContains('data-ac-init-selection-value=');
        $this->assertResponseContains(h((string)$gathering->name));

        $this->post('/reports/submissions/fill/' . $submission->id, [
            'state' => (new SubmissionService())->stateToken($this->latestSubmission($form)),
            'intent' => 'submit',
            'answers' => ['notes' => 'A tent pole fell.'],
        ]);
        $this->assertRedirectContains('/reports/submissions/view/' . $submission->id);
        $this->assertSession($submission->id, 'Reports.submitted');
        $submission = $this->getTableLocator()->get('Reports.Submissions')->get($submission->id);
        $this->assertSame(Submission::STATUS_SUBMITTED, $submission->status);
        $this->assertSame(self::KINGDOM_EARL_MARSHAL, $submission->office_id);

        $this->get('/reports/submissions/view/' . $submission->id);
        $this->assertResponseOk();
        $this->assertResponseContains('A tent pole fell.');
    }

    public function testAReturnedCatalogReportThatWasRemovedIsNoLongerOfferedToItsFiler(): void
    {
        $form = $this->catalogForm('Incident Report', [
            'catalog_enabled' => true,
            'filing_rules' => [['type' => 'any_member']],
            'anchor' => ['type' => 'gathering'],
            'route_to' => ['by' => 'office', 'office_ids' => [self::KINGDOM_EARL_MARSHAL]],
        ]);
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->post('/reports/submissions/start/' . $form->id, ['gathering_id' => (string)self::ELFSEA_GATHERING]);
        $submission = $this->latestSubmission($form);
        $this->post('/reports/submissions/fill/' . $submission->id, [
            'state' => (new SubmissionService())->stateToken($this->latestSubmission($form)),
            'intent' => 'submit',
            'answers' => ['notes' => 'A tent pole fell.'],
        ]);
        $this->assertRedirectContains('/reports/submissions/view/' . $submission->id);
        $submissions = $this->getTableLocator()->get('Reports.Submissions');
        $submissions->updateAll(['status' => Submission::STATUS_RETURNED], ['id' => $submission->id]);
        $continue = '/reports/submissions/fill/' . $submission->id;
        foreach (['catalog', 'mine'] as $page) {
            $this->get('/reports/submissions/' . $page);
            $this->assertResponseContains($continue, $page);
        }

        $this->assertTrue((new RetentionService())->removeWhole(
            $submissions->get($submission->id),
            RetentionService::REASON_RETENTION,
        ));

        foreach (['catalog', 'mine'] as $page) {
            $this->get('/reports/submissions/' . $page);
            $this->assertResponseOk();
            $this->assertResponseNotContains($continue, $page);
        }
        $this->get('/reports/submissions/view/' . $submission->id);
        $this->assertResponseOk();
        $this->assertResponseContains('Returned, then removed');
        $this->assertResponseContains('nothing more can be filed for it');
        $this->assertResponseNotContains('The compliance view lists it');
        $this->assertResponseNotContains('A tent pole fell.');
        $this->get($continue);
        $this->assertRedirectContains('/pages/unauthorized');
    }

    public function testMembersWhoMatchNoRuleCannotStartAndOthersCannotFillADraft(): void
    {
        $restricted = $this->catalogForm('Seneschal Notes', [
            'catalog_enabled' => true,
            'filing_rules' => [['type' => 'holds_office', 'office_ids' => [self::LOCAL_SENESCHAL]]],
            'anchor' => ['type' => 'office'],
        ]);
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->get('/reports/submissions/start/' . $restricted->id);
        $this->assertResponseCode(403);
        $this->get('/reports/submissions/catalog');
        $this->assertResponseNotContains('Seneschal Notes');

        $open = $this->catalogForm('Open Notes', [
            'catalog_enabled' => true,
            'filing_rules' => [['type' => 'any_member']],
            'anchor' => ['type' => 'branch'],
            'route_to' => ['by' => 'office', 'office_ids' => [self::KINGDOM_EARL_MARSHAL]],
        ]);
        $this->post('/reports/submissions/start/' . $open->id, ['branch_id' => (string)self::ELFSEA]);
        $this->assertRedirectContains('/reports/submissions/fill/');
        $draft = $this->latestSubmission($open);

        $this->authenticateAsMember(self::IRIS);
        $this->get('/reports/submissions/fill/' . $draft->id);
        $this->assertNotSame(200, $this->_response->getStatusCode());
        $this->post('/reports/submissions/recipients/' . $draft->id, ['answers' => []]);
        $this->assertNotSame(200, $this->_response->getStatusCode());
    }

    public function testADraftStartedAsAnOfficeTheFilerLeftAsksForTheOfficeAgain(): void
    {
        $form = $this->catalogForm('Seneschal Notes', [
            'catalog_enabled' => true,
            'filing_rules' => [['type' => 'holds_office', 'office_ids' => [self::LOCAL_SENESCHAL]]],
            'anchor' => ['type' => 'office'],
        ]);
        $stargate = self::TEST_BRANCH_STARGATE_ID;
        // Bryce is Local Seneschal of Stargate.
        $this->authenticateAsMember(self::TEST_MEMBER_BRYCE_ID);
        $this->post('/reports/submissions/start/' . $form->id, ['seat' => self::LOCAL_SENESCHAL . ':' . $stargate]);
        $this->assertRedirectContains('/reports/submissions/fill/');
        $draft = $this->latestSubmission($form);
        $this->assertSame($stargate, $draft->branch_id);
        $file = '/reports/submissions/fill/' . $draft->id;
        $initial = (new SubmissionService())->stateToken($draft);
        $this->post($file, ['state' => $initial, 'intent' => 'save', 'answers' => ['notes' => 'First']]);
        $this->assertRedirectContains('/reports/submissions/fill/' . $draft->id);

        // He moves to Elfsea before finishing it.
        $connection = ConnectionManager::get('test');
        $now = DateTime::now();
        $connection->update(
            'officers_officers',
            ['status' => 'Released', 'expires_on' => $now->subDays(1)->format('Y-m-d H:i:s')],
            ['office_id' => self::LOCAL_SENESCHAL, 'branch_id IN' => [$stargate, self::ELFSEA], 'status' => 'Current'],
        );
        $connection->insertQuery('officers_officers', [
            'member_id' => self::TEST_MEMBER_BRYCE_ID,
            'branch_id' => self::ELFSEA,
            'office_id' => self::LOCAL_SENESCHAL,
            'status' => 'Current',
            'start_on' => $now->subDays(1)->format('Y-m-d H:i:s'),
            'expires_on' => $now->addYears(1)->format('Y-m-d H:i:s'),
            'is_emergency_replacement' => false,
            'approver_id' => self::ADMIN_MEMBER_ID,
            'approval_date' => $now->format('Y-m-d H:i:s'),
            'created' => $now->format('Y-m-d H:i:s'),
        ], ['is_emergency_replacement' => 'boolean'])->execute();
        $submissions = $this->getTableLocator()->get('Reports.Submissions');

        // Opening the draft, or submitting it from a page still open, leads to the choice. What was typed is kept.
        $this->get('/reports/submissions/fill/' . $draft->id);
        $this->assertRedirectContains('/reports/submissions/seat/' . $draft->id);
        $current = (new SubmissionService())->stateToken($this->latestSubmission($form));
        $this->post($file, ['state' => $initial, 'intent' => 'submit', 'answers' => ['notes' => 'Stale']]);
        $this->assertResponseCode(409);
        $this->assertResponseContains('Stale');
        $this->assertSame('First', $submissions->get($draft->id)->answers['notes']);
        $this->post($file, ['state' => $current, 'intent' => 'submit', 'answers' => ['notes' => 'Second']]);
        $this->assertRedirectContains('/reports/submissions/seat/' . $draft->id);
        $kept = $submissions->get($draft->id);
        $this->assertSame(Submission::STATUS_DRAFT, $kept->status, 'Not filed as an office he no longer holds');
        $this->assertSame($stargate, $kept->branch_id);
        $this->assertSame('Second', $kept->answers['notes']);

        $this->get('/reports/submissions/seat/' . $draft->id);
        $this->assertResponseOk();
        $this->assertResponseContains('Which office are you filing as?');
        $this->assertResponseContains('id="seat-' . self::LOCAL_SENESCHAL . '-' . self::ELFSEA . '"');
        $this->assertResponseNotContains('id="seat-' . self::LOCAL_SENESCHAL . '-' . $stargate . '"');

        // The old office is not a choice any more, and the problem is tied to the group of choices.
        $seat = '/reports/submissions/seat/' . $draft->id;
        $token = (new SubmissionService())->stateToken($kept);
        $this->assertResponseContains('name="state" value="' . $token . '"');
        $this->post($seat, ['state' => $token, 'seat' => self::LOCAL_SENESCHAL . ':' . $stargate]);
        $this->assertResponseOk();
        $this->assertResponseContains('aria-invalid="true" aria-describedby="seat-error"');
        $this->assertResponseContains('id="seat-error">Choose the office you are filing as.');
        $this->assertSame($stargate, $submissions->get($draft->id)->branch_id);

        $choice = ['seat' => self::LOCAL_SENESCHAL . ':' . self::ELFSEA];
        foreach ([[], ['state' => $current]] as $invalid) {
            $this->post($seat, $choice + $invalid);
            $this->assertSame($stargate, $submissions->get($draft->id)->branch_id);
        }
        $this->post($seat, $choice + ['state' => $token]);
        $this->assertRedirectContains('/reports/submissions/fill/' . $draft->id);
        $moved = $submissions->get($draft->id);
        $this->assertSame(self::LOCAL_SENESCHAL, $moved->office_id);
        $this->assertSame(self::ELFSEA, $moved->branch_id);
        $this->assertSame('Second', $moved->answers['notes']);
        $this->get('/reports/submissions/fill/' . $draft->id);
        $this->assertResponseOk();
        $this->assertResponseContains('name="answers[notes]"');

        // With no office the form's rules accept, the draft can't be filed at all.
        $connection->update(
            'officers_officers',
            ['status' => 'Released', 'expires_on' => $now->subDays(1)->format('Y-m-d H:i:s')],
            ['member_id' => self::TEST_MEMBER_BRYCE_ID, 'status' => 'Current'],
        );
        $this->get('/reports/submissions/fill/' . $draft->id);
        $this->assertNotSame(200, $this->_response->getStatusCode());
        $this->get('/reports/submissions/seat/' . $draft->id);
        $this->assertNotSame(200, $this->_response->getStatusCode());
    }

    public function testDesignerSavesCatalogSettingsAndTestsRouting(): void
    {
        $form = $this->draftForm('Injury Report');
        $this->authenticateAsSuperUser();

        $this->get("/reports/forms/view/{$form->id}");
        $this->assertResponseOk();
        $this->assertResponseContains('nav-catalog-tab');
        $this->assertResponseContains('nav-confirmation-tab');
        $this->assertResponseContains('data-controller="reports-catalog-settings"');

        $settings = [
            'catalog_enabled' => '1',
            'filing_rules' => [['type' => 'any_member']],
            'anchor' => ['type' => 'gathering', 'field' => 'event'],
            'route_to' => ['by' => 'office', 'office_ids' => [(string)self::KINGDOM_EARL_MARSHAL]],
        ];
        $this->post("/reports/forms/catalog-settings/{$form->id}", ['settings' => $settings]);
        $this->assertResponseOk();
        $body = json_decode((string)$this->_response->getBody(), true);
        $this->assertTrue($body['saved']);
        $this->assertStringContainsString('once a version is published', $body['message']);
        $saved = CatalogSettings::of($this->getTableLocator()->get('Reports.Forms')->get($form->id));
        $this->assertTrue($saved['catalog_enabled']);
        $this->assertSame(['type' => 'gathering', 'field' => 'event'], $saved['anchor']);

        $this->post("/reports/forms/catalog-settings/{$form->id}", ['settings' => [
            'anchor' => ['type' => 'gathering', 'field' => 'notes'],
        ] + $settings]);
        $this->assertResponseCode(422);
        $body = json_decode((string)$this->_response->getBody(), true);
        $this->assertStringContainsString('"notes"', $body['errors'][0]['message']);

        $this->post("/reports/forms/routing-test/{$form->id}", [
            'settings' => $settings,
            'branch_id' => (string)self::ELFSEA,
            'answers' => [],
        ]);
        $this->assertResponseOk();
        $this->assertResponseContains('Kingdom Earl Marshal');

        $this->post("/reports/forms/confirmation/{$form->id}", ['confirmation_message' => 'Send photos.']);
        $this->assertRedirectContains('tab=confirmation');
        $form = $this->getTableLocator()->get('Reports.Forms')->get($form->id);
        $this->assertSame('Send photos.', $form->confirmation_message);
        $this->assertTrue($form->catalog_enabled, 'Saving the message keeps the other settings.');
    }

    public function testLiveRoutingIsCheckedAgainstThePublishedVersionNotTheDraft(): void
    {
        $settings = [
            'catalog_enabled' => '1',
            'filing_rules' => [['type' => 'any_member']],
            'anchor' => ['type' => 'gathering', 'field' => 'event'],
            'route_to' => ['by' => 'office', 'office_ids' => [(string)self::KINGDOM_EARL_MARSHAL]],
        ];
        $form = $this->catalogForm('Injury Report', $settings);
        // The next draft adds a second gathering question; reports are still filed on the published version.
        $draft = $this->schema();
        $draft['sections'][0]['fields'][] = ['key' => 'second_event', 'type' => 'gathering', 'label' => 'Second event'];
        $this->assertSame([], (new FormVersionService())->saveDraft(
            $this->getTableLocator()->get('Reports.Forms')->get($form->id),
            $draft,
        ));
        $this->authenticateAsSuperUser();

        $this->post("/reports/forms/catalog-settings/{$form->id}", ['settings' => [
            'anchor' => ['type' => 'gathering', 'field' => 'second_event'],
        ] + $settings]);

        $this->assertResponseCode(422);
        $messages = array_column(json_decode((string)$this->_response->getBody(), true)['errors'], 'message');
        $this->assertStringContainsString('"second_event"', $messages[0]);
        $this->assertStringContainsString('publish the draft first', (string)end($messages));
        $saved = CatalogSettings::of($this->getTableLocator()->get('Reports.Forms')->get($form->id));
        $this->assertSame(['type' => 'gathering', 'field' => 'event'], $saved['anchor'], 'The live settings stand');

        // The routing tester answers for the published version too.
        $this->post("/reports/forms/routing-test/{$form->id}", [
            'settings' => ['anchor' => ['type' => 'gathering', 'field' => 'second_event']] + $settings,
            'branch_id' => (string)self::ELFSEA,
            'answers' => [],
        ]);
        $this->assertResponseOk();
        $this->assertResponseContains('second_event');

        // Once the draft is published, the same settings save.
        $this->assertSame([], (new FormVersionService())->publish(
            $this->getTableLocator()->get('Reports.Forms')->get($form->id),
            'Second',
            self::ADMIN_MEMBER_ID,
        ));
        $this->post("/reports/forms/catalog-settings/{$form->id}", ['settings' => [
            'anchor' => ['type' => 'gathering', 'field' => 'second_event'],
        ] + $settings]);
        $this->assertResponseOk();
        $saved = CatalogSettings::of($this->getTableLocator()->get('Reports.Forms')->get($form->id));
        $this->assertSame(['type' => 'gathering', 'field' => 'second_event'], $saved['anchor']);
    }

    public function testMembersWhoCannotEditTheFormCannotChangeItsCatalogSettings(): void
    {
        $form = $this->draftForm('Injury Report');
        $this->authenticateAsMember(self::TEST_MEMBER_BRYCE_ID);

        $this->post("/reports/forms/catalog-settings/{$form->id}", ['settings' => [
            'catalog_enabled' => '1',
            'filing_rules' => [['type' => 'any_member']],
            'anchor' => ['type' => 'office'],
        ]]);
        $this->assertNotSame(200, $this->_response->getStatusCode());
        $this->post("/reports/forms/confirmation/{$form->id}", ['confirmation_message' => 'Changed']);
        $form = $this->getTableLocator()->get('Reports.Forms')->get($form->id);
        $this->assertFalse((bool)$form->catalog_enabled);
        $this->assertNull($form->confirmation_message);
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        return ['sections' => [[
            'key' => 'main',
            'title' => 'What happened',
            'fields' => [
                ['key' => 'event', 'type' => 'gathering', 'label' => 'Event'],
                ['key' => 'notes', 'type' => 'textarea', 'label' => 'Notes', 'required' => true],
            ],
        ]]];
    }

    private function draftForm(string $name): Form
    {
        $service = new FormVersionService();
        $form = $service->create(['name' => $name]);
        $this->assertSame([], $service->saveDraft($form, $this->schema()));

        return $form;
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function catalogForm(string $name, array $settings): Form
    {
        $form = $this->draftForm($name);
        [$clean, $errors] = (new CatalogSettings())->fromInput($settings, $this->schema());
        $this->assertSame([], $errors);
        $form->patch($clean, ['guard' => false]);
        $this->getTableLocator()->get('Reports.Forms')->saveOrFail($form);
        $this->assertSame([], (new FormVersionService())->publish($form, 'First', self::ADMIN_MEMBER_ID));

        return $form;
    }

    private function latestSubmission(Form $form): Submission
    {
        /** @var \Reports\Model\Entity\Submission */
        return $this->getTableLocator()->get('Reports.Submissions')->find()
            ->where(['form_id' => $form->id])
            ->orderBy(['id' => 'DESC'])
            ->firstOrFail();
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
