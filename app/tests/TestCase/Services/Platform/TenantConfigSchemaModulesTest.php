<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services\Platform;

use App\Services\ModuleAvailability;
use App\Services\Platform\TenantConfigSchema;
use Cake\TestSuite\TestCase;
use InvalidArgumentException;

/**
 * Module on/off in the tenant's platform configuration is three-state: enabled, disabled, or
 * left to the kingdom's inherited setting.
 */
class TenantConfigSchemaModulesTest extends TestCase
{
    public function testInheritedModulesAreNotStored(): void
    {
        $config = (new TenantConfigSchema())->buildFromFormData([
            'module_activities' => '',
            'module_officers' => '',
        ]);

        $this->assertArrayNotHasKey('modules', $config);
    }

    public function testExplicitChoicesAreStoredAsBooleans(): void
    {
        $config = (new TenantConfigSchema())->buildFromFormData([
            'module_awards' => TenantConfigSchema::MODULE_DISABLED,
            'module_waivers' => TenantConfigSchema::MODULE_ENABLED,
            'module_officers' => TenantConfigSchema::MODULE_INHERIT,
        ]);

        $this->assertSame(['awards' => false, 'waivers' => true], $config['modules']);
    }

    public function testStoredChoicesRoundTripThroughTheForm(): void
    {
        $schema = new TenantConfigSchema();
        $stored = ['modules' => ['awards' => false, 'waivers' => true]];

        $form = $schema->toFormData($stored);

        $this->assertSame(TenantConfigSchema::MODULE_DISABLED, $form['module_awards']);
        $this->assertSame(TenantConfigSchema::MODULE_ENABLED, $form['module_waivers']);
        $this->assertSame(TenantConfigSchema::MODULE_INHERIT, $form['module_activities']);
        $this->assertSame(TenantConfigSchema::MODULE_INHERIT, $form['module_officers']);
        $this->assertSame($stored, $schema->safeConfig($stored));
    }

    public function testSavingAnotherSectionKeepsModuleChoices(): void
    {
        $schema = new TenantConfigSchema();
        $form = $schema->toFormData(['modules' => ['awards' => false]]);
        $form['documents_blob_prefix'] = 'tenants/example';

        $config = $schema->buildFromFormData($form);

        $this->assertSame(['awards' => false], $config['modules']);
        $this->assertSame('tenants/example', $config['documents']['blob_prefix']);
    }

    public function testEveryModuleHasAFormField(): void
    {
        $schema = new TenantConfigSchema();
        $stored = ['modules' => []];
        foreach (ModuleAvailability::MODULES as $module) {
            $stored['modules'][ModuleAvailability::configKey($module)] = true;
        }

        $form = $schema->toFormData($stored);

        $expected = $stored['modules'];
        $actual = $schema->safeConfig($stored)['modules'];
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
        $this->assertSame(TenantConfigSchema::MODULE_ENABLED, $form['module_reports']);
    }

    public function testUnknownChoiceIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Awards must be inherited, enabled, or disabled.');

        (new TenantConfigSchema())->buildFromFormData(['module_awards' => 'maybe']);
    }

    public function testUnknownModuleFieldIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new TenantConfigSchema())->buildFromFormData(['module_billing' => 'enabled']);
    }

    public function testUnsafeStoredModuleValuesAreDropped(): void
    {
        $safe = (new TenantConfigSchema())->safeConfigFromJson('{"modules":{"awards":"no","billing":true}}');

        $this->assertSame([], $safe);
    }
}
