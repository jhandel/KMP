<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services\Platform;

use App\Services\Platform\TenantMigrationPlan;
use Cake\Datasource\ConnectionManager;
use Cake\TestSuite\TestCase;

/**
 * The plan is the only place allowed to issue a migration target, because `migrate --target`
 * rolls a database back when it is already past the target.
 */
class TenantMigrationPlanTest extends TestCase
{
    private const PLUGINS = ['Queue', 'Activities', 'Officers', 'Awards', 'Waivers'];

    public function testFreshDatabaseRunsCoreToTheCutoffThenPluginsThenTheRestOfCore(): void
    {
        $this->assertSame([
            ['plugin' => null, 'target' => TenantMigrationPlan::CORE_CUTOFF],
            ['plugin' => 'Queue', 'target' => null],
            ['plugin' => 'Activities', 'target' => null],
            ['plugin' => 'Officers', 'target' => null],
            ['plugin' => 'Awards', 'target' => null],
            ['plugin' => 'Waivers', 'target' => null],
            ['plugin' => null, 'target' => null],
        ], TenantMigrationPlan::steps(null, self::PLUGINS));
    }

    public function testDatabaseBelowTheCutoffIsStagedForward(): void
    {
        $steps = TenantMigrationPlan::steps('20250101000000', self::PLUGINS);

        $this->assertSame(['plugin' => null, 'target' => TenantMigrationPlan::CORE_CUTOFF], $steps[0]);
        $this->assertSame(['plugin' => null, 'target' => null], end($steps));
    }

    public function testDatabaseAtTheCutoffNeverGetsATarget(): void
    {
        $this->assertNoTarget(TenantMigrationPlan::steps(TenantMigrationPlan::CORE_CUTOFF, self::PLUGINS));
    }

    public function testDatabasePastTheCutoffNeverGetsATarget(): void
    {
        $steps = TenantMigrationPlan::steps('20991231235959', self::PLUGINS);

        $this->assertNoTarget($steps);
        $this->assertSame(
            ['Queue', 'Activities', 'Officers', 'Awards', 'Waivers', null],
            array_column($steps, 'plugin'),
            'Plugin streams run before core so later core migrations may depend on them.',
        );
    }

    public function testPluginOrderIsFixedRegardlessOfLoadOrder(): void
    {
        $steps = TenantMigrationPlan::steps('20991231235959', ['Waivers', 'ThirdParty', 'Awards', 'Queue']);

        $this->assertSame(['Queue', 'Awards', 'Waivers', 'ThirdParty', null], array_column($steps, 'plugin'));
    }

    public function testCutoffIsARealCoreMigration(): void
    {
        $this->assertNotSame(
            [],
            glob(CONFIG . 'Migrations' . DS . TenantMigrationPlan::CORE_CUTOFF . '_*.php'),
            'migrate --target silently does nothing for a version that is not a migration.',
        );
    }

    public function testModuleStreamsAreFrozen(): void
    {
        foreach (TenantMigrationPlan::FROZEN_MODULE_HEADS as $module => $head) {
            $versions = [];
            foreach (glob(ROOT . DS . 'plugins' . DS . $module . DS . 'config' . DS . 'Migrations' . DS . '*.php') as $file) {
                if (preg_match('/^(\d{14})_/', basename($file), $match)) {
                    $versions[] = $match[1];
                }
            }

            $this->assertSame(
                $head,
                max($versions),
                $module . ' is a frozen stream: add new migrations to config/Migrations instead.',
            );
        }
    }

    public function testTestDatabaseIsPastTheCutoffAndIsNeverTargeted(): void
    {
        $connection = ConnectionManager::get('test');

        $this->assertFalse(TenantMigrationPlan::isBelowCutoff(TenantMigrationPlan::appliedCoreVersion($connection)));
        $this->assertNoTarget(TenantMigrationPlan::forConnection($connection, self::PLUGINS));
    }

    /**
     * @param list<array{plugin: string|null, target: string|null}> $steps Plan steps.
     */
    private function assertNoTarget(array $steps): void
    {
        $this->assertSame(
            [],
            array_values(array_filter(array_column($steps, 'target'))),
            'A target on a database at or past the cutoff would roll it back.',
        );
    }
}
