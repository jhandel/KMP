<?php
declare(strict_types=1);

namespace Reports\Test\TestCase\Controller;

use App\Model\Table\AppSettingsTable;
use App\Test\TestCase\Support\HttpIntegrationTestCase;
use Cake\Cache\Cache;
use Reports\Model\Entity\Form;
use Reports\Services\FormVersionService;

/**
 * Report form designer pages and their JSON endpoints.
 *
 * @uses \Reports\Controller\FormsController
 */
class FormsControllerTest extends HttpIntegrationTestCase
{
    private FormVersionService $versions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->switchReports(true);
        $this->authenticateAsSuperUser();
        $this->versions = new FormVersionService();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Cache::clear('default');
        AppSettingsTable::clearRequestCaches();
    }

    public function testPagesAreUnavailableWhileTheModuleIsOff(): void
    {
        $this->switchReports(false);

        $this->get('/reports/forms');

        $this->assertRedirectContains('/members/view/');
        $this->assertFlashMessage('Reports is not enabled for this kingdom.', 'flash');
    }

    public function testIndexShowsTheGridAndAddButton(): void
    {
        $this->get('/reports');

        $this->assertResponseOk();
        $this->assertResponseContains('Report Forms');
        $this->assertResponseContains('report-forms-grid');
        $this->assertResponseContains('/reports/forms/add');
    }

    public function testGridListsFormsWithTheirStatus(): void
    {
        $this->makeForm('Chatelaine Quarterly');

        $this->configRequest(['headers' => ['Turbo-Frame' => 'report-forms-grid-table']]);
        $this->get('/reports/forms/grid-data');

        $this->assertResponseOk();
        $this->assertResponseContains('Chatelaine Quarterly');
        $this->assertResponseContains('Draft, not published');
    }

    public function testAddCreatesAFormWithADraftAndOpensTheDesigner(): void
    {
        $this->post('/reports/forms/add', ['name' => 'Seneschal Monthly', 'category' => 'Monthly', 'department_id' => '']);

        $form = $this->getTableLocator()->get('Reports.Forms')->find()->where(['name' => 'Seneschal Monthly'])->first();
        $this->assertInstanceOf(Form::class, $form);
        $this->assertRedirect(['plugin' => 'Reports', 'controller' => 'Forms', 'action' => 'view', $form->id]);
        $this->assertNotNull($this->versions->draft($form));
    }

    public function testAddShowsErrorsForADuplicateName(): void
    {
        $this->makeForm('Herald Report');

        $this->post('/reports/forms/add', ['name' => 'herald report', 'department_id' => '']);

        $this->assertResponseOk();
        $this->assertResponseContains('Another form already has this name.');
    }

    public function testDesignerRendersTabsAndDesignerSettings(): void
    {
        $form = $this->makeForm('A&S Report');

        $this->get("/reports/forms/view/{$form->id}");

        $this->assertResponseOk();
        foreach (['nav-fields-tab', 'nav-logic-tab', 'nav-preview-tab', 'nav-versions-tab'] as $tab) {
            $this->assertResponseContains($tab);
        }
        $this->assertResponseContains('data-controller="detail-tabs reports-form-designer"');
        $this->assertResponseContains('data-reports-form-designer-editable-value="true"');
        $this->assertResponseContains('/reports/forms/save-draft/' . $form->id);
        $this->assertResponseContains('Save and publish');
        $this->assertResponseContains('Delete form');
    }

    public function testBrowserNeedsStateToSaveOrPublish(): void
    {
        $form = $this->makeForm('Missing state');
        $initial = $this->versions->stateToken($form);
        foreach (['save-draft', 'publish'] as $action) {
            foreach ([[], ['state' => ''], ['state' => ['bad']]] as $data) {
                $this->post("/reports/forms/$action/{$form->id}", $data + ['schema' => json_encode($this->schema())]);
                $this->assertResponseCode(409);
                $this->assertSame($initial, $this->versions->stateToken($form));
            }
        }
    }

    public function testDiscardAndDeleteRefuseAnInterveningSave(): void
    {
        foreach (['delete', 'discard-draft'] as $action) {
            $form = $this->makeForm('Stale ' . $action);
            if ($action === 'discard-draft') {
                $this->versions->saveDraft($form, $this->schema());
                $this->versions->publish($form, null, self::ADMIN_MEMBER_ID);
                $this->versions->draftOrStart($form);
            }
            $url = "/reports/forms/$action/{$form->id}";
            $previous = $this->versions->stateToken($form);
            $schema = $this->schema();
            $schema['sections'][0]['title'] = 'Intervening save';
            $this->versions->saveDraft($form, $schema);
            $current = $this->versions->stateToken($form);
            $this->assertNotSame($previous, $current);
            foreach ([[], ['state' => $previous]] as $data) {
                $this->post($url, $data);
                $this->assertRedirectContains("/reports/forms/view/{$form->id}?tab=versions");
                $this->assertSame($current, $this->versions->stateToken($form));
            }
            $this->get("/reports/forms/view/{$form->id}");
            $this->assertResponseContains('name="state" value="' . $current . '"');
            $this->post($url, ['state' => $current]);
            $this->assertNull($this->versions->draft($form));
        }
    }

    public function testSaveDraftStoresAValidSchema(): void
    {
        $form = $this->makeForm('Chatelaine');

        $this->post("/reports/forms/save-draft/{$form->id}", [
            'schema' => json_encode($this->schema()),
            'state' => $this->versions->stateToken($form),
        ]);

        $this->assertResponseOk();
        $this->assertContentType('application/json');
        $body = json_decode((string)$this->_response->getBody(), true);
        $this->assertSame(
            ['saved' => true, 'message' => 'Draft saved.', 'state' => $this->versions->stateToken($form)],
            $body,
        );
        $draft = $this->versions->draft($form);
        $this->assertSame('newcomers', $draft?->schema['sections'][0]['fields'][0]['key']);
    }

    public function testSaveDraftReturnsProblemsWithPaths(): void
    {
        $form = $this->makeForm('Chatelaine');
        $schema = $this->schema();
        $schema['sections'][0]['fields'][1]['show_if'] = ['field' => 'missing', 'equals' => true];

        $this->post("/reports/forms/save-draft/{$form->id}", [
            'schema' => json_encode($schema),
            'state' => $this->versions->stateToken($form),
        ]);

        $this->assertResponseCode(422);
        $body = json_decode((string)$this->_response->getBody(), true);
        $this->assertSame('sections.0.fields.1.show_if.field', $body['errors'][0]['path']);
    }

    public function testALateDraftSaveIsAConflictTheDesignerCanActOn(): void
    {
        $form = $this->makeForm('Chatelaine');
        $this->assertSame([], $this->versions->saveDraft($form, $this->schema()));
        $forms = $this->getTableLocator()->get('Reports.Forms');
        // The designer's page was opened on the draft...
        $opened = $this->versions->stateToken($form);
        $late = $this->schema();
        $late['sections'][0]['fields'][0]['label'] = 'Changed after publication';

        // ...and someone else published it before this save arrived.
        $this->assertSame([], $this->versions->publish($forms->get($form->id), 'First', self::ADMIN_MEMBER_ID));
        $publishedId = (int)$forms->get($form->id)->current_version_id;
        $versions = $this->getTableLocator()->get('Reports.FormVersions');
        $published = $versions->get($publishedId)->schema;

        foreach (['save-draft', 'publish'] as $action) {
            $this->post("/reports/forms/$action/{$form->id}", ['schema' => json_encode($late), 'state' => $opened]);

            $this->assertResponseCode(409, $action);
            $this->assertContentType('application/json');
            $body = json_decode((string)$this->_response->getBody(), true);
            $this->assertTrue($body['conflict']);
            $this->assertSame(
                'Someone else saved or published this form after you opened it. Nothing of yours was saved.',
                $body['message'],
            );
            $this->assertSame($publishedId, $body['published']);
            $this->assertSame($this->versions->stateToken($forms->get($form->id)), $body['state']);
            $this->assertEquals($published, $versions->get($publishedId)->schema, 'The published version is untouched');
            $this->assertNull($this->versions->draft($forms->get($form->id)), 'Nothing was saved');
            $this->assertSame($publishedId, (int)$forms->get($form->id)->current_version_id);
        }

        // Saving again with the state the refusal handed back is the designer's decision to keep their work:
        // it becomes a new draft, and the published version still stands.
        $this->post("/reports/forms/save-draft/{$form->id}", ['schema' => json_encode($late), 'state' => $body['state']]);
        $this->assertResponseOk();
        $saved = json_decode((string)$this->_response->getBody(), true);
        $this->assertTrue($saved['saved']);
        $this->assertNotSame($body['state'], $saved['state']);
        $this->assertEquals($published, $versions->get($publishedId)->schema);
        $this->assertSame(
            'Changed after publication',
            $this->versions->draft($forms->get($form->id))?->schema['sections'][0]['fields'][0]['label'],
        );
    }

    public function testTheDesignerPageCarriesTheStateItWasOpenedWith(): void
    {
        $form = $this->makeForm('Chatelaine');
        $this->assertSame([], $this->versions->saveDraft($form, $this->schema()));

        $this->get("/reports/forms/view/{$form->id}");

        $this->assertResponseOk();
        $this->assertResponseContains(
            'data-reports-form-designer-state-value="' . $this->versions->stateToken($form) . '"',
        );
    }

    public function testPublishSavesAndPublishesTheDraft(): void
    {
        $form = $this->makeForm('Chatelaine');

        $this->post("/reports/forms/publish/{$form->id}", [
            'schema' => json_encode($this->schema()),
            'change_summary' => '  First version  ',
            'state' => $this->versions->stateToken($form),
        ]);

        $this->assertResponseOk();
        $body = json_decode((string)$this->_response->getBody(), true);
        $this->assertTrue($body['published']);
        $this->assertStringContainsString("/reports/forms/view/{$form->id}?tab=versions", $body['redirect']);
        $form = $this->getTableLocator()->get('Reports.Forms')->get($form->id, contain: ['CurrentVersions']);
        $this->assertSame('First version', $form->current_version->change_summary);
        $this->assertNull($this->versions->draft($form));
    }

    public function testPublishRefusesAFormWithoutQuestions(): void
    {
        $form = $this->makeForm('Empty');

        $this->post("/reports/forms/publish/{$form->id}", [
            'change_summary' => '',
            'state' => $this->versions->stateToken($form),
        ]);

        $this->assertResponseCode(422);
        $body = json_decode((string)$this->_response->getBody(), true);
        $this->assertSame('Add at least one question before publishing.', $body['errors'][0]['message']);
    }

    public function testPreviewRendersTheFormWithShowRulesAndTables(): void
    {
        $form = $this->makeForm('Chatelaine');

        $this->post("/reports/forms/preview/{$form->id}", ['schema' => json_encode($this->schema())]);

        $this->assertResponseOk();
        $this->assertResponseContains('data-controller="reports-form"');
        $this->assertResponseContains('data-reports-preview-form');
        $this->assertResponseContains('name="answers[newcomers]"');
        $this->assertResponseContains('data-show-if="{&quot;field&quot;:&quot;demo_soon&quot;,&quot;equals&quot;:true}"');
        $this->assertResponseContains('data-reports-form-row-template');
        $this->assertResponseContains('answers[practices][__ROW__][attendance]');
        $this->assertResponseContains('/members/auto-complete');
        $this->assertResponseContains('Only people allowed to see sensitive answers can read this answer.');
        $this->assertResponseContains('I confirm this report is accurate.');
        $this->assertResponseNotContains('<html');
    }

    public function testPreviewExplainsStructuralProblems(): void
    {
        $form = $this->makeForm('Chatelaine');

        $this->post("/reports/forms/preview/{$form->id}", ['schema' => json_encode(['sections' => 'nope'])]);

        $this->assertResponseOk();
        $this->assertResponseContains('The preview can');
        $this->assertResponseContains('The form must have a list of sections.');
    }

    public function testCompareListsChangedQuestions(): void
    {
        $form = $this->makeForm('Chatelaine');
        $this->versions->saveDraft($form, $this->schema());
        $this->versions->publish($form, 'v1', self::ADMIN_MEMBER_ID);
        $schema = $this->schema();
        $schema['sections'][0]['fields'][0]['label'] = 'Newcomers this quarter';
        $this->versions->saveDraft($form, $schema);

        $this->get("/reports/forms/compare/{$form->id}?from=1&to=2");

        $this->assertResponseOk();
        $this->assertResponseContains('Newcomers this quarter');
        $this->assertResponseContains('Changed');
        $this->assertResponseContains('Label');
    }

    public function testRetiredFormsCannotBeEditedButCanBeRestored(): void
    {
        $form = $this->makeForm('Chatelaine');
        $this->versions->saveDraft($form, $this->schema());
        $this->versions->publish($form, null, self::ADMIN_MEMBER_ID);

        $this->post("/reports/forms/retire/{$form->id}");
        $this->assertRedirectContains("/reports/forms/view/{$form->id}?tab=versions");

        $this->post("/reports/forms/save-draft/{$form->id}", [
            'schema' => json_encode($this->schema()),
            'state' => $this->versions->stateToken($form),
        ]);
        $this->assertResponseCode(422);

        $this->post("/reports/forms/restore/{$form->id}");
        $restored = $this->getTableLocator()->get('Reports.Forms')->get($form->id);
        $this->assertNull($restored->retired_at);
    }

    public function testOnlyUnpublishedFormsCanBeDeleted(): void
    {
        $draftOnly = $this->makeForm('Draft only');
        $published = $this->makeForm('Published');
        $this->versions->saveDraft($published, $this->schema());
        $this->versions->publish($published, null, self::ADMIN_MEMBER_ID);
        $forms = $this->getTableLocator()->get('Reports.Forms');

        $this->post("/reports/forms/delete/{$draftOnly->id}", [
            'state' => $this->versions->stateToken($draftOnly),
        ]);
        $this->assertRedirect(['plugin' => 'Reports', 'controller' => 'Forms', 'action' => 'index']);
        $this->assertFalse($forms->exists(['id' => $draftOnly->id]));

        $this->post("/reports/forms/delete/{$published->id}", [
            'state' => $this->versions->stateToken($published),
        ]);
        $this->assertTrue($forms->exists(['id' => $published->id]));
    }

    public function testMembersWithoutThePermissionCannotOpenTheDesigner(): void
    {
        $form = $this->makeForm('Chatelaine');
        $this->authenticateAsMember(self::TEST_MEMBER_BRYCE_ID);

        $this->get("/reports/forms/view/{$form->id}");

        $this->assertNotSame(200, $this->_response->getStatusCode());
        $this->assertResponseNotContains('reports-form-designer');

        $this->post("/reports/forms/save-draft/{$form->id}", [
            'schema' => json_encode($this->schema()),
            'state' => $this->versions->stateToken($form),
        ]);
        $this->assertNotSame(200, $this->_response->getStatusCode());
        $this->assertSame(1, $this->versions->draft($form)?->version);
        $this->assertSame([], $this->versions->draft($form)?->schema['sections'][0]['fields']);
    }

    public function testGatheringSearchReturnsOptions(): void
    {
        $form = $this->makeForm('Chatelaine');
        $gathering = $this->getTableLocator()->get('Gatherings')->find()->select(['name'])->first();
        $this->assertNotNull($gathering, 'The seed has gatherings.');

        $this->get("/reports/forms/gatherings/{$form->id}?q=" . rawurlencode(mb_substr((string)$gathering->name, 0, 4)));

        $this->assertResponseOk();
        $this->assertResponseContains('role="option"');
        $this->assertResponseContains('data-ac-value=');
    }

    /**
     * Turn the Reports module on or off through the inherited app setting.
     */
    private function switchReports(bool $on): void
    {
        $settings = $this->getTableLocator()->get('AppSettings');
        assert($settings instanceof AppSettingsTable);
        $settings->setAppSetting('Plugin.Reports.Active', $on ? 'yes' : 'no', null, true);
        Cache::clear('default');
        AppSettingsTable::clearRequestCaches();
    }

    private function makeForm(string $name): Form
    {
        $form = $this->versions->create(['name' => $name]);
        $this->assertFalse($form->hasErrors());

        return $form;
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        return ['sections' => [
            ['key' => 'group', 'title' => 'Group health', 'fields' => [
                ['key' => 'newcomers', 'type' => 'number', 'label' => 'Newcomers', 'required' => true, 'min' => 0],
                ['key' => 'demo_soon', 'type' => 'yes_no', 'label' => 'Demo coming up?'],
                [
                    'key' => 'ready',
                    'type' => 'checklist',
                    'label' => 'Readiness',
                    'options' => ['Tent', 'Loaner gear'],
                    'show_if' => ['field' => 'demo_soon', 'equals' => true],
                ],
                ['key' => 'practices', 'type' => 'table', 'label' => 'Practices', 'min_rows' => 1, 'columns' => [
                    ['key' => 'date', 'label' => 'Date', 'type' => 'date'],
                    ['key' => 'attendance', 'label' => 'Attendance', 'type' => 'number'],
                    ['key' => 'marshal', 'label' => 'Marshal', 'type' => 'member'],
                ]],
                ['key' => 'injury', 'type' => 'textarea', 'label' => 'Injury details', 'sensitive' => true],
                ['key' => 'office', 'type' => 'office', 'label' => 'Office', 'filter' => ['department_ids' => [1]]],
                ['key' => 'confirm', 'type' => 'attestation', 'statement' => 'I confirm this report is accurate.'],
            ]],
        ]];
    }
}
