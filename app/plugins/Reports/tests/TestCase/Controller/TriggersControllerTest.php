<?php
declare(strict_types=1);

namespace Reports\Test\TestCase\Controller;

use App\Model\Entity\Gathering;
use App\Model\Table\AppSettingsTable;
use App\Services\GatheringStaffService;
use App\Test\TestCase\Support\HttpIntegrationTestCase;
use Cake\Cache\Cache;
use Cake\I18n\DateTime;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Trigger;
use Reports\Services\FormVersionService;
use Reports\Services\GatheringReports;

/**
 * The designer's "After gatherings" tab and trigger editor, and the gathering's Reports tab.
 */
class TriggersControllerTest extends HttpIntegrationTestCase
{
    private const ELFSEA = 29;

    private const STEEL_COMBAT = 4;

    private const LOCAL_RAPIER_MARSHAL = 5;

    private const KINGDOM_RAPIER_MARSHAL = 3;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->switchReports(true);
        GatheringReports::reset();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        GatheringReports::reset();
        Cache::clear('default');
        AppSettingsTable::clearRequestCaches();
    }

    public function testADesignerAddsEditsAndRemovesATrigger(): void
    {
        $formId = $this->publishedForm();
        $this->authenticateAsSuperUser();

        $this->get('/reports/forms/view/' . $formId);
        $this->assertResponseOk();
        $this->assertResponseContains('After gatherings');
        $this->assertResponseContains('No triggers yet');

        $this->get('/reports/triggers/add/' . $formId);
        $this->assertResponseOk();
        $this->assertResponseContains('name="activity_ids[]"');
        $this->assertResponseContains('name="default_office_ids[0]"');

        $this->post('/reports/triggers/add/' . $formId, [
            'granularity' => Trigger::GATHERING_ACTIVITY,
            'due_offset_days' => '10',
            'active' => '1',
            'activity_ids' => [(string)self::STEEL_COMBAT],
            'default_office_ids' => [(string)self::LOCAL_RAPIER_MARSHAL, '', ''],
            'map' => [['activity_id' => (string)self::STEEL_COMBAT, 'office_ids' => [(string)self::KINGDOM_RAPIER_MARSHAL]]],
        ]);
        $this->assertRedirectContains('/reports/forms/view/' . $formId);
        $trigger = $this->getTableLocator()->get('Reports.Triggers')->find()->where(['form_id' => $formId])->firstOrFail();
        $this->assertSame([self::STEEL_COMBAT], $trigger->activityIds());
        $this->assertSame([self::LOCAL_RAPIER_MARSHAL], $trigger->defaultOfficeIds());
        $this->assertSame([self::KINGDOM_RAPIER_MARSHAL], $trigger->officesFor(self::STEEL_COMBAT));
        $this->assertSame(10, (int)$trigger->due_offset_days);

        $this->get('/reports/forms/view/' . $formId);
        $this->assertResponseContains('Steel Combat');
        $this->assertResponseContains('/reports/triggers/edit/' . $trigger->id);

        $this->post('/reports/triggers/edit/' . $trigger->id, [
            'granularity' => Trigger::GATHERING,
            'due_offset_days' => '21',
            'active' => '1',
            'activity_ids' => [(string)self::STEEL_COMBAT],
            'default_office_ids' => [(string)self::LOCAL_RAPIER_MARSHAL],
        ]);
        $this->assertRedirectContains('/reports/forms/view/' . $formId);
        $trigger = $this->getTableLocator()->get('Reports.Triggers')->get($trigger->id);
        $this->assertSame(Trigger::GATHERING, $trigger->granularity);
        $this->assertSame([], (array)($trigger->config['office_map'] ?? []));

        $this->post('/reports/triggers/delete/' . $trigger->id);
        $this->assertRedirectContains('/reports/forms/view/' . $formId);
        $this->assertFalse($this->getTableLocator()->get('Reports.Triggers')->exists(['id' => $trigger->id]));
    }

    public function testATriggerNeedsActivitiesAndAnOffice(): void
    {
        $formId = $this->publishedForm();
        $this->authenticateAsSuperUser();

        $this->post('/reports/triggers/add/' . $formId, [
            'granularity' => Trigger::GATHERING_ACTIVITY,
            'due_offset_days' => '10',
            'active' => '1',
        ]);

        $this->assertResponseOk();
        $this->assertResponseContains('The trigger could not be saved.');
        $this->assertFalse($this->getTableLocator()->get('Reports.Triggers')->exists(['form_id' => $formId]));
    }

    public function testOnlyFormEditorsChangeTriggers(): void
    {
        $formId = $this->publishedForm();
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);

        $this->get('/reports/triggers/add/' . $formId);

        $this->assertResponseCode(302);
        $this->assertFalse($this->getTableLocator()->get('Reports.Triggers')->exists(['form_id' => $formId]));
    }

    public function testTheGatheringShowsItsReportsTabToResponsibleStaff(): void
    {
        $formId = $this->publishedForm();
        $triggers = $this->getTableLocator()->get('Reports.Triggers');
        $trigger = $triggers->newEntity([
            'granularity' => Trigger::GATHERING_ACTIVITY,
            'due_offset_days' => 14,
            'active' => true,
            'config' => ['activity_ids' => [self::STEEL_COMBAT], 'default_office_ids' => [self::LOCAL_RAPIER_MARSHAL]],
        ]);
        $trigger->form_id = $formId;
        $triggers->saveOrFail($trigger);
        $gathering = $this->gathering();
        $links = $this->getTableLocator()->get('GatheringsGatheringActivities');
        $linkId = (int)$links->saveOrFail($links->newEntity([
            'gathering_id' => $gathering->id,
            'gathering_activity_id' => self::STEEL_COMBAT,
            'sort_order' => 1,
        ]))->id;
        $obligation = $this->getTableLocator()->get('Reports.Obligations')->find()
            ->where(['gathering_id' => $gathering->id])
            ->firstOrFail();
        $this->assertSame(Obligation::STATUS_OPEN, $obligation->status);
        $staff = new GatheringStaffService();
        $staffId = (int)$staff->create((int)$gathering->id, [
            'member_id' => self::TEST_MEMBER_DEVON_ID,
            'role' => 'Rapier marshal in charge',
            'is_steward' => false,
        ], self::ADMIN_MEMBER_ID)->id;
        $staff->setResponsibilities((int)$gathering->id, $staffId, [$linkId], []);

        $this->authenticateAsMember(self::TEST_MEMBER_DEVON_ID);
        $this->get('/gatherings/view/' . $gathering->public_id);

        $this->assertResponseOk();
        $this->assertResponseContains('gathering-reports');
        $this->assertResponseContains('Trigger Controller Report');
        $this->assertResponseContains('/reports/submissions/file/' . $obligation->id);

        $this->switchReports(false);
        GatheringReports::reset();
        $this->get('/gatherings/view/' . $gathering->public_id);
        $this->assertResponseOk();
        $this->assertResponseNotContains('Trigger Controller Report');
    }

    private function gathering(): Gathering
    {
        $gatherings = $this->getTableLocator()->get('Gatherings');
        /** @var \App\Model\Entity\Gathering $gathering */
        $gathering = $gatherings->saveOrFail($gatherings->newEntity([
            'branch_id' => self::ELFSEA,
            'gathering_type_id' => 1,
            'name' => 'Trigger Controller Gathering',
            'start_date' => DateTime::now()->subDays(3),
            'end_date' => DateTime::now()->subDays(1),
            'timezone' => 'America/Chicago',
            'created_by' => self::ADMIN_MEMBER_ID,
        ]));
        $this->getTableLocator()->get('GatheringsGatheringActivities')->deleteAll(['gathering_id' => $gathering->id]);

        return $gathering;
    }

    private function publishedForm(): int
    {
        $service = new FormVersionService();
        $departmentId = $this->getTableLocator()->get('Officers.Offices')->get(self::KINGDOM_RAPIER_MARSHAL)
            ->department_id;
        $form = $service->create(['name' => 'Trigger Controller Report', 'department_id' => $departmentId]);
        $this->assertSame([], $service->saveDraft($form, ['sections' => [[
            'key' => 'main',
            'title' => 'Main',
            'fields' => [['key' => 'notes', 'type' => 'textarea', 'label' => 'Notes']],
        ]]]));
        $this->assertSame([], $service->publish($form, 'First', self::ADMIN_MEMBER_ID));

        return (int)$form->id;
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
