<?php
declare(strict_types=1);

namespace Reports\Test\TestCase\Command;

use App\Model\Table\AppSettingsTable;
use App\Services\Platform\AllowlistedPlatformScheduleDispatcher;
use App\Test\TestCase\BaseTestCase;
use Cake\Cache\Cache;
use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use ReflectionClassConstant;
use Reports\Command\GenerateCommand;
use Reports\Services\FormVersionService;

/**
 * The `reports_generate` command the platform scheduler runs hourly in every kingdom.
 */
class GenerateCommandTest extends BaseTestCase
{
    use ConsoleIntegrationTestTrait;

    protected function tearDown(): void
    {
        parent::tearDown();
        Cache::clear('default');
        AppSettingsTable::clearRequestCaches();
    }

    public function testDoesNothingWhereReportsIsOff(): void
    {
        $this->switchReports(false);

        $this->exec('reports_generate');

        $this->assertExitSuccess();
        $this->assertOutputNotContains('Created');
    }

    public function testCreatesReportsAndSaysWhatItDid(): void
    {
        $this->switchReports(true);
        $this->schedule();

        $this->exec('reports_generate');

        $this->assertExitSuccess();
        $this->assertOutputRegExp('/Created [1-9]\d*, opened \d+, to-dos [1-9]\d*/');

        $this->exec('reports_generate');
        $this->assertOutputContains('Created 0,');
    }

    public function testThePlatformSchedulerMayRunIt(): void
    {
        $allowed = (new ReflectionClassConstant(AllowlistedPlatformScheduleDispatcher::class, 'TENANT_SAFE_COMMANDS'))
            ->getValue();
        $this->assertSame(GenerateCommand::class, $allowed['reports_generate'] ?? null);
    }

    private function schedule(): void
    {
        $service = new FormVersionService();
        $form = $service->create(['name' => 'Command Test Report']);
        $this->assertSame([], $service->saveDraft($form, ['sections' => [[
            'key' => 'health',
            'title' => 'Group health',
            'fields' => [['key' => 'newcomers', 'type' => 'number', 'label' => 'Newcomers']],
        ]]]));
        $this->assertSame([], $service->publish($form, 'First', self::ADMIN_MEMBER_ID));
        $schedules = $this->getTableLocator()->get('Reports.Schedules');
        $schedule = $schedules->newEntity([
            'office_id' => 31,
            'cadence' => 'monthly',
            'due_offset_days' => 10,
            'todo_lead_days' => 14,
            'stand_in_policy' => 'no_one',
        ]);
        $schedule->form_id = $form->id;
        $schedule->active = true;
        $schedules->saveOrFail($schedule);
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
