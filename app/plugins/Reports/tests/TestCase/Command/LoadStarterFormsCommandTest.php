<?php
declare(strict_types=1);

namespace Reports\Test\TestCase\Command;

use App\Test\TestCase\BaseTestCase;
use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;

class LoadStarterFormsCommandTest extends BaseTestCase
{
    use ConsoleIntegrationTestTrait;

    private ?array $previousPlatformConfig = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousPlatformConfig = ConnectionManager::getConfig('platform');
        if (in_array('platform', ConnectionManager::configured(), true)) {
            ConnectionManager::drop('platform');
        }
        ConnectionManager::setConfig('platform', [
            'className' => Connection::class,
            'driver' => 'Cake\Database\Driver\Sqlite',
            'database' => ':memory:',
            'cacheMetadata' => false,
            'quoteIdentifiers' => false,
        ]);
        $platform = ConnectionManager::get('platform');
        $platform->execute(
            'CREATE TABLE tenants (id TEXT PRIMARY KEY, slug TEXT NOT NULL, display_name TEXT NOT NULL,
                status TEXT NOT NULL, db_server TEXT NOT NULL, db_name TEXT NOT NULL, db_role TEXT NOT NULL,
                schema_version TEXT NULL, tenant_config TEXT NULL)',
        );
        $platform->insert('tenants', [
            'id' => 'tenant-closed', 'slug' => 'closed', 'display_name' => 'Closed', 'status' => 'suspended',
            'db_server' => 'db', 'db_name' => 'closed', 'db_role' => 'closed',
        ]);
    }

    protected function tearDown(): void
    {
        ConnectionManager::drop('platform');
        if ($this->previousPlatformConfig !== null) {
            ConnectionManager::setConfig('platform', $this->previousPlatformConfig);
        }
        parent::tearDown();
    }

    public function testListShowsEveryStarterFormWithoutTouchingAKingdom(): void
    {
        $this->exec('load_starter_forms --list');

        $this->assertExitSuccess();
        $this->assertOutputContains('local-chatelaine');
        $this->assertOutputContains('Martial Injury Report (Marshallate)');
        $this->assertSame(0, $this->getTableLocator()->get('Reports.Forms')->find()->count());
    }

    public function testRequiresAnActiveKingdom(): void
    {
        $this->exec('load_starter_forms');
        $this->assertExitError();
        $this->assertErrorContains('--tenant');

        $this->exec('load_starter_forms --tenant no-such-kingdom');
        $this->assertExitError();
        $this->assertErrorContains('There is no active kingdom "no-such-kingdom".');

        $this->exec('load_starter_forms --tenant closed');
        $this->assertExitError();
        $this->assertErrorContains('There is no active kingdom "closed".');
        $this->assertSame(0, $this->getTableLocator()->get('Reports.Forms')->find()->count());
    }
}
