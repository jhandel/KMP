<?php
declare(strict_types=1);

namespace Reports\Test\TestCase\Services;

use App\Test\TestCase\BaseTestCase;
use InvalidArgumentException;
use Reports\Model\Entity\Form;
use Reports\Model\Entity\Trigger;
use Reports\Services\CatalogSettings;
use Reports\Services\FormExport;
use Reports\Services\FormImport;
use Reports\Services\FormReferences;
use Reports\Services\FormVersionService;
use Reports\Services\LostLimitsException;
use Reports\Services\TemplateLibrary;
use RuntimeException;

/**
 * Exporting a form from one kingdom and importing it into another whose offices, departments and gathering
 * activities have different names (the phase 9 exit check).
 */
class FormSharingTest extends BaseTestCase
{
    private const MARSHALLATE = 3;

    private const RAPIER_GROUP = 2;

    private const ARMORED = 1;

    private const CROWN = 1;

    private const KINGDOM_RAPIER_MARSHAL = 3;

    private const LOCAL_RAPIER_MARSHAL = 5;

    private const PRACTICE = 2;

    private const STEEL_COMBAT = 4;

    public function testAFormRoundTripsBetweenKingdomsWithDifferentNames(): void
    {
        $form = $this->kingdomAForm();
        $document = (new FormExport())->export($form);
        $json = (string)json_encode($document);

        // The file names records instead of numbering them, and keeps no fixed address.
        $this->assertSame(FormExport::FORMAT, $document['format']);
        $this->assertSame(1, $document['version']);
        $this->assertSame('Marshallate', $document['department']);
        $fields = $document['schema']['sections'][0]['fields'];
        $this->assertSame(['Marshallate'], $fields[0]['filter']['department_ids']);
        $this->assertSame(['Rapier'], $fields[1]['filter']['activity_group_ids']);
        $this->assertSame(['Kingdom Rapier Marshal'], $fields[2]['filters']['office_ids']);
        $this->assertSame(['Local Martial Practice'], $fields[3]['filters']['exclude_gathering_type_ids']);
        $this->assertSame(['Armored'], $fields[4]['filters']['activity_ids']);
        $this->assertSame(['Kingdom Rapier Marshal'], $document['catalog']['route_to']['office_ids']);
        $this->assertSame(['Local Rapier Marshal'], $document['catalog']['filing_rules'][0]['office_ids']);
        $this->assertStringNotContainsString('rapier-box@example.com', $json);
        $this->assertEquals(
            [['office_id' => 'Crown', 'branch' => 'kingdom'], ['address' => null, 'label' => 'Rapier mailbox']],
            $document['catalog']['extra_recipients'],
        );
        $this->assertSame('Local Rapier Marshal', $document['schedules'][0]['office_id']);
        $this->assertSame(['Steel Combat'], $document['triggers'][0]['config']['activity_ids']);
        $this->assertEquals(['Steel Combat' => ['Kingdom Rapier Marshal']], $document['triggers'][0]['config']['office_map']);
        $this->assertSame([], TemplateLibrary::problems($document));

        // Kingdom B calls the same records by other names.
        $this->rename('Officers.Offices', self::KINGDOM_RAPIER_MARSHAL, 'Kingdom Rapier Champion');
        $this->rename('Officers.Departments', self::MARSHALLATE, 'Martial Office');
        $this->rename('GatheringActivities', self::STEEL_COMBAT, 'Rapier Combat');

        $import = new FormImport();
        $read = FormImport::read($json);
        $matches = $import->matches($read);
        $this->assertNull($matches['office']['Kingdom Rapier Marshal']);
        $this->assertNull($matches['department']['Marshallate']);
        $this->assertNull($matches['gathering_activity']['Steel Combat']);
        $this->assertSame(self::LOCAL_RAPIER_MARSHAL, $matches['office']['Local Rapier Marshal']);
        $this->assertSame(self::CROWN, $matches['office']['Crown']);
        $this->assertSame(self::RAPIER_GROUP, $matches['activity_group']['Rapier']);

        // The mapping step names kingdom B's records for the names it doesn't have.
        $mapping = $matches;
        $mapping['office']['Kingdom Rapier Marshal'] = self::KINGDOM_RAPIER_MARSHAL;
        $mapping['department']['Marshallate'] = self::MARSHALLATE;
        $mapping['gathering_activity']['Steel Combat'] = self::STEEL_COMBAT;
        $result = $import->import($read, [
            'name' => 'Rapier Report (Kingdom B)',
            'department_id' => self::MARSHALLATE,
            'mapping' => $mapping,
        ]);

        $copy = $result['form'];
        $this->assertFalse($copy->hasErrors(), (string)json_encode($copy->getErrors()));
        $this->assertFalse($copy->hasPublishedVersion(), 'Imported forms land as drafts.');
        $draft = (new FormVersionService())->draft($copy);
        $this->assertNotNull($draft);
        $fields = $draft->schema['sections'][0]['fields'];
        $this->assertSame([self::MARSHALLATE], $fields[0]['filter']['department_ids']);
        $this->assertSame([self::RAPIER_GROUP], $fields[1]['filter']['activity_group_ids']);
        $this->assertSame([self::KINGDOM_RAPIER_MARSHAL], $fields[2]['filters']['office_ids']);
        $this->assertSame([self::PRACTICE], $fields[3]['filters']['exclude_gathering_type_ids']);
        $this->assertSame([self::ARMORED], $fields[4]['filters']['activity_ids']);

        $settings = CatalogSettings::of($this->reload($copy));
        $this->assertSame([self::KINGDOM_RAPIER_MARSHAL], $settings['route_to']['office_ids']);
        $this->assertSame([self::LOCAL_RAPIER_MARSHAL], $settings['filing_rules'][0]['office_ids']);
        $this->assertEquals([['office_id' => self::CROWN, 'branch' => 'kingdom']], $settings['extra_recipients']);
        $this->assertContains('Add the email address for "Rapier mailbox" under Who files and who receives.', $result['notes']);

        $schedule = $this->getTableLocator()->get('Reports.Schedules')->find()->where(['form_id' => $copy->id])->firstOrFail();
        $this->assertSame(self::LOCAL_RAPIER_MARSHAL, (int)$schedule->office_id);
        $this->assertFalse((bool)$schedule->active, 'Imported schedules arrive switched off.');
        $this->assertSame('monthly', $schedule->cadence);
        /** @var \Reports\Model\Entity\Trigger $trigger */
        $trigger = $this->getTableLocator()->get('Reports.Triggers')->find()->where(['form_id' => $copy->id])->firstOrFail();
        $this->assertFalse((bool)$trigger->active, 'Imported triggers arrive switched off.');
        $this->assertSame([self::STEEL_COMBAT], $trigger->activityIds());
        $this->assertSame([self::KINGDOM_RAPIER_MARSHAL], $trigger->officesFor(self::STEEL_COMBAT));
        $this->assertSame([self::LOCAL_RAPIER_MARSHAL], $trigger->defaultOfficeIds());

        // Exporting the copy from kingdom B uses kingdom B's names.
        $back = (new FormExport())->export($this->reload($copy));
        $this->assertSame('Martial Office', $back['department']);
        $this->assertNull($back['version'], 'An unpublished form exports its draft.');
        $this->assertSame(['Kingdom Rapier Champion'], $back['schema']['sections'][0]['fields'][2]['filters']['office_ids']);
    }

    public function testNamesLeftOutAreReportedAndSettingsCanStayBehind(): void
    {
        $document = (new FormExport())->export($this->kingdomAForm());
        $import = new FormImport();
        $mapping = $import->matches($document);
        $mapping['office']['Kingdom Rapier Marshal'] = null;

        // The roster block is limited to that one office, so leaving it out is the designer's call to make.
        $result = $import->import($document, [
            'name' => 'Rapier Report Copy',
            'department_id' => self::MARSHALLATE,
            'mapping' => $mapping,
            'allow_broader' => true,
        ]);
        $this->assertContains('This kingdom has no "Kingdom Rapier Marshal"; it was left out.', $result['notes']);
        $this->assertContains(
            'The data block "Roster" is no longer limited (Kingdom Rapier Marshal had no match). '
            . 'Check it before you publish.',
            $result['notes'],
        );
        $this->assertContains(
            'Its catalog settings were not saved; set them under Who files and who receives.',
            $result['notes'],
        );
        $fields = (new FormVersionService())->draft($result['form'])->schema['sections'][0]['fields'];
        $this->assertSame([], $fields[2]['filters']['office_ids']);

        $without = $import->import($document, [
            'name' => 'Rapier Report Questions Only',
            'department_id' => self::MARSHALLATE,
            'mapping' => $import->matches($document, false),
            'with_settings' => false,
        ]);
        $this->assertSame([], $without['notes']);
        $this->assertFalse((bool)$this->reload($without['form'])->catalog_enabled);
        $this->assertSame(0, $this->getTableLocator()->get('Reports.Schedules')->find()
            ->where(['form_id' => $without['form']->id])->count());
    }

    public function testALimitIsNeverDroppedWithoutBeingAskedFor(): void
    {
        $document = (new FormExport())->export($this->kingdomAForm());
        $import = new FormImport();
        $forms = $this->getTableLocator()->get('Reports.Forms');
        $before = $forms->find()->count();

        // A limit to one office, and a list of gathering types to leave out, with no match here.
        $mapping = $import->matches($document);
        $mapping['office']['Kingdom Rapier Marshal'] = null;
        $mapping['gathering_type']['Local Martial Practice'] = null;
        $lost = $import->lostLimits($document, $mapping);
        $this->assertSame(
            [
                ['The data block "Roster"', 'office', FormReferences::LIMIT_ONLY, ['Kingdom Rapier Marshal']],
                ['The data block "Events"', 'gathering_type', FormReferences::LIMIT_EXCEPT, ['Local Martial Practice']],
            ],
            array_map(fn(array $limit): array => [$limit['where'], $limit['kind'], $limit['limit'], $limit['names']], $lost),
        );
        $this->assertSame(
            'The data block "Roster" is limited to these offices: Kingdom Rapier Marshal. '
            . 'Without a match the limit would be dropped.',
            $lost[0]['message'],
        );

        try {
            $import->import($document, [
                'name' => 'Rapier Report Copy',
                'department_id' => self::MARSHALLATE,
                'mapping' => $mapping,
            ]);
            $this->fail('The import went ahead without the limits');
        } catch (LostLimitsException $e) {
            $this->assertEquals($lost, $e->limits());
        }
        $this->assertSame($before, $forms->find()->count(), 'Nothing was created');

        // A list that keeps one of its names is narrower, not wider: nothing to ask.
        $two = $document;
        $two['schema']['sections'][0]['fields'][2]['filters']['office_ids'][] = 'Local Rapier Marshal';
        $mapping = $import->matches($two);
        $mapping['office']['Kingdom Rapier Marshal'] = null;
        $this->assertSame([], $import->lostLimits($two, $mapping));
        // But every name of an "all except" list has to be matched, or something left out comes back.
        $two['schema']['sections'][0]['fields'][3]['filters']['exclude_gathering_type_ids'][] = 'No Such Type';
        $mapping = $import->matches($two);
        $this->assertSame(
            [['gathering_type', ['No Such Type']]],
            array_map(fn(array $limit): array => [$limit['kind'], $limit['names']], $import->lostLimits($two, $mapping)),
        );

        // Settings left behind are not checked: their limits are not being imported.
        $mapping = $import->matches($document, false);
        $this->assertSame([], $import->lostLimits($document, $mapping, false));
    }

    public function testATemplateCopyRemembersItsTemplate(): void
    {
        $document = (new FormExport())->export($this->kingdomAForm(), null, false);
        $import = new FormImport();
        $result = $import->import($document, [
            'name' => 'From The Library',
            'department_id' => self::MARSHALLATE,
            'mapping' => $import->matches($document),
            'source_template_id' => '7b0c55c4-3f43-4d1c-9a51-2d58a4e2f0b1',
            'source_template_version' => 3,
        ]);

        $copy = $this->reload($result['form']);
        $this->assertSame('7b0c55c4-3f43-4d1c-9a51-2d58a4e2f0b1', $copy->source_template_id);
        $this->assertSame(3, (int)$copy->source_template_version);
    }

    public function testReadRejectsFilesThatAreNotForms(): void
    {
        foreach (
            [
                'not json' => 'The file is not a report form export.',
                '{"format":"something-else","name":"X","schema":{"sections":[]}}' => 'The file is not a report form export.',
                '{"name":"X"}' => 'The file has no questions.',
                '{"schema":{"sections":[]}}' => 'The file has no form name.',
                '{"format_version":99,"name":"X","schema":{"sections":[]}}' => 'The file was exported by a newer version of KMP. Ask for it again once this one is updated.',
            ] as $json => $message
        ) {
            try {
                FormImport::read($json);
                $this->fail("Accepted $json");
            } catch (InvalidArgumentException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    public function testInvalidQuestionsStopTheImport(): void
    {
        $import = new FormImport();
        $document = ['name' => 'Broken', 'schema' => ['sections' => [['key' => 'BAD KEY', 'title' => 'x', 'fields' => []]]]];

        $this->expectException(RuntimeException::class);
        $import->import($document, ['department_id' => self::MARSHALLATE, 'mapping' => []]);
    }

    /**
     * A published form naming records in every place a form can.
     */
    private function kingdomAForm(): Form
    {
        $service = new FormVersionService();
        $form = $service->create(['name' => 'Rapier Report', 'department_id' => self::MARSHALLATE, 'category' => 'Martial']);
        $this->assertFalse($form->hasErrors());
        $this->assertSame([], $service->saveDraft($form, ['sections' => [[
            'key' => 'main',
            'title' => 'Main',
            'fields' => [
                ['key' => 'office', 'type' => 'office', 'label' => 'Office', 'filter' => ['department_ids' => [self::MARSHALLATE]]],
                ['key' => 'activity', 'type' => 'activity', 'label' => 'Activity', 'filter' => ['activity_group_ids' => [self::RAPIER_GROUP]]],
                ['key' => 'roster', 'type' => 'data_block', 'label' => 'Roster', 'source' => 'officers.roster', 'filters' => ['office_ids' => [self::KINGDOM_RAPIER_MARSHAL]]],
                ['key' => 'events', 'type' => 'data_block', 'label' => 'Events', 'source' => 'core.gatherings', 'filters' => ['exclude_gathering_type_ids' => [self::PRACTICE]]],
                ['key' => 'auths', 'type' => 'data_block', 'label' => 'Authorizations', 'source' => 'activities.authorizations', 'filters' => ['activity_ids' => [self::ARMORED]]],
                ['key' => 'notes', 'type' => 'textarea', 'label' => 'Notes'],
            ],
        ]]]));
        $this->assertSame([], $service->publish($form, 'First', self::ADMIN_MEMBER_ID));
        $form = $this->reload($form);

        [$settings, $errors] = (new CatalogSettings())->fromInput([
            'catalog_enabled' => true,
            'filing_rules' => [['type' => 'holds_office', 'office_ids' => [self::LOCAL_RAPIER_MARSHAL]]],
            'anchor' => ['type' => 'office'],
            'route_to' => ['by' => 'office', 'office_ids' => [self::KINGDOM_RAPIER_MARSHAL]],
            'extra_recipients' => [
                ['office_id' => self::CROWN, 'branch' => 'kingdom'],
                ['address' => 'rapier-box@example.com', 'label' => 'Rapier mailbox'],
            ],
        ], $form->current_version->schema);
        $this->assertSame([], $errors, (string)json_encode($errors));
        $form->patch($settings, ['guard' => false]);
        $this->getTableLocator()->get('Reports.Forms')->saveOrFail($form);

        $schedules = $this->getTableLocator()->get('Reports.Schedules');
        $schedule = $schedules->newEntity([
            'office_id' => self::LOCAL_RAPIER_MARSHAL,
            'cadence' => 'monthly',
            'due_offset_days' => 10,
            'stand_in_policy' => 'no_one',
        ]);
        $schedule->form_id = $form->id;
        $schedule->active = true;
        $schedules->saveOrFail($schedule);

        $triggers = $this->getTableLocator()->get('Reports.Triggers');
        $trigger = $triggers->newEntity([
            'granularity' => Trigger::GATHERING_ACTIVITY,
            'due_offset_days' => 14,
            'active' => true,
            'config' => [
                'activity_ids' => [self::STEEL_COMBAT],
                'default_office_ids' => [self::LOCAL_RAPIER_MARSHAL],
                'office_map' => [(string)self::STEEL_COMBAT => [self::KINGDOM_RAPIER_MARSHAL]],
            ],
        ]);
        $trigger->form_id = $form->id;
        $triggers->saveOrFail($trigger);

        return $this->reload($form);
    }

    private function reload(Form $form): Form
    {
        /** @var \Reports\Model\Entity\Form */
        return $this->getTableLocator()->get('Reports.Forms')->get($form->id, contain: ['CurrentVersions']);
    }

    private function rename(string $table, int $id, string $name): void
    {
        $locator = $this->getTableLocator()->get($table);
        $locator->updateAll(['name' => $name], ['id' => $id]);
    }

    public function testEveryLimitingListIsFoundWhenItsNamesHaveNoMatch(): void
    {
        $document = [
            'schema' => ['sections' => [['key' => 'main', 'fields' => [
                ['key' => 'office', 'type' => 'office', 'label' => 'Office', 'filter' => ['department_ids' => ['Gone A']]],
                ['key' => 'activity', 'type' => 'activity', 'label' => 'Activity', 'filter' => ['activity_group_ids' => ['Gone B']]],
                ['key' => 'block', 'type' => 'data_block', 'label' => 'Block', 'filters' => [
                    'gathering_type_ids' => ['Gone C'],
                    'exclude_gathering_type_ids' => ['Gone D'],
                    'activity_ids' => ['Gone E'],
                    'award_domain_ids' => ['Gone F'],
                    'office_ids' => ['Gone G'],
                    'department_ids' => ['Gone H'],
                    'form_ids' => ['Gone I'],
                ]],
            ]]]],
            'catalog' => ['filing_rules' => [
                ['type' => 'warranted_officer', 'department_ids' => ['Gone J']],
                ['type' => 'responsible_staff', 'gathering_activity_ids' => ['Gone K']],
                // These two need their lists to let anyone file at all, so losing names only narrows them.
                ['type' => 'holds_office', 'office_ids' => ['Gone L']],
                ['type' => 'authorized_for_activity', 'activity_ids' => ['Gone M']],
            ]],
            'schedules' => [[
                'office_id' => 'Gone N',
                'stand_in_config' => ['department_ids' => ['Gone O'], 'activity_ids' => ['Gone P']],
            ]],
            'triggers' => [['config' => [
                'activity_ids' => ['Gone Q'],
                'exclude_gathering_type_ids' => ['Gone R'],
                'default_office_ids' => ['Gone S'],
            ]]],
        ];
        $references = new FormReferences();
        $mapping = $references->match($references->names($document));

        $only = FormReferences::LIMIT_ONLY;
        $except = FormReferences::LIMIT_EXCEPT;
        $this->assertSame(
            [
                ['The question "Office"', 'department', $only, ['Gone A']],
                ['The question "Activity"', 'activity_group', $only, ['Gone B']],
                ['The data block "Block"', 'gathering_type', $only, ['Gone C']],
                ['The data block "Block"', 'gathering_type', $except, ['Gone D']],
                ['The data block "Block"', 'activity', $only, ['Gone E']],
                ['The data block "Block"', 'award_domain', $only, ['Gone F']],
                ['The data block "Block"', 'office', $only, ['Gone G']],
                ['The data block "Block"', 'department', $only, ['Gone H']],
                ['The data block "Block"', 'report_form', $only, ['Gone I']],
                ['Filing rule 1', 'department', $only, ['Gone J']],
                ['Filing rule 2', 'gathering_activity', $only, ['Gone K']],
                ['Who else may file for schedule 1', 'department', $only, ['Gone O']],
                ['Gathering trigger 1', 'gathering_type', $except, ['Gone R']],
            ],
            array_map(
                fn(array $limit): array => [$limit['where'], $limit['kind'], $limit['limit'], $limit['names']],
                $references->lostLimits($document, $mapping),
            ),
        );
    }

    public function testARecipientsBranchConditionTravelsByNameOrNotAtAll(): void
    {
        $branch = $this->getTableLocator()->get('Branches')->find()
            ->where(['parent_id IS NOT' => null])
            ->orderBy(['id' => 'ASC'])
            ->firstOrFail();
        $references = new FormReferences();
        $document = ['catalog' => ['extra_recipients' => [
            ['office_id' => self::CROWN, 'branch' => 'kingdom', 'when' => ['any' => [
                ['under_branch' => (int)$branch->id],
                ['field' => 'notes', 'not_empty' => true],
            ]]],
            ['office_id' => self::CROWN, 'branch' => 'kingdom'],
        ]]];

        // The file names the branch: its number means another branch, or none, somewhere else.
        $named = $references->toNames($document);
        $this->assertSame(
            (string)$branch->name,
            $named['catalog']['extra_recipients'][0]['when']['any'][0]['under_branch'],
        );
        $this->assertSame([(string)$branch->name], $references->names($named)['branch']);

        // Where a branch has that name, the condition points at it.
        [$here] = $references->toIds($named, $references->match($references->names($named)));
        $this->assertSame(
            ['any' => [['under_branch' => (int)$branch->id], ['field' => 'notes', 'not_empty' => true]]],
            $here['catalog']['extra_recipients'][0]['when'],
        );

        // Where none does, the recipient is left out: without its condition it would get every report.
        $mapping = $references->match($references->names($named));
        $mapping['branch'][(string)$branch->name] = null;
        [$elsewhere, $notes] = $references->toIds($named, $mapping);
        $this->assertCount(1, $elsewhere['catalog']['extra_recipients']);
        $this->assertArrayNotHasKey('when', $elsewhere['catalog']['extra_recipients'][0]);
        $this->assertContains(sprintf('This kingdom has no "%s"; it was left out.', $branch->name), $notes);
    }

    public function testALimitOnRecordsThatWereRemovedIsStillALimit(): void
    {
        $references = new FormReferences();
        $document = ['schema' => ['sections' => [['key' => 'main', 'fields' => [
            ['key' => 'office', 'type' => 'office', 'label' => 'Office', 'filter' => ['department_ids' => [999999901]]],
            ['key' => 'events', 'type' => 'data_block', 'label' => 'Events', 'filters' => [
                'exclude_gathering_type_ids' => [999999902],
                'office_ids' => [self::KINGDOM_RAPIER_MARSHAL, 999999903],
            ]],
        ]]]]];

        $named = $references->toNames($document);
        $fields = $named['schema']['sections'][0]['fields'];
        // The office picker was limited to a department that is gone: the file still says it is limited.
        $this->assertSame([FormReferences::REMOVED], $fields[0]['filter']['department_ids']);
        // A type that is gone needs no leaving out, and a list with a record left is still a limit.
        $this->assertSame([], $fields[1]['filters']['exclude_gathering_type_ids']);
        $this->assertSame(['Kingdom Rapier Marshal'], $fields[1]['filters']['office_ids']);

        $lost = $references->lostLimits($named, $references->match($references->names($named)));
        $this->assertSame(
            [['The question "Office"', 'department', [FormReferences::REMOVED]]],
            array_map(fn(array $limit): array => [$limit['where'], $limit['kind'], $limit['names']], $lost),
        );
    }
}
