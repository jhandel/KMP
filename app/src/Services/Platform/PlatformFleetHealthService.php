<?php
declare(strict_types=1);

namespace App\Services\Platform;

use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Log\Log;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Throwable;

/**
 * Builds a privacy-safe operational snapshot of the tenant fleet.
 */
final class PlatformFleetHealthService
{
    private const JOB_REVIEW_MINUTES = 60;

    /**
     * Constructor.
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly ?PlatformBackupPolicyService $backupPolicy = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(DateTimeInterface|string|null $now = null): array
    {
        $now = $this->dateTime($now);

        return $this->tenantSnapshot(null, $now) + [
            'operation_issues' => $this->optionalRows(fn() => $this->operationIssues($now), 'jobs'),
            'schedule_issues' => $this->optionalRows(fn() => $this->scheduleIssues($now), 'schedules'),
            'platform_backup' => $this->optionalRows(fn() => $this->latestPlatformBackup(), 'platform backup'),
        ];
    }

    /**
     * Filter the complete registry before paging so even the last tenant is reachable.
     *
     * @param array<string, mixed> $query Directory query parameters
     * @return array<string, mixed>
     */
    public function directory(array $query): array
    {
        $fleet = $this->tenantSnapshot();
        $search = is_string($query['q'] ?? null) ? mb_substr(trim($query['q']), 0, 255) : '';
        $status = is_string($query['status'] ?? null) ? $query['status'] : '';
        $health = is_string($query['health'] ?? null) ? $query['health'] : '';
        $sort = ($query['sort'] ?? '') === 'health' ? 'health' : 'name';
        $filtered = [];
        foreach ($fleet['tenants'] as $row) {
            if ($status !== '' && $row['status'] !== $status) {
                continue;
            }
            if ($health === 'attention') {
                if (!in_array($row['risk_level'], ['warning', 'critical'], true)) {
                    continue;
                }
            } elseif ($health !== '' && $row['risk_level'] !== $health) {
                continue;
            }
            $fields = [$row['display_name'], $row['slug'], $row['primary_host'], $row['region']];
            if ($search === '' || mb_stripos(implode(' ', $fields), $search) !== false) {
                $filtered[] = $row;
            }
        }
        if ($sort === 'name') {
            usort($filtered, static fn(array $a, array $b): int => strcasecmp($a['display_name'], $b['display_name'])
                ?: strcmp($a['slug'], $b['slug']));
        }
        $total = count($filtered);
        $pages = max(1, (int)ceil($total / 25));
        $page = max(1, min($pages, (int)($query['page'] ?? 1)));

        return [
            'filters' => ['q' => $search, 'status' => $status, 'health' => $health, 'sort' => $sort],
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'tenants' => array_slice($filtered, ($page - 1) * 25, 25),
        ] + $fleet;
    }

    /**
     * Keep the directory and individual tenant checks independent of platform-wide diagnostics.
     *
     * @return array<string, mixed>
     */
    public function tenantSnapshot(?string $tenantId = null, DateTimeInterface|string|null $now = null): array
    {
        $now = $this->dateTime($now);
        $tenants = $this->tenantRows($tenantId);
        $metrics = Configure::read('Platform.telemetry.enabled', true)
            ? $this->optionalRows(fn() => $this->metricsByTenant($now, $tenantId), 'traffic')
            : null;
        $policy = $this->backupPolicy ?? new PlatformBackupPolicyService($this->connection);
        $thresholds = $this->optionalRows(fn() => [
            'warning' => $policy->warningAfterHours(),
            'critical' => $policy->criticalAfterHours(),
        ], 'backup policy');
        $backups = $this->optionalRows(fn() => $policy->latestRetainedCompletions($now, $tenantId), 'backups');
        $activeJobs = $this->optionalRows(fn() => $this->activeJobsByTenant($now, $tenantId), 'active jobs');
        $tenantHealth = [];

        foreach ($tenants as $tenant) {
            $id = (string)$tenant['id'];
            $tenantHealth[] = $this->tenantHealth(
                $tenant,
                $metrics[$id] ?? [],
                $backups[$id] ?? null,
                $activeJobs[$id] ?? null,
                $now,
                $backups === null ? null : $thresholds,
                $metrics !== null,
                $activeJobs !== null,
            );
        }
        usort($tenantHealth, fn(array $left, array $right): int => $this->riskWeight($right['risk_level'])
            <=> $this->riskWeight($left['risk_level'])
            ?: strcasecmp((string)$left['display_name'], (string)$right['display_name']));

        $statusCounts = [];
        $summary = [
            'tenant_count' => count($tenantHealth),
            'active_tenants' => 0,
            'unknown_tenants' => 0,
            'attention_tenants' => 0,
            'critical_tenants' => 0,
            'fresh_backups' => 0,
            'requests_24h' => 0,
            'errors_24h' => 0,
            'server_errors_24h' => 0,
            'slow_requests_24h' => 0,
            'duration_total_ms_24h' => 0,
            'max_duration_ms_24h' => 0,
        ];
        foreach ($tenantHealth as $tenant) {
            $status = (string)$tenant['status'];
            $statusCounts[$status] = ($statusCounts[$status] ?? 0) + 1;
            $summary['active_tenants'] += $status === 'active' ? 1 : 0;
            $summary['attention_tenants'] += in_array($tenant['risk_level'], ['warning', 'critical'], true) ? 1 : 0;
            $summary['unknown_tenants'] += $tenant['risk_level'] === 'unknown' ? 1 : 0;
            $summary['critical_tenants'] += $tenant['risk_level'] === 'critical' ? 1 : 0;
            $summary['fresh_backups'] += !empty($tenant['backup_fresh']) ? 1 : 0;
            $summary['requests_24h'] += (int)$tenant['request_count'];
            $summary['errors_24h'] += (int)$tenant['error_count'];
            $summary['server_errors_24h'] += (int)$tenant['server_error_count'];
            $summary['slow_requests_24h'] += (int)$tenant['slow_request_count'];
            $summary['duration_total_ms_24h'] += (int)$tenant['duration_total_ms'];
            $summary['max_duration_ms_24h'] = max(
                $summary['max_duration_ms_24h'],
                (int)$tenant['duration_max_ms'],
            );
        }
        $summary['error_rate_24h'] = $summary['requests_24h'] > 0
            ? round($summary['errors_24h'] / $summary['requests_24h'] * 100, 2)
            : 0.0;
        $summary['average_duration_ms_24h'] = $summary['requests_24h'] > 0
            ? (int)round($summary['duration_total_ms_24h'] / $summary['requests_24h'])
            : 0;
        $summary['backup_coverage_percent'] = $backups !== null && $thresholds !== null
            && $summary['active_tenants'] > 0
            ? round($summary['fresh_backups'] / $summary['active_tenants'] * 100, 1)
            : null;

        return [
            'generated_at' => $now->format('Y-m-d H:i:s'),
            'telemetry_available' => $metrics !== null,
            'jobs_available' => $activeJobs !== null,
            'backups_available' => $backups !== null,
            'backup_window' => $backups === null ? null : ($thresholds['warning'] ?? null),
            'summary' => $summary,
            'status_counts' => $statusCounts,
            'tenants' => $tenantHealth,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function tenantRows(?string $tenantId): array
    {
        return $this->connection->execute(
            'SELECT id, slug, display_name, status, region, primary_host, schema_version, created_at, activated_at
               FROM tenants' . ($tenantId === null ? '' : ' WHERE id = :id') . '
           ORDER BY display_name ASC, slug ASC',
            $tenantId === null ? [] : ['id' => $tenantId],
        )->fetchAll('assoc');
    }

    /**
     * A failed diagnostic must not hide the registry or imply a successful check.
     *
     * @return array|null
     */
    private function optionalRows(callable $read, string $label): ?array
    {
        try {
            return $read();
        } catch (Throwable $exception) {
            Log::warning(sprintf('Platform %s unavailable: %s', $label, $exception::class));

            return null;
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function metricsByTenant(DateTimeImmutable $now, ?string $tenantId): array
    {
        $rows = $this->connection->execute(
            'SELECT tenant_id,
                    SUM(request_count) AS request_count,
                    SUM(error_count) AS error_count,
                    SUM(server_error_count) AS server_error_count,
                    SUM(slow_request_count) AS slow_request_count,
                    SUM(duration_total_ms) AS duration_total_ms,
                    MAX(duration_max_ms) AS duration_max_ms
               FROM tenant_request_metrics_hourly
              WHERE metric_hour BETWEEN :since AND :now' . ($tenantId === null ? '' : ' AND tenant_id = :id') . '
           GROUP BY tenant_id',
            [
                'since' => $now->modify('-23 hours')->format('Y-m-d H:00:00'),
                'now' => $now->format('Y-m-d H:i:s'),
            ] + ($tenantId === null ? [] : ['id' => $tenantId]),
        )->fetchAll('assoc');

        return $this->keyBy($rows, 'tenant_id');
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function activeJobsByTenant(DateTimeImmutable $now, ?string $tenantId): array
    {
        $rows = $this->connection->execute(
            "SELECT tenant_id, id, job_type, status, created_at, started_at,
                    CASE WHEN COALESCE(started_at, created_at) <= :cutoff THEN 1 ELSE 0 END AS is_stale
               FROM platform_jobs
              WHERE tenant_id IS NOT NULL AND status IN ('queued', 'running')"
                . ($tenantId === null ? '' : ' AND tenant_id = :id') . '
           ORDER BY COALESCE(started_at, created_at) DESC, id DESC',
            ['cutoff' => $now->modify('-' . self::JOB_REVIEW_MINUTES . ' minutes')->format('Y-m-d H:i:s')]
                + ($tenantId === null ? [] : ['id' => $tenantId]),
        )->fetchAll('assoc');

        // Oldest active job wins when more than one is in flight.
        return $this->keyBy($rows, 'tenant_id');
    }

    /**
     * @param array<string, mixed> $tenant
     * @param array<string, mixed> $metrics
     * @param array{warning:int, critical:int}|null $thresholds
     * @param array<string, mixed>|null $activeJob
     * @return array<string, mixed>
     */
    private function tenantHealth(
        array $tenant,
        array $metrics,
        ?string $completedAt,
        ?array $activeJob,
        DateTimeImmutable $now,
        ?array $thresholds,
        bool $telemetryAvailable,
        bool $jobsAvailable,
    ): array {
        $requests = (int)($metrics['request_count'] ?? 0);
        $errors = (int)($metrics['error_count'] ?? 0);
        $serverErrors = (int)($metrics['server_error_count'] ?? 0);
        $durationTotal = (int)($metrics['duration_total_ms'] ?? 0);
        $averageDuration = $requests > 0 ? (int)round($durationTotal / $requests) : 0;
        $errorRate = $requests > 0 ? round($errors / $requests * 100, 2) : 0.0;
        $status = (string)$tenant['status'];
        $backupState = 'not_applicable';
        $riskLevel = 'inactive';
        $attention = [];

        if ($status === 'active') {
            $riskLevel = $requests > 0 && $jobsAvailable ? 'healthy' : 'unknown';
            if ($thresholds === null) {
                $backupState = 'unknown';
                $riskLevel = 'unknown';
            } else {
                $due = $now->modify('-' . $thresholds['warning'] . ' hours')->format('Y-m-d H:i:s');
                $critical = $now->modify('-' . $thresholds['critical'] . ' hours')->format('Y-m-d H:i:s');
                $activated = $tenant['activated_at'] ?? $tenant['created_at'];
                if ($completedAt === null && $activated >= $due) {
                    $backupState = 'pending';
                    $riskLevel = 'pending';
                } elseif ($completedAt === null) {
                    $backupState = 'missing';
                    $riskLevel = 'critical';
                    $attention[] = 'No retained tenant backup is available.';
                } elseif ($completedAt < $due) {
                    $backupState = 'overdue';
                    $riskLevel = $completedAt < $critical ? 'critical' : 'warning';
                    $attention[] = sprintf(
                        'The last retained backup is older than %d hours.',
                        $thresholds[$riskLevel],
                    );
                } else {
                    $backupState = 'current';
                }
            }
            // Client responses (including login and permission failures) are usage data only.
            if ($requests >= 20 && $serverErrors / $requests >= 0.05) {
                $riskLevel = $this->higherRisk($riskLevel, $serverErrors / $requests >= 0.15 ? 'critical' : 'warning');
                $attention[] = sprintf('%d of %d requests returned a server error.', $serverErrors, $requests);
            }
            if ($requests >= 10 && $averageDuration >= 1000) {
                $riskLevel = $this->higherRisk($riskLevel, 'warning');
                $attention[] = sprintf('Average response time is %d ms.', $averageDuration);
            }
        } elseif ($status === 'provisioning') {
            $riskLevel = $jobsAvailable ? 'pending' : 'unknown';
            if ($jobsAvailable && $activeJob === null) {
                $riskLevel = 'warning';
                $attention[] = 'Setup is incomplete and no job is running or queued.';
            }
        } elseif ($status === 'failed') {
            $riskLevel = 'critical';
            $attention[] = 'Tenant setup failed.';
        }
        if (!empty($activeJob['is_stale']) && in_array($status, ['active', 'provisioning'], true)) {
            $riskLevel = $this->higherRisk($riskLevel, 'warning');
            $attention[] = sprintf(
                '%s has been %s for at least %d minutes.',
                ucfirst(str_replace('_', ' ', (string)$activeJob['job_type'])),
                $activeJob['status'],
                self::JOB_REVIEW_MINUTES,
            );
        }

        return $tenant + [
            'request_count' => $requests,
            'error_count' => $errors,
            'server_error_count' => $serverErrors,
            'slow_request_count' => (int)($metrics['slow_request_count'] ?? 0),
            'duration_total_ms' => $durationTotal,
            'duration_max_ms' => (int)($metrics['duration_max_ms'] ?? 0),
            'average_duration_ms' => $averageDuration,
            'error_rate' => $errorRate,
            'available' => $telemetryAvailable,
            'backup_status' => $backupState,
            'backup_completed_at' => $completedAt,
            'backup_fresh' => $backupState === 'current',
            'active_job' => $activeJob,
            'risk_level' => $riskLevel,
            'attention' => $attention,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function operationIssues(DateTimeImmutable $now): array
    {
        return $this->connection->execute(
            'SELECT j.id, j.job_type, j.status, j.created_at, j.started_at, j.finished_at,
                    CASE WHEN j.last_error IS NULL OR j.last_error = :empty THEN 0 ELSE 1 END AS has_error,
                    t.slug AS tenant_slug
               FROM platform_jobs j
          LEFT JOIN tenants t ON t.id = j.tenant_id
              WHERE (j.status = :failed AND COALESCE(j.finished_at, j.created_at) >= :since)
                 OR (
                    j.status IN (:queued, :running)
                    AND COALESCE(j.started_at, j.created_at) <= :staleBefore
                 )
           ORDER BY j.created_at DESC
              LIMIT 20',
            [
                'empty' => '',
                'failed' => 'failed',
                'queued' => 'queued',
                'running' => 'running',
                'since' => $now->modify('-24 hours')->format('Y-m-d H:i:s'),
                'staleBefore' => $now->modify('-' . self::JOB_REVIEW_MINUTES . ' minutes')->format('Y-m-d H:i:s'),
            ],
        )->fetchAll('assoc');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function scheduleIssues(DateTimeImmutable $now): array
    {
        return $this->connection->execute(
            'SELECT name, status, last_run_at, next_run_at, last_success_at, last_failure_at,
                    CASE WHEN last_error IS NULL OR last_error = :empty THEN 0 ELSE 1 END AS has_error
               FROM platform_schedules
              WHERE enabled = :enabled
                AND (
                    status = :failed
                    OR (last_failure_at IS NOT NULL AND (
                        last_success_at IS NULL OR last_failure_at > last_success_at
                    ))
                    OR (next_run_at IS NOT NULL AND next_run_at < :staleBefore)
                )
           ORDER BY COALESCE(last_failure_at, next_run_at) DESC
              LIMIT 20',
            [
                'empty' => '',
                'enabled' => true,
                'failed' => 'failed',
                'staleBefore' => $now->modify('-10 minutes')->format('Y-m-d H:i:s'),
            ],
        )->fetchAll('assoc');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function latestPlatformBackup(): ?array
    {
        $row = $this->connection->execute(
            'SELECT id, status, completed_at, retention_until
               FROM platform_database_backups
           ORDER BY created_at DESC
              LIMIT 1',
        )->fetch('assoc');

        return is_array($row) ? $row : null;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, array<string, mixed>>
     */
    private function keyBy(array $rows, string $key): array
    {
        $indexed = [];
        foreach ($rows as $row) {
            $indexed[(string)$row[$key]] = $row;
        }

        return $indexed;
    }

    /**
     * Return the more severe risk level.
     */
    private function higherRisk(string $current, string $candidate): string
    {
        return $this->riskWeight($candidate) > $this->riskWeight($current) ? $candidate : $current;
    }

    /**
     * Map risk labels to sort weight.
     */
    private function riskWeight(string $risk): int
    {
        return match ($risk) {
            'critical' => 4,
            'warning' => 3,
            'inactive' => 1,
            default => 2,
        };
    }

    /**
     * Normalize an optional snapshot time.
     */
    private function dateTime(DateTimeInterface|string|null $value): DateTimeImmutable
    {
        $utc = new DateTimeZone('UTC');

        return $value instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($value)->setTimezone($utc)
            : (new DateTimeImmutable($value ?? 'now', $utc))->setTimezone($utc);
    }
}
