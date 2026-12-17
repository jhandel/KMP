<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services\Platform;

use App\Services\Platform\PlatformFleetHealthService;
use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Database\Driver\Sqlite;
use Cake\TestSuite\TestCase;

class PlatformFleetHealthServiceTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = new Connection([
            'driver' => new Sqlite(),
            'database' => ':memory:',
        ]);
        $this->createSchema();
        $this->connection->execute('CREATE TABLE platform_settings (key TEXT PRIMARY KEY, value TEXT)');
    }

    public function testSnapshotPrioritizesBackupErrorAndPerformanceRisk(): void
    {
        $this->connection->insert('tenants', [
            'id' => 'tenant-1',
            'slug' => 'acme',
            'display_name' => 'Acme Kingdom',
            'status' => 'active',
            'region' => 'us',
            'primary_host' => 'acme.example.test',
            'schema_version' => '20260701000000',
            'created_at' => '2026-01-01 00:00:00',
            'activated_at' => '2026-01-02 00:00:00',
        ]);
        $this->connection->insert('tenant_request_metrics_hourly', [
            'id' => 'metric-1',
            'tenant_id' => 'tenant-1',
            'metric_hour' => '2026-07-10 10:00:00',
            'route_name' => 'Members/index',
            'request_count' => 100,
            'error_count' => 10,
            'server_error_count' => 2,
            'slow_request_count' => 30,
            'duration_total_ms' => 120000,
            'duration_max_ms' => 4000,
        ]);
        $this->connection->insert('tenant_backups', [
            'id' => 'backup-1',
            'tenant_id' => 'tenant-1',
            'status' => 'completed',
            'created_at' => '2026-07-06 01:00:00',
            'completed_at' => '2026-07-06 01:05:00',
            'retention_until' => '2026-08-06 01:05:00',
        ]);

        $snapshot = (new PlatformFleetHealthService($this->connection))->snapshot(
            '2026-07-10 12:00:00',
        );

        $this->assertTrue($snapshot['telemetry_available']);
        $this->assertSame(100, $snapshot['summary']['requests_24h']);
        $this->assertSame(10.0, $snapshot['summary']['error_rate_24h']);
        $this->assertSame(1200, $snapshot['summary']['average_duration_ms_24h']);
        $this->assertSame(1, $snapshot['summary']['critical_tenants']);
        $this->assertSame(0.0, $snapshot['summary']['backup_coverage_percent']);
        $tenant = $snapshot['tenants'][0];
        $this->assertSame('critical', $tenant['risk_level']);
        $this->assertContains('The last retained backup is older than 72 hours.', $tenant['attention']);
        $this->assertCount(2, $tenant['attention']);
        $this->assertContains('Average response time is 1200 ms.', $tenant['attention']);
    }

    public function testSnapshotTreatsMissingActiveTenantBackupAsCritical(): void
    {
        $this->connection->insert('tenants', [
            'id' => 'tenant-2',
            'slug' => 'bravo',
            'display_name' => 'Bravo Kingdom',
            'status' => 'active',
            'region' => 'us',
            'primary_host' => 'bravo.example.test',
            'schema_version' => null,
            'created_at' => '2026-07-01 00:00:00',
            'activated_at' => '2026-07-01 00:10:00',
        ]);

        $snapshot = (new PlatformFleetHealthService($this->connection))->snapshot(
            '2026-07-10 12:00:00',
        );

        $tenant = $snapshot['tenants'][0];
        $this->assertSame('critical', $tenant['risk_level']);
        $this->assertSame(['No retained tenant backup is available.'], $tenant['attention']);
    }

    public function testWeeklyPolicyKeepsRetainedBackupThroughLaterAttemptsAndClientErrors(): void
    {
        $this->connection->insert('platform_settings', ['key' => 'backup.cadence', 'value' => 'weekly']);
        $this->seedTenant();
        $this->connection->insert('tenant_backups', [
            'id' => 'good', 'tenant_id' => 'example', 'status' => 'completed',
            'created_at' => '2026-07-04 00:00:00', 'completed_at' => '2026-07-04 01:00:00',
        ]);
        foreach (['failed', 'queued', 'running', 'deleted', 'expired', 'completed'] as $status) {
            $this->connection->insert('tenant_backups', [
                'id' => $status, 'tenant_id' => 'example', 'status' => $status,
                'created_at' => '2026-07-09 10:00:00', 'completed_at' => '2026-07-09 10:01:00',
                'retention_until' => '2026-07-10 12:00:00',
            ]);
        }
        $this->seedMetrics(0);
        $service = new PlatformFleetHealthService($this->connection);
        $snapshot = $service->snapshot('2026-07-10 12:00:00');
        $tenant = $snapshot['tenants'][0];
        $this->assertSame('healthy', $tenant['risk_level']);
        $this->assertSame('2026-07-04 01:00:00', $tenant['backup_completed_at']);
        $this->assertSame(100.0, $snapshot['summary']['backup_coverage_percent']);
        $this->assertSame(168, $snapshot['backup_window']);
        $this->assertSame($tenant, $service->tenantSnapshot('example', '2026-07-10 12:00:00')['tenants'][0]);
        $this->assertSame('warning', $service->snapshot('2026-07-11 01:00:01')['tenants'][0]['risk_level']);
        $this->assertSame('critical', $service->snapshot('2026-07-25 01:00:01')['tenants'][0]['risk_level']);
    }

    public function testDisabledTelemetryDoesNotRaiseAlertsFromHistoricalRequests(): void
    {
        $this->seedTenant();
        $this->seedMetrics(3);
        $this->connection->insert('tenant_backups', [
            'id' => 'good', 'tenant_id' => 'example', 'status' => 'completed',
            'created_at' => '2026-07-10 10:00:00', 'completed_at' => '2026-07-10 11:00:00',
        ]);
        Configure::write('Platform.telemetry.enabled', false);
        $snapshot = (new PlatformFleetHealthService($this->connection))->snapshot('2026-07-10 12:00:00');
        $this->assertFalse($snapshot['telemetry_available']);
        $this->assertSame('unknown', $snapshot['tenants'][0]['risk_level']);
        $this->assertSame('current', $snapshot['tenants'][0]['backup_status']);
    }

    public function testInactiveTenantsAndNewlyActivatedTenantsAreNotIncidents(): void
    {
        $this->seedTenant();
        $service = new PlatformFleetHealthService($this->connection);
        foreach (['suspended', 'archived', 'active'] as $status) {
            $this->connection->update('tenants', [
                'status' => $status, 'activated_at' => '2026-07-10 11:00:00',
            ], ['id' => 'example']);
            $snapshot = $service->snapshot('2026-07-10 12:00:00');
            $this->assertSame(0, $snapshot['summary']['attention_tenants']);
            $this->assertSame($status === 'active' ? 'pending' : 'inactive', $snapshot['tenants'][0]['risk_level']);
            $this->assertSame(0, $snapshot['summary']['fresh_backups']);
        }
    }

    public function testServerErrorThresholdsAndRuntimeAreIndependentOfClientErrorsAndQueueTime(): void
    {
        $this->seedTenant();
        $this->seedMetrics(3);
        $this->connection->insert('tenant_backups', [
            'id' => 'good', 'tenant_id' => 'example', 'status' => 'completed',
            'created_at' => '2026-07-10 10:00:00', 'completed_at' => '2026-07-10 11:00:00',
        ]);
        $this->connection->insert('platform_jobs', [
            'id' => 'work', 'tenant_id' => 'example', 'job_type' => 'tenant_backup', 'status' => 'running',
            'created_at' => '2026-07-10 09:00:00', 'started_at' => '2026-07-10 11:55:00',
        ]);
        $service = new PlatformFleetHealthService($this->connection);
        $tenant = $service->snapshot('2026-07-10 12:00:00')['tenants'][0];
        $this->assertSame('critical', $tenant['risk_level']);
        $this->assertSame(['3 of 20 requests returned a server error.'], $tenant['attention']);
        $this->connection->update('tenant_request_metrics_hourly', ['server_error_count' => 1], ['id' => 'requests']);
        $this->assertSame('warning', $service->snapshot('2026-07-10 12:00:00')['tenants'][0]['risk_level']);
        $this->connection->update('tenant_request_metrics_hourly', ['request_count' => 19], ['id' => 'requests']);
        $this->assertSame('healthy', $service->snapshot('2026-07-10 12:00:00')['tenants'][0]['risk_level']);
        $this->assertSame('warning', $service->snapshot('2026-07-10 13:00:00')['tenants'][0]['risk_level']);
    }

    public function testMissingChecksLeaveTheDirectoryUsableWithoutFalseResults(): void
    {
        $this->seedTenant();
        $this->connection->execute('DROP TABLE tenant_request_metrics_hourly');
        $this->connection->execute('DROP TABLE tenant_backups');
        $this->connection->execute('DROP TABLE platform_schedules');
        $snapshot = (new PlatformFleetHealthService($this->connection))->snapshot();
        $this->assertFalse($snapshot['telemetry_available']);
        $this->assertNull($snapshot['schedule_issues']);
        $this->assertNull($snapshot['summary']['backup_coverage_percent']);
        $this->assertSame('unknown', $snapshot['tenants'][0]['risk_level']);
        $this->assertSame('unknown', $snapshot['tenants'][0]['backup_status']);
    }

    public function testSearchAndPagingReachTenantsBeyondTheFormerLimit(): void
    {
        for ($n = 1; $n <= 501; $n++) {
            $this->connection->insert('tenants', [
                'id' => 'tenant-' . $n, 'slug' => 'tenant-' . $n, 'display_name' => sprintf('Kingdom %03d', $n),
                'status' => 'suspended', 'region' => 'north', 'primary_host' => 'host-' . $n . '.example.test',
                'created_at' => '2026-01-01 00:00:00',
            ]);
        }
        $service = new PlatformFleetHealthService($this->connection);
        $last = $service->directory(['q' => 'NORTH', 'page' => 21]);
        $this->assertSame(501, $last['total']);
        $this->assertSame(['tenant-501'], array_column($last['tenants'], 'slug'));
        $search = $service->directory(['q' => 'HOST-501', 'status' => 'suspended', 'health' => 'inactive']);
        $this->assertSame(['tenant-501'], array_column($search['tenants'], 'slug'));
        $this->assertSame(0, $service->directory(['health' => 'attention'])['total']);
    }

    public function testIncompleteProvisioningNeedsReviewOnlyWhenWorkIsMissingOrDelayed(): void
    {
        $this->seedTenant();
        $this->connection->update('tenants', ['status' => 'provisioning'], ['id' => 'example']);
        $service = new PlatformFleetHealthService($this->connection);
        $this->assertSame('warning', $service->snapshot()['tenants'][0]['risk_level']);
        $this->connection->insert('platform_jobs', [
            'id' => 'setup', 'tenant_id' => 'example', 'job_type' => 'tenant_provision', 'status' => 'queued',
            'created_at' => '2026-07-10 11:55:00',
        ]);
        $this->assertSame('pending', $service->snapshot('2026-07-10 12:00:00')['tenants'][0]['risk_level']);
        $this->assertSame('warning', $service->snapshot('2026-07-10 13:00:00')['tenants'][0]['risk_level']);
    }

    private function seedTenant(): void
    {
        $this->connection->insert('tenants', [
            'id' => 'example', 'slug' => 'example', 'display_name' => 'Example', 'status' => 'active',
            'created_at' => '2026-01-01 00:00:00',
        ]);
    }

    private function seedMetrics(int $serverErrors): void
    {
        $this->connection->insert('tenant_request_metrics_hourly', [
            'id' => 'requests', 'tenant_id' => 'example', 'metric_hour' => '2026-07-10 11:00:00',
            'route_name' => 'Members/index', 'request_count' => 20, 'error_count' => 10,
            'server_error_count' => $serverErrors, 'slow_request_count' => 0,
            'duration_total_ms' => 100, 'duration_max_ms' => 10,
        ]);
    }

    private function createSchema(): void
    {
        $this->connection->execute(
            'CREATE TABLE tenants (
                id TEXT PRIMARY KEY,
                slug TEXT NOT NULL,
                display_name TEXT NOT NULL,
                status TEXT NOT NULL,
                region TEXT NULL,
                primary_host TEXT NULL,
                schema_version TEXT NULL,
                created_at TEXT NOT NULL,
                activated_at TEXT NULL
            )',
        );
        $this->connection->execute(
            'CREATE TABLE tenant_request_metrics_hourly (
                id TEXT PRIMARY KEY,
                tenant_id TEXT NOT NULL,
                metric_hour TEXT NOT NULL,
                route_name TEXT NOT NULL,
                request_count INTEGER NOT NULL,
                error_count INTEGER NOT NULL,
                server_error_count INTEGER NOT NULL,
                slow_request_count INTEGER NOT NULL,
                duration_total_ms INTEGER NOT NULL,
                duration_max_ms INTEGER NOT NULL
            )',
        );
        $this->connection->execute(
            'CREATE TABLE tenant_backups (
                id TEXT PRIMARY KEY,
                tenant_id TEXT NOT NULL,
                status TEXT NOT NULL,
                created_at TEXT NOT NULL,
                completed_at TEXT NULL,
                retention_until TEXT NULL
            ,
                recovery_key_exported_at TEXT NULL,
                recovery_key_exported_by TEXT NULL
            )',
        );
        $this->connection->execute(
            'CREATE TABLE platform_jobs (
                id TEXT PRIMARY KEY,
                tenant_id TEXT NULL,
                job_type TEXT NOT NULL,
                status TEXT NOT NULL,
                last_error TEXT NULL,
                created_at TEXT NOT NULL,
                started_at TEXT NULL,
                finished_at TEXT NULL
            )',
        );
        $this->connection->execute(
            'CREATE TABLE platform_schedules (
                name TEXT PRIMARY KEY,
                enabled INTEGER NOT NULL,
                status TEXT NOT NULL,
                last_run_at TEXT NULL,
                next_run_at TEXT NULL,
                last_success_at TEXT NULL,
                last_failure_at TEXT NULL,
                last_error TEXT NULL
            )',
        );
        $this->connection->execute(
            'CREATE TABLE platform_database_backups (
                id TEXT PRIMARY KEY,
                status TEXT NOT NULL,
                created_at TEXT NOT NULL,
                completed_at TEXT NULL,
                retention_until TEXT NULL
            )',
        );
    }
}
