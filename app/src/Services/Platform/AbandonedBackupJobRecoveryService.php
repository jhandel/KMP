<?php
declare(strict_types=1);

namespace App\Services\Platform;

use App\Services\Backups\PlatformDatabaseBackupService;
use App\Services\Backups\TenantBackupService;
use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Log\Log;
use Throwable;

/**
 * Fails backup jobs whose worker died without recording an outcome.
 *
 * A fatal PHP error (for example an exhausted memory_limit) or a killed container
 * skips the runner's failure handling and leaves the job `running` forever. A
 * running backup job blocks every later backup of the same scope, so scheduled
 * backups would otherwise stop silently. Only backup jobs are recovered here:
 * provisioning and restore jobs hold tenant state and stay for an operator.
 */
class AbandonedBackupJobRecoveryService
{
    public const DEFAULT_ABANDONED_AFTER_MINUTES = 120;

    /**
     * @var list<string>
     */
    private const RECOVERABLE_JOB_TYPES = [
        TenantBackupService::JOB_TYPE,
        PlatformDatabaseBackupService::JOB_TYPE,
        PlatformJobRunner::JOB_BACKUPS_PRUNE,
    ];

    /**
     * Constructor.
     *
     * @param \Cake\Database\Connection $connection Platform connection
     * @param int|null $abandonedAfterMinutes Running time after which a backup job is presumed dead
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly ?int $abandonedAfterMinutes = null,
    ) {
    }

    /**
     * Mark abandoned backup jobs and their backup rows failed.
     *
     * @return int Number of jobs recovered
     */
    public function recover(): int
    {
        $minutes = $this->abandonedAfterMinutes();
        $cutoff = gmdate('Y-m-d H:i:s', time() - $minutes * 60);
        $jobs = $this->connection->execute(
            sprintf(
                "SELECT id, job_type FROM platform_jobs
                  WHERE status = 'running'
                    AND job_type IN ('%s')
                    AND COALESCE(started_at, created_at) < :cutoff
               ORDER BY created_at ASC",
                implode("','", self::RECOVERABLE_JOB_TYPES),
            ),
            ['cutoff' => $cutoff],
        )->fetchAll('assoc');

        $message = sprintf(
            'Abandoned: the worker stopped without recording an outcome (still running after %d minutes). '
            . 'Marked failed so later backups can run.',
            $minutes,
        );
        $recovered = 0;
        foreach ($jobs as $job) {
            if ($this->failJob((string)$job['id'], (string)$job['job_type'], $message)) {
                $recovered++;
            }
        }

        return $recovered;
    }

    /**
     * @return bool Whether this call changed the job
     */
    private function failJob(string $jobId, string $jobType, string $message): bool
    {
        $now = gmdate('Y-m-d H:i:s');
        $changed = $this->connection->transactional(function (Connection $connection) use (
            $jobId,
            $jobType,
            $message,
            $now,
        ): bool {
            $updated = $connection->update('platform_jobs', [
                'status' => 'failed',
                'last_error' => $message,
                'finished_at' => $now,
                'modified_at' => $now,
            ], ['id' => $jobId, 'status' => 'running'])->rowCount();
            if ($updated === 0) {
                return false;
            }

            $backupTable = match ($jobType) {
                TenantBackupService::JOB_TYPE => 'tenant_backups',
                PlatformDatabaseBackupService::JOB_TYPE => 'platform_database_backups',
                default => null,
            };
            if ($backupTable !== null) {
                $connection->update($backupTable, [
                    'status' => 'failed',
                    'error_summary' => $message,
                    'modified_at' => $now,
                ], ['platform_job_id' => $jobId, 'status IN' => ['queued', 'running']]);
            }

            return true;
        });
        if (!$changed) {
            return false;
        }

        Log::warning(sprintf('Recovered abandoned %s platform job %s.', $jobType, $jobId), ['scope' => ['platform']]);
        try {
            (new PlatformJobEventService($this->connection))->record($jobId, 'error', 'job.abandoned', $message);
        } catch (Throwable $exception) {
            Log::warning(sprintf('Platform job event write failed: %s', $exception::class));
        }

        return true;
    }

    /**
     * Configured threshold, never shorter than one hour.
     */
    private function abandonedAfterMinutes(): int
    {
        $minutes = $this->abandonedAfterMinutes ?? (int)Configure::read(
            'Platform.jobs.abandonedBackupMinutes',
            self::DEFAULT_ABANDONED_AFTER_MINUTES,
        );

        return max(60, $minutes);
    }
}
