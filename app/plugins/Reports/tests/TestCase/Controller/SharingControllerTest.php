<?php
declare(strict_types=1);

namespace Reports\Test\TestCase\Controller;

use App\Model\Table\AppSettingsTable;
use App\Test\TestCase\Support\HttpIntegrationTestCase;
use Cake\Cache\Cache;
use Reports\Model\Entity\Form;
use Reports\Services\FormExport;
use Reports\Services\FormImport;
use Reports\Services\FormVersionService;
use Reports\Services\TemplateLibrary;
use Reports\Test\TestCase\TemplateLibraryTrait;

/**
 * Export, import with the mapping step, Start from a template, the newer-version notice and sharing a form
 * with the template library.
 */
class SharingControllerTest extends HttpIntegrationTestCase
{
    use TemplateLibraryTrait;

    private const MARSHALLATE = 3;

    private const KINGDOM_RAPIER_MARSHAL = 3;

    private TemplateLibrary $library;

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
        $this->library = new TemplateLibrary($this->useLibraryDatabase());
    }

    protected function tearDown(): void
    {
        $this->restoreLibraryDatabase();
        parent::tearDown();
        Cache::clear('default');
        AppSettingsTable::clearRequestCaches();
    }

    public function testExportDownloadsTheFormByName(): void
    {
        $formId = $this->publishedForm('Export Controller Report');
        $this->authenticateAsSuperUser();

        $this->get('/reports/sharing/export/' . $formId);
        $this->assertResponseOk();
        $this->assertResponseContains('name="settings"');
        $this->assertResponseContains('Version 1');

        $this->get('/reports/sharing/export/' . $formId . '?download=1&version=1&settings=1');
        $this->assertResponseOk();
        $this->assertContentType('application/json');
        $this->assertHeaderContains('Content-Disposition', 'export-controller-report-v1.json');
        $document = json_decode((string)$this->_response->getBody(), true);
        $this->assertSame('Export Controller Report', $document['name']);
        $this->assertSame(['Marshallate'], $document['schema']['sections'][0]['fields'][0]['filter']['department_ids']);
        $this->assertArrayHasKey('catalog', $document);
    }

    public function testImportMapsNamesTheKingdomDoesNotHave(): void
    {
        $document = (new FormExport())->export($this->form($this->publishedForm('Import Source Report')));
        $document['schema']['sections'][0]['fields'][0]['filter']['department_ids'] = ['Martial Office'];
        $json = (string)json_encode($document);
        $this->authenticateAsSuperUser();

        $this->get('/reports/sharing/import');
        $this->assertResponseOk();
        $this->assertResponseContains('name="document_file"');

        $this->post('/reports/sharing/import', ['step' => 'upload', 'document_text' => $json]);
        $this->assertResponseOk();
        $this->assertResponseContains('Martial Office');
        $this->assertResponseContains('Not found');
        $this->assertResponseContains('name="map[department][0]"');
        $this->assertResponseContains('1 name wasn\'t found here.');

        $this->post('/reports/sharing/import', [
            'step' => 'confirm',
            'document' => $json,
            'name' => 'Imported Controller Report',
            'department_id' => (string)self::MARSHALLATE,
            'with_settings' => '0',
            'map' => ['department' => [(string)self::MARSHALLATE]],
        ]);
        $form = $this->getTableLocator()->get('Reports.Forms')->find()
            ->where(['name' => 'Imported Controller Report'])
            ->firstOrFail();
        $this->assertRedirectContains('/reports/forms/view/' . $form->id);
        $this->assertFlashMessage('The form was imported as a draft. Review it, then publish it.');
        $draft = (new FormVersionService())->draft($form);
        $this->assertSame([self::MARSHALLATE], $draft->schema['sections'][0]['fields'][0]['filter']['department_ids']);
        $this->assertNull($form->current_version_id);
    }

    public function testImportAsksBeforeDroppingALimitWithAnUnmatchedName(): void
    {
        $document = (new FormExport())->export($this->form($this->publishedForm('Limited Source Report')));
        $document['schema']['sections'][0]['fields'][0]['filter']['department_ids'] = ['Martial Office'];
        $json = (string)json_encode($document);
        $forms = $this->getTableLocator()->get('Reports.Forms');
        $this->authenticateAsSuperUser();
        $confirm = [
            'step' => 'confirm',
            'document' => $json,
            'name' => 'Limited Copy',
            'department_id' => (string)self::MARSHALLATE,
            'with_settings' => '0',
            'map' => ['department' => ['']],
        ];

        // The mapping page says up front what leaving the name out would do.
        $this->post('/reports/sharing/import', ['step' => 'upload', 'document_text' => $json]);
        $this->assertResponseOk();
        $this->assertResponseContains('Limits that would be lost');
        $this->assertResponseContains(
            'The question &quot;Office&quot; is limited to these departments: Martial Office. '
            . 'Without a match the limit would be dropped.',
        );
        $this->assertResponseContains('id="reports-allow-broader"');

        // Leaving it out without saying so creates nothing, and the page asks again with the choice kept.
        $this->post('/reports/sharing/import', $confirm);
        $this->assertResponseOk();
        $this->assertResponseContains('Match them, or confirm that the wider scope is what you want.');
        $this->assertResponseContains('Limits that would be lost');
        $this->assertResponseContains('value="Limited Copy"');
        $this->assertFalse($forms->exists(['name' => 'Limited Copy']));

        // The choice counts only for the limits the page listed when it was made.
        $this->assertMatchesRegularExpression(
            '/name="limits_shown"[^>]*value="([0-9a-f]{64})"/',
            (string)$this->_response->getBody(),
        );
        preg_match('/name="limits_shown"[^>]*value="([0-9a-f]{64})"/', (string)$this->_response->getBody(), $shown);
        $this->assertResponseNotRegExp('/id="reports-allow-broader"[^>]*checked/');
        foreach ([[], ['limits_shown' => str_repeat('0', 64)]] as $other) {
            $this->post('/reports/sharing/import', ['allow_broader' => '1'] + $other + $confirm);
            $this->assertResponseOk();
            $this->assertResponseContains('Limits that would be lost');
            $this->assertResponseNotRegExp('/id="reports-allow-broader"[^>]*checked/');
            $this->assertFalse($forms->exists(['name' => 'Limited Copy']));
        }

        // Saying so imports it, with a note of what to check before publishing.
        $this->post('/reports/sharing/import', ['allow_broader' => '1', 'limits_shown' => $shown[1]] + $confirm);
        $form = $forms->find()->where(['name' => 'Limited Copy'])->firstOrFail();
        $this->assertRedirectContains('/reports/forms/view/' . $form->id);
        $draft = (new FormVersionService())->draft($form);
        $this->assertSame([], $draft->schema['sections'][0]['fields'][0]['filter']['department_ids']);
        $this->assertFlashMessage(
            'The question "Office" is no longer limited (Martial Office had no match). Check it before you publish.',
        );
    }

    public function testImportRefusesABadFileAndAnUnmanagedDepartment(): void
    {
        $this->authenticateAsSuperUser();
        $this->post('/reports/sharing/import', ['step' => 'upload', 'document_text' => '{"hello": "world"}']);
        $this->assertResponseOk();
        $this->assertResponseContains('The file has no form name.');

        $json = (string)json_encode((new FormExport())->export($this->form($this->publishedForm('Department Check'))));
        $this->post('/reports/sharing/import', [
            'step' => 'confirm',
            'document' => $json,
            'name' => 'Department Check Copy',
            'department_id' => '',
        ]);
        $this->assertResponseOk();
        $this->assertResponseContains('Choose a department whose forms you manage.');
        $this->assertFalse($this->getTableLocator()->get('Reports.Forms')->exists(['name' => 'Department Check Copy']));
    }

    public function testMembersWithoutFormRightsCannotImport(): void
    {
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);

        $this->get('/reports/sharing/import');

        $this->assertResponseCode(302);
    }

    public function testStartingFromATemplateRemembersItAndShowsANewerVersion(): void
    {
        $document = (new FormExport())->export($this->form($this->publishedForm('Template Source Report')), null, false);
        $document['name'] = 'Library Rapier Report';
        $template = $this->library->publish($document, 'admin@example.org');
        $this->authenticateAsSuperUser();

        $this->get('/reports/sharing/templates');
        $this->assertResponseOk();
        $this->assertResponseContains('Library Rapier Report');
        $this->assertResponseContains('/reports/sharing/use-template/' . $template['id']);

        $this->get('/reports/sharing/template/' . $template['id']);
        $this->assertResponseOk();
        $this->assertResponseContains('Notes');

        $this->get('/reports/sharing/use-template/' . $template['id']);
        $this->assertResponseOk();
        $this->assertResponseContains('Template version 1');
        $this->assertResponseContains('name="template_id"');

        $this->post('/reports/sharing/import', [
            'step' => 'confirm',
            'template_id' => $template['id'],
            'name' => 'Our Rapier Report',
            'department_id' => (string)self::MARSHALLATE,
        ]);
        $form = $this->getTableLocator()->get('Reports.Forms')->find()->where(['name' => 'Our Rapier Report'])->firstOrFail();
        $this->assertRedirectContains('/reports/forms/view/' . $form->id);
        $this->assertSame($template['id'], $form->source_template_id);
        $this->assertSame(1, (int)$form->source_template_version);

        $this->get('/reports/forms/view/' . $form->id);
        $this->assertResponseOk();
        $this->assertResponseNotContains('has a newer version');

        $this->library->publish($document, 'admin@example.org', $template['id'], 'Added a question');
        $this->get('/reports/forms/view/' . $form->id);
        $this->assertResponseOk();
        $this->assertResponseContains('The template this form started from has a newer version (2; this form started from version 1).');

        $this->get('/reports/sharing/download-template/' . $template['id']);
        $this->assertResponseOk();
        $this->assertSame(2, json_decode((string)$this->_response->getBody(), true)['version']);

        $this->library->setStatus($template['id'], TemplateLibrary::WITHDRAWN);
        $this->get('/reports/sharing/use-template/' . $template['id']);
        $this->assertResponseCode(404);
    }

    public function testAPublishedFormIsSharedWithTheLibrary(): void
    {
        $formId = $this->publishedForm('Shared Controller Report');
        $this->authenticateAsSuperUser();

        $this->get('/reports/sharing/share/' . $formId);
        $this->assertResponseOk();
        $this->assertResponseContains('name="note"');

        $this->post('/reports/sharing/share/' . $formId, ['with_settings' => '1', 'note' => 'We use this every month.']);
        $this->assertRedirectContains('/reports/forms/view/' . $formId);
        $submissions = $this->library->submissions(TemplateLibrary::PENDING);
        $this->assertCount(1, $submissions);
        $this->assertSame('Shared Controller Report', $submissions[0]['form_name']);
        $this->assertSame('We use this every month.', $submissions[0]['note']);
        $submission = $this->library->submission((string)$submissions[0]['id']);
        $this->assertSame(['Marshallate'], $submission['document']['schema']['sections'][0]['fields'][0]['filter']['department_ids']);
        $this->assertNull(FormImport::problem($submission['document']));
    }

    private function publishedForm(string $name): int
    {
        $service = new FormVersionService();
        $form = $service->create(['name' => $name, 'department_id' => self::MARSHALLATE]);
        $this->assertSame([], $service->saveDraft($form, ['sections' => [[
            'key' => 'main',
            'title' => 'Main',
            'fields' => [
                ['key' => 'office', 'type' => 'office', 'label' => 'Office', 'filter' => ['department_ids' => [self::MARSHALLATE]]],
                ['key' => 'notes', 'type' => 'textarea', 'label' => 'Notes'],
            ],
        ]]]));
        $this->assertSame([], $service->publish($form, 'First', self::ADMIN_MEMBER_ID));

        return (int)$form->id;
    }

    private function form(int $id): Form
    {
        /** @var \Reports\Model\Entity\Form */
        return $this->getTableLocator()->get('Reports.Forms')->get($id, contain: ['CurrentVersions']);
    }
}
