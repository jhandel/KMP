<?php
declare(strict_types=1);

namespace Reports\Test\TestCase\Services;

use App\Test\TestCase\BaseTestCase;
use InvalidArgumentException;
use Reports\Model\Entity\Form;
use Reports\Services\CatalogSettings;
use Reports\Services\FormVersionConflictException;
use Reports\Services\FormVersionService;

class FormVersionServiceTest extends BaseTestCase
{
    private FormVersionService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new FormVersionService();
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(string $newcomersType = 'number'): array
    {
        return ['sections' => [[
            'key' => 'health',
            'title' => 'Group health',
            'fields' => [
                ['key' => 'newcomers', 'type' => $newcomersType, 'label' => 'Newcomers'],
                ['key' => 'summary', 'type' => 'textarea', 'label' => 'Summary'],
            ],
        ]]];
    }

    private function createForm(string $name = 'Local Chatelaine Report'): Form
    {
        $departmentId = $this->getTableLocator()->get('Officers.Departments')->find()->firstOrFail()->id;
        $form = $this->service->create(['name' => $name, 'department_id' => $departmentId]);
        $this->assertFalse($form->hasErrors(), json_encode($form->getErrors()) ?: '');

        return $form;
    }

    public function testCreateMakesAnEmptyDraftAndAStableSlug(): void
    {
        $form = $this->createForm();
        $twin = $this->service->create(['name' => 'local chatelaine report ']);
        $other = $this->service->create(['name' => 'Local Chatelaine Report!']);

        $draft = $this->service->draft($form);
        $this->assertNotNull($draft);
        $this->assertSame(1, $draft->version);
        $this->assertSame(FormVersionService::starterSchema(), $draft->schema);
        $this->assertSame('local-chatelaine-report', $form->slug);
        $this->assertArrayHasKey('uniqueName', $twin->getError('name'));
        $this->assertSame('local-chatelaine-report-2', $other->slug);
    }

    public function testPublishFreezesTheDraftAndEditingStartsANewOne(): void
    {
        $form = $this->createForm();
        $this->assertSame([], $this->service->saveDraft($form, $this->schema()));

        $this->assertSame([], $this->service->publish($form, ' First version ', self::ADMIN_MEMBER_ID));

        $form = $this->getTableLocator()->get('Reports.Forms')->get($form->id);
        $this->assertNull($this->service->draft($form));
        $this->assertNotNull($form->current_version_id);
        $published = $this->getTableLocator()->get('Reports.FormVersions')->get($form->current_version_id);
        $this->assertSame('First version', $published->change_summary);
        $this->assertSame(self::ADMIN_MEMBER_ID, $published->published_by);

        $draft = $this->service->draftOrStart($form);
        $this->assertSame(2, $draft->version);
        $this->assertSame($this->schema(), $draft->schema);
    }

    public function testPublishCannotAdoptAnotherDesignersInterveningSave(): void
    {
        $form = $this->createForm();
        $saved = $this->service->saveDraftWithState($form, $this->schema());
        $this->assertSame([], $saved['errors']);
        $this->assertSame($this->service->stateToken($form), $saved['state']);
        $displayed = $this->service->draft($form);
        $other = new FormVersionService();
        $this->assertSame([], $other->saveDraft($form, $this->schema('text')));
        $this->assertSame($saved['state'], FormVersionService::tokenForDraft($form, $displayed));
        $this->assertNotSame($saved['state'], $other->stateToken($form));

        $this->expectException(FormVersionConflictException::class);
        $this->service->publish($form, null, self::ADMIN_MEMBER_ID, $saved['state']);
    }

    public function testInvalidDraftIsNotSaved(): void
    {
        $form = $this->createForm();
        $broken = $this->schema();
        $broken['sections'][0]['fields'][1]['key'] = 'newcomers';

        $errors = $this->service->saveDraft($form, $broken);

        $this->assertNotEmpty($errors);
        $this->assertSame(FormVersionService::starterSchema(), $this->service->draft($form)?->schema);
    }

    public function testPublishRefusesEmptyFormsAndTypeChanges(): void
    {
        $form = $this->createForm();
        $this->assertNotEmpty($this->service->publish($form, null, self::ADMIN_MEMBER_ID), 'no questions');

        $this->service->saveDraft($form, $this->schema());
        $this->service->publish($form, null, self::ADMIN_MEMBER_ID);
        $this->service->saveDraft($form, $this->schema('text'));

        $errors = $this->service->publish($form, null, self::ADMIN_MEMBER_ID);

        $this->assertSame('newcomers', $errors[0]['key']);
        $this->assertSame(['newcomers' => 'number', 'summary' => 'textarea'], $this->service->publishedTypes($form));
    }

    public function testDiscardDeleteAndRetire(): void
    {
        $form = $this->createForm();
        $this->assertFalse($this->service->discardDraft($form, $this->service->stateToken($form)), 'the only version can\'t be discarded');

        $this->service->saveDraft($form, $this->schema());
        $this->service->publish($form, null, self::ADMIN_MEMBER_ID);
        $form = $this->getTableLocator()->get('Reports.Forms')->get($form->id);
        $this->service->draftOrStart($form);
        $this->assertTrue($this->service->discardDraft($form, $this->service->stateToken($form)));
        $this->assertFalse($this->service->deleteUnpublished($form, $this->service->stateToken($form)), 'published forms are retired, not deleted');

        $this->service->setRetired($form, true);
        $this->assertTrue($form->isRetired());
        $this->expectException(InvalidArgumentException::class);
        $this->service->draftOrStart($form);
    }

    public function testUnpublishedFormCanBeDeleted(): void
    {
        $form = $this->createForm();

        $this->assertTrue($this->service->deleteUnpublished($form, $this->service->stateToken($form)));
        $this->assertSame(0, $this->getTableLocator()->get('Reports.FormVersions')->find()->where(['form_id' => $form->id])->count());
    }

    public function testCompareListsAddedChangedAndRemovedFields(): void
    {
        $newer = $this->schema();
        $newer['sections'][0]['fields'][0]['required'] = true;
        $newer['sections'][0]['fields'][1] = ['key' => 'events', 'type' => 'number', 'label' => 'Events'];

        $changes = FormVersionService::compare($this->schema(), $newer);

        $this->assertSame([
            ['key' => 'newcomers', 'label' => 'Newcomers', 'change' => 'changed', 'details' => ['Required']],
            ['key' => 'events', 'label' => 'Events', 'change' => 'added', 'details' => []],
            ['key' => 'summary', 'label' => 'Summary', 'change' => 'removed', 'details' => []],
        ], $changes);
    }

    public function testAnOlderCopyOfTheFormNeverWritesToThePublishedVersion(): void
    {
        $forms = $this->getTableLocator()->get('Reports.Forms');
        $versions = $this->getTableLocator()->get('Reports.FormVersions');
        $form = $this->createForm();
        $this->assertSame([], $this->service->saveDraft($form, $this->schema()));
        // Loaded while version 1 was still a draft, then published by another request.
        $older = $forms->get($form->id);
        $this->assertSame([], (new FormVersionService())->publish($forms->get($form->id), 'First', self::ADMIN_MEMBER_ID));
        $publishedId = (int)$forms->get($form->id)->current_version_id;
        $this->assertNull($older->current_version_id);

        // Saving through the older copy, with no page state to compare, still starts a new draft.
        $later = $this->schema();
        $later['sections'][0]['fields'][1]['label'] = 'Changed later';
        $this->assertSame([], $this->service->saveDraft($older, $later));

        $this->assertSame('Summary', $versions->get($publishedId)->schema['sections'][0]['fields'][1]['label']);
        $draft = $this->service->draft($older);
        $this->assertNotNull($draft);
        $this->assertNotSame($publishedId, (int)$draft->id);
        $this->assertSame(2, (int)$draft->version);
        $this->assertSame($publishedId, (int)$older->current_version_id, 'The older copy was brought up to date');

        // Publishing through another older copy publishes that draft, not the version it remembers.
        $this->assertSame([], $this->service->publish($forms->get($form->id), 'Second', self::ADMIN_MEMBER_ID));
        $this->assertSame('Summary', $versions->get($publishedId)->schema['sections'][0]['fields'][1]['label']);
        $this->assertSame((int)$draft->id, (int)$forms->get($form->id)->current_version_id);
    }

    public function testPublishChecksTheSettingsSavedSinceTheFormWasLoaded(): void
    {
        $forms = $this->getTableLocator()->get('Reports.Forms');
        $withEvent = $this->schema();
        $withEvent['sections'][0]['fields'][] = ['key' => 'event', 'type' => 'gathering', 'label' => 'Event'];
        $form = $this->createForm();
        $this->assertSame([], $this->service->saveDraft($form, $withEvent));
        $this->assertSame([], $this->service->publish($form, 'First', self::ADMIN_MEMBER_ID));
        // The next draft drops the event question.
        $this->assertSame([], $this->service->saveDraft($forms->get($form->id), $this->schema()));

        // A designer's request has loaded the form...
        $older = $forms->get($form->id, contain: ['CurrentVersions']);
        // ...when another request saves settings that are about the event question.
        $officeId = (int)$this->getTableLocator()->get('Officers.Offices')->find()->orderBy(['id' => 'ASC'])->firstOrFail()->id;
        $current = $forms->get($form->id, contain: ['CurrentVersions']);
        $this->service->withForm($current, function () use ($current, $forms, $officeId): void {
            [$settings, $errors] = (new CatalogSettings())->fromInput([
                'catalog_enabled' => true,
                'filing_rules' => [['type' => 'any_member']],
                'anchor' => ['type' => 'gathering', 'field' => 'event'],
                'route_to' => ['by' => 'office', 'office_ids' => [$officeId]],
            ], $this->service->liveSchema($current));
            $this->assertSame([], $errors, (string)json_encode($errors));
            $current->patch($settings, ['guard' => false]);
            $forms->saveOrFail($current);
        });

        $problems = $this->service->publish($older, 'Second', self::ADMIN_MEMBER_ID);

        $this->assertNotSame([], $problems, 'The draft was published although the saved settings need its question');
        $this->assertStringContainsString('Who files and who receives', $problems[0]['message']);
        $this->assertNotNull($this->service->draft($forms->get($form->id)), 'The draft is still a draft');
    }

    public function testLiveSchemaIsThePublishedVersionOnceThereIsOne(): void
    {
        $forms = $this->getTableLocator()->get('Reports.Forms');
        $form = $this->createForm();
        $this->assertSame([], $this->service->saveDraft($form, $this->schema()));
        $this->assertSame('number', $this->service->liveSchema($form)['sections'][0]['fields'][0]['type']);

        $this->assertSame([], $this->service->publish($form, 'First', self::ADMIN_MEMBER_ID));
        $later = $this->schema();
        $later['sections'][0]['fields'][1]['label'] = 'Only in the draft';
        $this->assertSame([], $this->service->saveDraft($forms->get($form->id), $later));

        // Whether or not the caller loaded the published version with the form.
        foreach ([$forms->get($form->id), $forms->get($form->id, contain: ['CurrentVersions'])] as $loaded) {
            $this->assertSame('Summary', $this->service->liveSchema($loaded)['sections'][0]['fields'][1]['label']);
        }
    }
}
