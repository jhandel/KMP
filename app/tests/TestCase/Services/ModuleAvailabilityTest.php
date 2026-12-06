<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services;

use App\KMP\StaticHelpers;
use App\KMP\TenantContext;
use App\KMP\TenantMetadata;
use App\Model\Table\AppSettingsTable;
use App\Services\ModuleAvailability;
use App\Test\TestCase\BaseTestCase;
use Cake\Cache\Cache;

/**
 * The platform portal decides which modules a kingdom has; an undecided kingdom inherits its
 * earlier app setting, and every module except the default-off ones is on by default.
 */
class ModuleAvailabilityTest extends BaseTestCase
{
    private AppSettingsTable $settings;

    protected function setUp(): void
    {
        parent::setUp();
        $settings = $this->getTableLocator()->get('AppSettings');
        $this->assertInstanceOf(AppSettingsTable::class, $settings);
        $this->settings = $settings;
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Cache::clear('default');
        AppSettingsTable::clearRequestCaches();
    }

    public function testModulesAreOnByDefaultWhenNothingWasEverSet(): void
    {
        $this->settings->deleteAll(['name LIKE' => 'Plugin.%.Active']);
        Cache::clear('default');
        AppSettingsTable::clearRequestCaches();

        foreach (array_diff(ModuleAvailability::MODULES, ModuleAvailability::DEFAULT_OFF) as $module) {
            $this->assertTrue(ModuleAvailability::enabled($module), $module);
        }
        $this->assertFalse(
            $this->settings->exists(['name' => 'Plugin.Awards.Active']),
            'Checking a module must not create a settings row.',
        );
    }

    public function testReportsIsOffWhenNothingWasEverSet(): void
    {
        $this->settings->deleteAll(['name LIKE' => 'Plugin.%.Active']);
        Cache::clear('default');
        AppSettingsTable::clearRequestCaches();

        $this->assertSame(['Reports'], ModuleAvailability::DEFAULT_OFF);
        $this->assertTrue(ModuleAvailability::isModule('Reports'));
        $this->assertTrue(ModuleAvailability::isDefaultOff('reports'));
        $this->assertFalse(ModuleAvailability::isDefaultOff('Officers'));
        $this->assertFalse(ModuleAvailability::enabled('Reports'));
        $this->assertFalse(StaticHelpers::pluginEnabled('Reports'));
        $this->assertFalse(
            TenantContext::with($this->tenant([]), fn(): bool => ModuleAvailability::enabled('Reports')),
            'An undecided kingdom does not get a default-off module.',
        );
    }

    public function testDefaultOffModuleCanBeSwitchedOn(): void
    {
        $this->assertTrue(TenantContext::with(
            $this->tenant(['modules' => ['reports' => true]]),
            fn(): bool => ModuleAvailability::enabled('Reports'),
        ));

        $this->settings->setAppSetting('Plugin.Reports.Active', 'yes', null, true);
        $this->assertTrue(ModuleAvailability::enabled('Reports'));
        $this->assertFalse(TenantContext::with(
            $this->tenant(['modules' => ['reports' => false]]),
            fn(): bool => ModuleAvailability::enabled('Reports'),
        ));
    }

    public function testUndecidedKingdomInheritsItsAppSetting(): void
    {
        $this->settings->setAppSetting('Plugin.Awards.Active', 'no', null, true);

        $this->assertFalse(ModuleAvailability::enabled('Awards'));
        $this->assertFalse(StaticHelpers::pluginEnabled('Awards'));
        $this->assertTrue(ModuleAvailability::enabled('Officers'));
    }

    public function testPlatformDecisionOverridesTheInheritedSetting(): void
    {
        $this->settings->setAppSetting('Plugin.Awards.Active', 'no', null, true);
        $this->settings->setAppSetting('Plugin.Waivers.Active', 'yes', null, true);

        $enabled = TenantContext::with(
            $this->tenant(['modules' => ['awards' => true, 'waivers' => false]]),
            fn(): array => [
                'Awards' => ModuleAvailability::enabled('Awards'),
                'Waivers' => ModuleAvailability::enabled('Waivers'),
                'Officers' => ModuleAvailability::enabled('Officers'),
            ],
        );

        $this->assertSame(['Awards' => true, 'Waivers' => false, 'Officers' => true], $enabled);
    }

    public function testMalformedPlatformValueFallsBackToInheritance(): void
    {
        $this->settings->setAppSetting('Plugin.Awards.Active', 'no', null, true);

        $enabled = TenantContext::with(
            $this->tenant(['modules' => ['awards' => 'yes']]),
            fn(): bool => ModuleAvailability::enabled('Awards'),
        );

        $this->assertFalse($enabled, 'Only a boolean counts as a platform decision.');
    }

    public function testNamesAreMatchedWithoutRegardToCase(): void
    {
        $this->assertSame('Waivers', ModuleAvailability::canonicalName('waivers'));
        $this->assertTrue(ModuleAvailability::isModule('AWARDS'));
        $this->assertFalse(ModuleAvailability::isModule('Queue'));
        $this->assertFalse(ModuleAvailability::isModule('core'));
    }

    public function testAnythingThatIsNotAModuleIsAlwaysAvailable(): void
    {
        $this->assertTrue(ModuleAvailability::enabled('core'));
        $this->assertTrue(ModuleAvailability::enabled('Queue'));
    }

    /**
     * @param array<string, mixed> $config Platform configuration for the tenant.
     */
    private function tenant(array $config): TenantMetadata
    {
        return new TenantMetadata(
            'tenant-modules',
            'modules',
            'Modules Test',
            'active',
            'db.example.test',
            'tenant_modules',
            'tenant_modules_role',
            null,
            $config,
        );
    }
}
