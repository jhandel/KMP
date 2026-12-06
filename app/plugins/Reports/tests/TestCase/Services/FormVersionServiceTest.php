<?php
declare(strict_types=1);

namespace Reports\Test\TestCase\Services;

use App\Test\TestCase\BaseTestCase;
use InvalidArgumentException;
use Reports\Model\Entity\Form;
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
        $this->assertFalse($this->service->discardDraft($form), 'the only version can\'t be discarded');

        $this->service->saveDraft($form, $this->schema());
        $this->service->publish($form, null, self::ADMIN_MEMBER_ID);
        $form = $this->getTableLocator()->get('Reports.Forms')->get($form->id);
        $this->service->draftOrStart($form);
        $this->assertTrue($this->service->discardDraft($form));
        $this->assertFalse($this->service->deleteUnpublished($form), 'published forms are retired, not deleted');

        $this->service->setRetired($form, true);
        $this->assertTrue($form->isRetired());
        $this->expectException(InvalidArgumentException::class);
        $this->service->draftOrStart($form);
    }

    public function testUnpublishedFormCanBeDeleted(): void
    {
        $form = $this->createForm();

        $this->assertTrue($this->service->deleteUnpublished($form));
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
}
