<?php
declare(strict_types=1);

namespace App\Services\Platform;

use Cake\Database\Connection;
use Cake\I18n\DateTime;
use Cron\CronExpression;
use DateTimeInterface;
use RuntimeException;

/**
 * Reads and writes the single global backup policy (cadence + retention).
 *
 * The policy is the one source of truth for how often managed tenant
 * backups are taken, how long they are retained, and — derived from the
 * cadence — when fleet health should flag a tenant's backups as stale.
 */
class PlatformBackupPolicyService
{
    public const CADENCE_DAILY = 'daily';
    public const CADENCE_WEEKLY = 'weekly';
    public const SETTING_CADENCE = 'backup.cadence';
    public const SETTING_RETENTION_DAYS = 'backup.retention_days';
    public const FLEET_SCHEDULE_NAME = 'tenant-backup-fleet';

    /**
     * Constructor.
     */
    public function __construct(private readonly Connection $platformConnection)
    {
    }

    /**
     * The configured backup cadence: daily or weekly.
     */
    public function cadence(): string
    {
        $value = $this->read(self::SETTING_CADENCE);

        return in_array($value, [self::CADENCE_DAILY, self::CADENCE_WEEKLY], true)
            ? $value
            : self::CADENCE_DAILY;
    }

    /**
     * Retention days for new backups, clamped to 1-365.
     */
    public function retentionDays(): int
    {
        $value = (int)($this->read(self::SETTING_RETENTION_DAYS) ?? 30);

        return max(1, min(365, $value));
    }

    /**
     * The cadence window expressed in hours.
     */
    public function cadenceHours(): int
    {
        return $this->cadence() === self::CADENCE_WEEKLY ? 168 : 24;
    }

    /**
     * A tenant's latest backup older than one cadence window deserves attention.
     */
    public function warningAfterHours(): int
    {
        return $this->cadenceHours();
    }

    /**
     * Three missed cadence windows is an incident.
     */
    public function criticalAfterHours(): int
    {
        return $this->cadenceHours() * 3;
    }

    /**
     * The scheduler and operator views must agree even before expired rows are pruned.
     *
     * @return array<string, string> Latest retained completion by tenant ID, in UTC.
     */
    public function latestRetainedCompletions(DateTimeInterface $now, ?string $tenantId = null): array
    {
        $rows = $this->platformConnection->execute(
            "SELECT tenant_id, MAX(completed_at) AS completed_at
               FROM tenant_backups
              WHERE status = 'completed' AND completed_at <= :now
                AND (retention_until IS NULL OR retention_until > :cutoff)"
                . ($tenantId === null ? '' : ' AND tenant_id = :id') . '
           GROUP BY tenant_id',
            [
                'now' => $now->format('Y-m-d H:i:s'),
                'cutoff' => $now->format('Y-m-d H:i:s'),
            ] + ($tenantId === null ? [] : ['id' => $tenantId]),
        )->fetchAll('assoc');

        return array_column($rows, 'completed_at', 'tenant_id');
    }

    /**
     * Cron expression matching the configured cadence.
     */
    public function cronExpression(): string
    {
        return $this->cadence() === self::CADENCE_WEEKLY ? '15 3 * * 0' : '15 3 * * *';
    }

    /**
     * Persist the policy and keep the fleet backup schedule's cron in step.
     */
    public function save(string $cadence, int $retentionDays): void
    {
        $cadence = strtolower(trim($cadence));
        if (!in_array($cadence, [self::CADENCE_DAILY, self::CADENCE_WEEKLY], true)) {
            throw new RuntimeException('Backup cadence must be "daily" or "weekly".');
        }
        if ($retentionDays < 1 || $retentionDays > 365) {
            throw new RuntimeException('Backup retention must be between 1 and 365 days.');
        }

        $this->platformConnection->transactional(function (Connection $connection) use (
            $cadence,
            $retentionDays,
        ): void {
            $now = DateTime::now('UTC');
            $this->write($connection, self::SETTING_CADENCE, $cadence, $now);
            $this->write($connection, self::SETTING_RETENTION_DAYS, (string)$retentionDays, $now);
            $cron = $this->cronExpression();
            $next = (new CronExpression($cron))->getNextRunDate($now, 0, false, 'UTC');
            $connection->execute(
                'UPDATE platform_schedules
                    SET cron_expression = :cron, modified_at = :now, next_run_at = :next
                  WHERE name = :name AND (cron_expression <> :newCron OR next_run_at IS NULL)',
                [
                    'cron' => $cron,
                    'now' => $now,
                    'next' => $next->format('Y-m-d H:i:s'),
                    'name' => self::FLEET_SCHEDULE_NAME,
                    'newCron' => $cron,
                ],
                ['now' => 'datetime'],
            );
        });
    }

    /**
     * Read one policy setting value.
     */
    private function read(string $key): ?string
    {
        $row = $this->platformConnection->execute(
            'SELECT value FROM platform_settings WHERE key = :key LIMIT 1',
            ['key' => $key],
        )->fetch('assoc');

        return is_array($row) ? (string)$row['value'] : null;
    }

    /**
     * Upsert one policy setting value.
     */
    private function write(Connection $connection, string $key, string $value, DateTime $now): void
    {
        $updated = $connection->execute(
            'UPDATE platform_settings SET value = :value, modified_at = :now WHERE key = :key',
            ['value' => $value, 'now' => $now, 'key' => $key],
            ['now' => 'datetime'],
        )->rowCount();
        if ($updated === 0) {
            $connection->insert('platform_settings', [
                'key' => $key,
                'value' => $value,
                'modified_at' => $now,
            ]);
        }
    }
}
