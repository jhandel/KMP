<?php
declare(strict_types=1);

namespace Reports\Test\TestCase\Services;

use Cake\TestSuite\TestCase;
use Reports\Services\FormSchemaValidator;

class FormSchemaValidatorTest extends TestCase
{
    private FormSchemaValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new FormSchemaValidator();
    }

    /**
     * A schema using every phase 1 field type.
     *
     * @return array<string, mixed>
     */
    private function validSchema(): array
    {
        return [
            'sections' => [
                [
                    'key' => 'group_health',
                    'title' => 'Group health',
                    'fields' => [
                        ['key' => 'intro', 'type' => 'heading', 'text' => 'About your group'],
                        ['key' => 'note', 'type' => 'display_text', 'text' => 'Answer for the whole period.'],
                        ['key' => 'newcomers', 'type' => 'number', 'label' => 'Newcomers', 'required' => true, 'min' => 0],
                        ['key' => 'summary', 'type' => 'textarea', 'label' => 'Summary', 'max_length' => 2000],
                        ['key' => 'contact', 'type' => 'email', 'label' => 'Contact email'],
                        ['key' => 'held_on', 'type' => 'date', 'label' => 'Held on'],
                        ['key' => 'demo_soon', 'type' => 'yes_no', 'label' => 'Demo soon?'],
                        [
                            'key' => 'demo_ready',
                            'type' => 'checklist',
                            'label' => 'Readiness',
                            'options' => ['Banner', 'Flyers'],
                            'show_if' => ['field' => 'demo_soon', 'equals' => true],
                        ],
                        ['key' => 'discipline', 'type' => 'select', 'label' => 'Discipline', 'options' => ['Rapier', 'Armored']],
                        ['key' => 'size', 'type' => 'radio', 'label' => 'Size', 'options' => ['Small', 'Large']],
                        [
                            'key' => 'practices',
                            'type' => 'table',
                            'label' => 'Practices',
                            'columns' => [
                                ['key' => 'date', 'type' => 'date', 'label' => 'Date'],
                                ['key' => 'attendance', 'type' => 'number', 'label' => 'Attendance'],
                                ['key' => 'marshal', 'type' => 'member', 'label' => 'Marshal'],
                            ],
                            'max_rows' => 10,
                        ],
                        ['key' => 'officer', 'type' => 'member', 'label' => 'Officer', 'sensitive' => true],
                        ['key' => 'group', 'type' => 'branch', 'label' => 'Group', 'filter' => ['branch_types' => ['Local Group']]],
                        ['key' => 'office', 'type' => 'office', 'label' => 'Office', 'filter' => ['department_ids' => [2]]],
                        ['key' => 'event', 'type' => 'gathering', 'label' => 'Event'],
                        ['key' => 'activity', 'type' => 'activity', 'label' => 'Activity'],
                    ],
                ],
                [
                    'key' => 'sign_off',
                    'title' => 'Sign off',
                    'show_if' => ['any' => [
                        ['field' => 'discipline', 'in' => ['Rapier']],
                        ['all' => [
                            ['field' => 'demo_ready', 'includes' => 'Banner'],
                            ['field' => 'summary', 'not_empty' => true],
                        ]],
                    ]],
                    'fields' => [
                        ['key' => 'confirm', 'type' => 'attestation', 'statement' => 'I confirm this report is accurate.'],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param list<array{path: string, key: string|null, message: string}> $errors
     * @return list<string>
     */
    private function paths(array $errors): array
    {
        return array_column($errors, 'path');
    }

    public function testValidSchemaHasNoErrors(): void
    {
        $this->assertSame([], $this->validator->validate($this->validSchema()));
        $this->assertSame([], $this->validator->validateForPublish($this->validSchema()));
    }

    public function testRejectsNonSchemas(): void
    {
        $this->assertSame(['sections'], $this->paths($this->validator->validate(null)));
        $this->assertSame(['sections'], $this->paths($this->validator->validate(['sections' => ['a' => []]])));
    }

    public function testDuplicateAndMalformedKeysAreReported(): void
    {
        $schema = $this->validSchema();
        $schema['sections'][0]['fields'][3]['key'] = 'newcomers';
        $schema['sections'][1]['fields'][0]['key'] = 'Not A Key';

        $errors = $this->validator->validate($schema);

        $this->assertContains('sections.0.fields.3.key', $this->paths($errors));
        $this->assertContains('sections.1.fields.0.key', $this->paths($errors));
    }

    public function testOptionsMustBePresentAndDistinct(): void
    {
        $schema = $this->validSchema();
        $schema['sections'][0]['fields'][8]['options'] = [];
        $schema['sections'][0]['fields'][9]['options'] = ['Small', 'small '];

        $errors = $this->validator->validate($schema);

        $this->assertContains('sections.0.fields.8.options', $this->paths($errors));
        $this->assertContains('sections.0.fields.9.options.1', $this->paths($errors));
    }

    public function testRulesMustUseEarlierFields(): void
    {
        $schema = $this->validSchema();
        $schema['sections'][0]['fields'][2]['show_if'] = ['field' => 'demo_soon', 'equals' => true];
        $schema['sections'][0]['fields'][3]['show_if'] = ['field' => 'missing', 'not_empty' => true];
        $schema['sections'][0]['fields'][4]['show_if'] = ['field' => 'contact', 'not_empty' => true];

        $errors = $this->validator->validate($schema);
        $messages = array_column($errors, 'message', 'path');

        $this->assertStringContainsString('comes later', $messages['sections.0.fields.2.show_if.field']);
        $this->assertStringContainsString('doesn\'t exist', $messages['sections.0.fields.3.show_if.field']);
        $this->assertStringContainsString('its own field', $messages['sections.0.fields.4.show_if.field']);
    }

    public function testRuleTestsMustSuitTheField(): void
    {
        $schema = $this->validSchema();
        $fields = &$schema['sections'][0]['fields'];
        $fields[7]['show_if'] = ['field' => 'demo_soon', 'equals' => 'yes'];
        $fields[8]['show_if'] = ['field' => 'demo_ready', 'equals' => 'Banner'];
        $fields[9]['show_if'] = ['field' => 'discipline', 'in' => ['Fencing']];
        $fields[10]['show_if'] = ['field' => 'intro', 'not_empty' => true];
        unset($fields);

        $paths = $this->paths($this->validator->validate($schema));

        $this->assertContains('sections.0.fields.7.show_if.equals', $paths);
        $this->assertContains('sections.0.fields.8.show_if.equals', $paths);
        $this->assertContains('sections.0.fields.9.show_if.in', $paths);
        $this->assertContains('sections.0.fields.10.show_if.field', $paths);
    }

    public function testGroupsNeedConditionsAndLimitedNesting(): void
    {
        $schema = $this->validSchema();
        $schema['sections'][1]['show_if'] = ['all' => []];
        $deep = ['field' => 'demo_soon', 'equals' => true];
        for ($i = 0; $i < 4; $i++) {
            $deep = ['all' => [$deep]];
        }
        $schema['sections'][0]['fields'][10]['show_if'] = $deep;

        $errors = $this->validator->validate($schema);

        $this->assertContains('sections.1.show_if.all', $this->paths($errors));
        $this->assertContains('sections.0.fields.10.show_if.all.0.all.0.all.0', $this->paths($errors));
    }

    public function testTablesNeedValidColumns(): void
    {
        $schema = $this->validSchema();
        $schema['sections'][0]['fields'][10]['columns'][1]['key'] = 'date';
        $schema['sections'][0]['fields'][10]['columns'][2]['type'] = 'office';
        $schema['sections'][0]['fields'][10]['min_rows'] = 20;

        $paths = $this->paths($this->validator->validate($schema));

        $this->assertContains('sections.0.fields.10.columns.1.key', $paths);
        $this->assertContains('sections.0.fields.10.columns.2.type', $paths);
        $this->assertContains('sections.0.fields.10.max_rows', $paths);
    }

    public function testDisplayAndAttestationNeedText(): void
    {
        $schema = $this->validSchema();
        $schema['sections'][0]['fields'][0]['text'] = ' ';
        $schema['sections'][1]['fields'][0]['statement'] = '';

        $paths = $this->paths($this->validator->validate($schema));

        $this->assertContains('sections.0.fields.0.text', $paths);
        $this->assertContains('sections.1.fields.0.statement', $paths);
    }

    public function testPickerFiltersAreChecked(): void
    {
        $schema = $this->validSchema();
        $schema['sections'][0]['fields'][12]['filter'] = ['department_ids' => [2]];
        $schema['sections'][0]['fields'][13]['filter'] = ['department_ids' => ['two']];

        $paths = $this->paths($this->validator->validate($schema));

        $this->assertContains('sections.0.fields.12.filter', $paths);
        $this->assertContains('sections.0.fields.13.filter.department_ids', $paths);
    }

    public function testDataBlockWithKnownSourceAndSettingsIsValid(): void
    {
        $schema = $this->validSchema();
        $schema['sections'][0]['fields'][] = [
            'key' => 'events',
            'type' => 'data_block',
            'label' => 'Events and waivers',
            'source' => 'waivers.gathering_compliance',
            'scope' => 'branch_and_children',
            'period' => 'report_period',
            'filters' => ['exclude_gathering_type_ids' => [3]],
            'display' => ['mode' => 'table_and_summary', 'columns' => ['name', 'waiver_status'], 'summary' => ['count']],
        ];

        $this->assertSame([], $this->validator->validate($schema));
    }

    public function testDataBlockSettingsMustSuitTheSource(): void
    {
        $schema = $this->validSchema();
        $schema['sections'][0]['fields'][] = ['key' => 'unknown', 'type' => 'data_block', 'source' => 'core.nothing'];
        $schema['sections'][0]['fields'][] = [
            'key' => 'me',
            'type' => 'data_block',
            'source' => 'core.submitter',
            'scope' => 'kingdom',
            'required' => true,
            'display' => ['mode' => 'summary', 'columns' => ['dates']],
            'filters' => ['activity_ids' => [1]],
        ];
        $schema['sections'][0]['fields'][] = [
            'key' => 'approved',
            'type' => 'data_block',
            'source' => 'activities.authorizations_approved',
            'period' => 'rolling',
            'filters' => ['activity_ids' => ['rapier']],
        ];

        $paths = $this->paths($this->validator->validate($schema));
        $base = 'sections.0.fields.' . (count($schema['sections'][0]['fields']) - 3);
        [$unknown, $me, $approved] = [$base, 'sections.0.fields.' . (count($schema['sections'][0]['fields']) - 2),
            'sections.0.fields.' . (count($schema['sections'][0]['fields']) - 1)];

        $this->assertContains("$unknown.source", $paths);
        $this->assertContains("$me.scope", $paths);
        $this->assertContains("$me.required", $paths);
        $this->assertContains("$me.display.mode", $paths);
        $this->assertContains("$me.display.columns", $paths);
        $this->assertContains("$me.filters", $paths);
        $this->assertContains("$approved.rolling_days", $paths);
        $this->assertContains("$approved.filters.activity_ids", $paths);
    }

    public function testOversightBlocksTakeFormsAndQuestionKeys(): void
    {
        $schema = $this->validSchema();
        $schema['sections'][0]['fields'][] = [
            'key' => 'locals',
            'type' => 'data_block',
            'source' => 'reports.child_submissions',
            'scope' => 'region',
            'region_type' => 'Region',
            'period' => 'report_period',
            'filters' => ['form_ids' => [3], 'office_ids' => [31]],
        ];
        $schema['sections'][0]['fields'][] = [
            'key' => 'last',
            'type' => 'data_block',
            'source' => 'reports.previous_submission',
            'filters' => ['question_keys' => ['newcomers', 'summary']],
        ];
        $this->assertSame([], $this->validator->validate($schema));

        $last = count($schema['sections'][0]['fields']) - 1;
        $schema['sections'][0]['fields'][$last]['filters'] = ['question_keys' => [3, 'Bad Key']];
        $paths = $this->paths($this->validator->validate($schema));
        $this->assertContains("sections.0.fields.$last.filters.question_keys", $paths);
    }

    public function testRulesCannotTestADataBlock(): void
    {
        $schema = $this->validSchema();
        $schema['sections'][0]['fields'][] = ['key' => 'roster', 'type' => 'data_block', 'source' => 'officers.roster'];
        $schema['sections'][0]['fields'][] = [
            'key' => 'notes',
            'type' => 'text',
            'label' => 'Notes',
            'show_if' => ['field' => 'roster', 'not_empty' => true],
        ];

        $messages = array_column($this->validator->validate($schema), 'message');

        $this->assertContains('"roster" is display text and has no answer to test.', $messages);
    }

    public function testPublishNeedsAQuestion(): void
    {
        $schema = ['sections' => [[
            'key' => 'only',
            'title' => 'Only',
            'fields' => [['key' => 'intro', 'type' => 'heading', 'text' => 'Hello']],
        ]]];

        $this->assertSame([], $this->validator->validate($schema));
        $this->assertSame(['sections'], $this->paths($this->validator->validateForPublish($schema)));
    }

    public function testPublishedKeysKeepTheirType(): void
    {
        $errors = $this->validator->validateForPublish($this->validSchema(), [
            'newcomers' => 'text',
            'summary' => 'textarea',
            'retired_field' => 'number',
        ]);

        $this->assertSame(['sections.0.fields.2.type'], $this->paths($errors));
        $this->assertSame('newcomers', $errors[0]['key']);
    }
}
