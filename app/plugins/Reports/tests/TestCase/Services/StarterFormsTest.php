<?php
declare(strict_types=1);

namespace Reports\Test\TestCase\Services;

use App\Test\TestCase\BaseTestCase;
use Reports\Services\FormSchema;
use Reports\Services\FormSchemaValidator;
use Reports\Services\FormVersionService;
use Reports\Services\StarterForms;
use RuntimeException;

class StarterFormsTest extends BaseTestCase
{
    /**
     * Questions KMP answers from the filer, the obligation or the submission itself.
     */
    private const KNOWN_TO_KMP = '/(^|_)(sca_name|legal_name|mundane|modern_name|membership|member_number|'
        . 'phone|address|region|reporting_month|quarter|today|signature|term_end|warrant)(_|$)/';

    public function testEveryStarterFormIsReadyToPublish(): void
    {
        $definitions = (new StarterForms())->definitions();
        $this->assertGreaterThanOrEqual(19, count($definitions));
        $validator = new FormSchemaValidator();

        foreach ($definitions as $slug => $definition) {
            $this->assertSame([], $validator->validateForPublish($definition['schema']), $slug);
            $this->assertNotSame('', trim($definition['description']), $slug);
            $this->assertNotSame([], $definition['replaces'], "$slug names the FormCraft form it replaces");
            $this->assertFileExists(dirname(__DIR__, 3) . "/config/StarterForms/$slug.json");
        }
    }

    public function testStarterFormsDoNotAskWhatKmpAlreadyKnows(): void
    {
        foreach ((new StarterForms())->definitions() as $slug => $definition) {
            foreach (FormSchema::fields($definition['schema']) as $entry) {
                $field = $entry['field'];
                $this->assertDoesNotMatchRegularExpression(self::KNOWN_TO_KMP, $field['key'], $slug);
                $this->assertNotSame('email', $field['type'], "$slug: routing comes from offices, not typed emails");
            }
        }
    }

    public function testStarterDataBlocksWorkInAnyKingdom(): void
    {
        $blocks = 0;
        foreach ((new StarterForms())->definitions() as $slug => $definition) {
            foreach (FormSchema::fields($definition['schema']) as $entry) {
                $field = $entry['field'];
                if ($field['type'] !== 'data_block') {
                    continue;
                }
                $blocks++;
                foreach (array_keys($field['filters'] ?? []) as $filter) {
                    $this->assertStringEndsNotWith('_ids', (string)$filter, "$slug: ids differ between kingdoms");
                }
            }
        }
        $this->assertGreaterThanOrEqual(10, $blocks);
    }

    public function testStarterFormsBelongToSeededDepartments(): void
    {
        $departments = $this->getTableLocator()->get('Officers.Departments')->find()
            ->all()->extract('name')->toList();

        foreach ((new StarterForms())->definitions() as $slug => $definition) {
            $this->assertContains($definition['department'], $departments, $slug);
        }
    }

    public function testLoadCreatesDraftsOnceAndLeavesExistingFormsAlone(): void
    {
        $starter = new StarterForms();
        $definitions = $starter->definitions();

        $first = $starter->load();
        $second = $starter->load();

        $this->assertCount(count($definitions), $first['created']);
        $this->assertSame([], $first['skipped']);
        $this->assertSame([], $second['created']);
        $this->assertCount(count($definitions), $second['skipped']);

        $form = $this->getTableLocator()->get('Reports.Forms')->find()
            ->contain(['Departments'])
            ->where(['Forms.name' => 'Local Chatelaine Report'])
            ->firstOrFail();
        $this->assertNull($form->current_version_id);
        $this->assertSame('Chatelaine', $form->department->name);
        $this->assertSame('Monthly report', $form->category);
        $draft = (new FormVersionService())->draft($form);
        $this->assertNotNull($draft);
        $this->assertEquals($definitions['local-chatelaine']['schema'], $draft->schema);
    }

    public function testLoadCanPickFormsAndRejectsUnknownSlugs(): void
    {
        $result = (new StarterForms())->load(['martial-injury']);
        $this->assertSame(['Martial Injury Report'], $result['created']);

        $this->expectException(RuntimeException::class);
        (new StarterForms())->load(['no-such-form']);
    }

    public function testLoadSkipsAFormRatherThanDropItsLimits(): void
    {
        $schema = FormVersionService::starterSchema();
        $schema['sections'][0]['fields'][] = [
            'key' => 'office',
            'type' => 'office',
            'label' => 'Office',
            'filter' => ['department_ids' => ['Department of Nowhere']],
        ];
        $directory = TMP . 'starter-forms-' . uniqid();
        mkdir($directory);
        file_put_contents($directory . '/limited.json', json_encode([
            'slug' => 'limited',
            'name' => 'Limited Starter Report',
            'department' => 'Chatelaine',
            'category' => 'Monthly report',
            'description' => 'Limited to a department this kingdom lacks.',
            'replaces' => ['Nothing'],
            'schema' => $schema,
        ]));

        try {
            $result = (new StarterForms(directory: $directory))->load();
        } finally {
            unlink($directory . '/limited.json');
            rmdir($directory);
        }

        $this->assertSame([], $result['created']);
        $this->assertStringContainsString(
            'it is limited to records this kingdom doesn\'t have (The question "Office": Department of Nowhere)',
            $result['skipped']['Limited Starter Report'],
        );
        $this->assertFalse($this->getTableLocator()->get('Reports.Forms')->exists(['name' => 'Limited Starter Report']));
    }

    public function testLoadSkipsFormsWhoseDepartmentIsMissing(): void
    {
        $directory = TMP . 'starter-forms-' . uniqid();
        mkdir($directory);
        file_put_contents($directory . '/orphan.json', json_encode([
            'slug' => 'orphan',
            'name' => 'Orphan Report',
            'department' => 'Department of Nowhere',
            'category' => 'Monthly report',
            'description' => 'No department owns it.',
            'replaces' => ['Nothing'],
            'schema' => FormVersionService::starterSchema(),
        ]));

        try {
            $result = (new StarterForms(directory: $directory))->load();
        } finally {
            unlink($directory . '/orphan.json');
            rmdir($directory);
        }

        $this->assertSame([], $result['created']);
        $this->assertSame(['Orphan Report' => 'there is no "Department of Nowhere" department'], $result['skipped']);
    }
}
