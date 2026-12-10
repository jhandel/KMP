<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services\Platform;

use App\Services\Platform\AbandonedBackupJobRecoveryService;
use Cake\Database\Connection;
use Cake\Database\Driver\Sqlite;
use Cake\TestSuite\TestCase;

class AbandonedBackupJobRecoveryServiceTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = new Connection(['driver' => new Sqlite(), 'database' => ':memory:']);
        $this->connection->execute(
            'CREATE TABLE platform_jobs (
                id TEXT PRIMARY KEY, tenant_id TEXT NULL, job_type TEXT NOT NULL, status TEXT NOT NULL,
                last_error TEXT NULL, created_at TEXT NOT NULL, started_at TEXT NULL,
                finished_at TEXT NULL, modified_at TEXT NULL
            )',
        );
        foreach (['tenant_backups', 'platform_database_backups'] as $table) {
            $this->connection->execute(sprintf(
                'CREATE TABLE %s (
                    id TEXT PRIMARY KEY, platform_job_id TEXT NULL, status TEXT NOT NULL,
                    error_summary TEXT NULL, modified_at TEXT NULL
                )',
                $table,
            ));
        }
        $this->connection->execute(
            'CREATE TABLE platform_job_events (
                id TEXT PRIMARY KEY, platform_job_id TEXT NOT NULL, sequence_number INTEGER NOT NULL,
                event_level TEXT NOT NULL, event_code TEXT NOT NULL, message TEXT NOT NULL, created_at TEXT NOT NULL
            )',
        );
    }

    public function testFailsLongRunningBackupJobsAndTheirBackupRows(): void
    {
        $this->insertJob('tenant-dead', 'tenant_backup', 'running', 5);
        $this->insertJob('platform-dead', 'platform_database_backup', 'running', 5);
        $this->connection->insert('tenant_backups', [
            'id' => 'tb-1', 'platform_job_id' => 'tenant-dead', 'status' => 'running',
        ]);
        $this->connection->insert('platform_database_backups', [
            'id' => 'pb-1', 'platform_job_id' => 'platform-dead', 'status' => 'running',
        ]);

        $recovered = (new AbandonedBackupJobRecoveryService($this->connection))->recover();

        $this->assertSame(2, $recovered);
        $this->assertSame('failed', $this->rowStatus('platform_jobs', 'tenant-dead'));
        $this->assertSame('failed', $this->rowStatus('platform_jobs', 'platform-dead'));
        $this->assertSame('failed', $this->rowStatus('tenant_backups', 'tb-1'));
        $this->assertSame('failed', $this->rowStatus('platform_database_backups', 'pb-1'));
        $this->assertStringContainsString(
            'Abandoned',
            (string)$this->connection->execute(
                "SELECT error_summary FROM tenant_backups WHERE id = 'tb-1'",
            )->fetchColumn(0),
        );
        $this->assertSame(
            2,
            (int)$this->connection->execute(
                "SELECT COUNT(*) FROM platform_job_events WHERE event_code = 'job.abandoned'",
            )->fetchColumn(0),
        );
    }

    public function testLeavesRecentBackupsAndOtherJobTypesAlone(): void
    {
        $this->insertJob('backup-recent', 'tenant_backup', 'running', 0);
        $this->insertJob('restore-old', 'tenant_restore', 'running', 24);
        $this->insertJob('provision-old', 'tenant_provision', 'running', 24);
        $this->insertJob('backup-queued', 'tenant_backup', 'queued', 24);

        $recovered = (new AbandonedBackupJobRecoveryService($this->connection))->recover();

        $this->assertSame(0, $recovered);
        $this->assertSame('running', $this->rowStatus('platform_jobs', 'backup-recent'));
        $this->assertSame('running', $this->rowStatus('platform_jobs', 'restore-old'));
        $this->assertSame('running', $this->rowStatus('platform_jobs', 'provision-old'));
        $this->assertSame('queued', $this->rowStatus('platform_jobs', 'backup-queued'));
    }

    public function testThresholdIsNeverShorterThanAnHour(): void
    {
        $this->insertJob('backup-30m', 'tenant_backup', 'running', 0, 30);

        $recovered = (new AbandonedBackupJobRecoveryService($this->connection, 1))->recover();

        $this->assertSame(0, $recovered);
        $this->assertSame('running', $this->rowStatus('platform_jobs', 'backup-30m'));
    }

    private function insertJob(string $id, string $jobType, string $status, int $hoursAgo, int $extraMinutes = 0): void
    {
        $startedAt = gmdate('Y-m-d H:i:s', time() - $hoursAgo * 3600 - $extraMinutes * 60);
        $this->connection->insert('platform_jobs', [
            'id' => $id,
            'job_type' => $jobType,
            'status' => $status,
            'created_at' => $startedAt,
            'started_at' => $status === 'running' ? $startedAt : null,
        ]);
    }

    private function rowStatus(string $table, string $id): string
    {
        return (string)$this->connection->execute(
            sprintf('SELECT status FROM %s WHERE id = :id', $table),
            ['id' => $id],
        )->fetchColumn(0);
    }
}
