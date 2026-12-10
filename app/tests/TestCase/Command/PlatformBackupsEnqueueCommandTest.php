<?php
declare(strict_types=1);

namespace App\Test\TestCase\Command;

use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\DateTime;
use Cake\TestSuite\TestCase;

class PlatformBackupsEnqueueCommandTest extends TestCase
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
        $this->createSchema();
    }

    protected function tearDown(): void
    {
        ConnectionManager::drop('platform');
        if ($this->previousPlatformConfig !== null) {
            ConnectionManager::setConfig('platform', $this->previousPlatformConfig);
        }
        parent::tearDown();
    }

    public function testEnqueuesWhenNoBackupHasCompleted(): void
    {
        $this->exec('platform_backups_enqueue');

        $this->assertExitSuccess();
        $this->assertOutputContains('Platform backup: enqueued.');
        $jobs = $this->platform()->execute('SELECT * FROM platform_jobs')->fetchAll('assoc');
        $this->assertCount(1, $jobs);
        $this->assertSame('platform_database_backup', $jobs[0]['job_type']);
        $this->assertNull($jobs[0]['tenant_id']);
        $parameters = json_decode((string)$jobs[0]['parameters'], true);
        $this->assertSame(30, $parameters['retention_days']);
        $this->assertSame('schedule', $parameters['initiator']);
    }

    public function testFreshBackupEnqueuesNothing(): void
    {
        $this->insertCompletedBackup(2);

        $this->exec('platform_backups_enqueue');

        $this->assertExitSuccess();
        $this->assertOutputContains('Platform backup: fresh');
        $this->assertSame(0, (int)$this->platform()->execute('SELECT COUNT(*) FROM platform_jobs')->fetchColumn(0));
    }

    public function testRunningBackupSkipsWhileTheLastBackupIsRecent(): void
    {
        $this->insertCompletedBackup(30);
        $this->insertRunningJob(0);

        $this->exec('platform_backups_enqueue');

        $this->assertExitSuccess();
        $this->assertOutputContains('skipped');
    }

    public function testBlockedOverdueBackupFailsTheRun(): void
    {
        $this->insertRunningJob(0);

        $this->exec('platform_backups_enqueue');

        $this->assertExitError();
        $this->assertErrorContains('no completed backup since ever');
    }

    public function testAbandonedBackupIsFailedAndReplaced(): void
    {
        $this->insertRunningJob(5);

        $this->exec('platform_backups_enqueue');

        $this->assertExitSuccess();
        $this->assertErrorContains('Marked 1 abandoned backup job(s) failed.');
        $this->assertOutputContains('Platform backup: enqueued.');
        $this->assertSame('failed', $this->platform()->execute(
            "SELECT status FROM platform_jobs WHERE id = 'job-running'",
        )->fetchColumn(0));
    }

    private function insertCompletedBackup(int $hoursAgo): void
    {
        $completedAt = DateTime::now('UTC')->subHours($hoursAgo)->format('Y-m-d H:i:s');
        $this->platform()->insert('platform_database_backups', [
            'id' => 'backup-1',
            'status' => 'completed',
            'created_at' => $completedAt,
            'completed_at' => $completedAt,
        ]);
    }

    private function insertRunningJob(int $hoursAgo): void
    {
        $startedAt = DateTime::now('UTC')->subHours($hoursAgo)->format('Y-m-d H:i:s');
        $this->platform()->insert('platform_jobs', [
            'id' => 'job-running',
            'job_type' => 'platform_database_backup',
            'status' => 'running',
            'idempotency_key' => 'platform_database_backup:manual',
            'parameters' => '{"retention_days":30}',
            'created_at' => $startedAt,
            'started_at' => $startedAt,
        ]);
    }

    private function createSchema(): void
    {
        $platform = $this->platform();
        $platform->execute(
            'CREATE TABLE platform_database_backups (
                id TEXT PRIMARY KEY,
                platform_job_id TEXT NULL,
                status TEXT NOT NULL,
                error_summary TEXT NULL,
                created_at TEXT NOT NULL,
                completed_at TEXT NULL,
                modified_at TEXT NULL
            )',
        );
        $platform->execute(
            'CREATE TABLE platform_jobs (
                id TEXT PRIMARY KEY,
                tenant_id TEXT NULL,
                requested_by_platform_user_id TEXT NULL,
                job_type TEXT NOT NULL,
                status TEXT NOT NULL,
                idempotency_key TEXT NULL UNIQUE,
                parameters TEXT NULL,
                log_uri TEXT NULL,
                last_error TEXT NULL,
                created_at TEXT NOT NULL,
                started_at TEXT NULL,
                finished_at TEXT NULL,
                modified_at TEXT NULL
            )',
        );
        $platform->execute(
            'CREATE TABLE platform_job_events (
                id TEXT PRIMARY KEY,
                platform_job_id TEXT NOT NULL,
                sequence_number INTEGER NOT NULL,
                event_level TEXT NOT NULL,
                event_code TEXT NOT NULL,
                message TEXT NOT NULL,
                created_at TEXT NOT NULL
            )',
        );
        $platform->execute(
            'CREATE TABLE audit_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id TEXT NULL,
                platform_user_id TEXT NULL,
                action TEXT NOT NULL,
                subject_type TEXT NULL,
                subject_id TEXT NULL,
                reason TEXT NULL,
                metadata TEXT NOT NULL,
                ip_address TEXT NOT NULL,
                user_agent TEXT NOT NULL,
                previous_hash TEXT NULL,
                event_hash TEXT NOT NULL,
                created_at TEXT NOT NULL
            )',
        );
        $platform->execute(
            'CREATE TABLE platform_settings (
                key TEXT PRIMARY KEY,
                value TEXT NULL,
                modified_at TEXT NULL
            )',
        );
    }

    private function platform(): Connection
    {
        /** @var \Cake\Database\Connection $connection */
        $connection = ConnectionManager::get('platform');

        return $connection;
    }
}
