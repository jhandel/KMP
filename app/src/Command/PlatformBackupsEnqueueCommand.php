<?php
declare(strict_types=1);

namespace App\Command;

use App\Services\Platform\AbandonedBackupJobRecoveryService;
use App\Services\Platform\PlatformAdminJobEnqueuer;
use App\Services\Platform\PlatformAuditService;
use App\Services\Platform\PlatformBackupPolicyService;
use App\Services\Platform\PlatformJobRunner;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\DateTime;
use RuntimeException;

/**
 * Enqueues a platform metadata database backup when the latest completed one
 * is older than the global backup-policy cadence.
 *
 * Runs from the `platform-backup` platform schedule. Like the tenant fleet
 * sweep, it fails abandoned backup jobs first and fails the run when an
 * overdue backup is still blocked by another platform backup job.
 */
final class PlatformBackupsEnqueueCommand extends Command
{
    /**
     * @inheritDoc
     */
    public static function defaultName(): string
    {
        return 'platform_backups_enqueue';
    }

    /**
     * @inheritDoc
     */
    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)
            ->setDescription('Enqueue a platform metadata database backup when the backup policy says one is due.');
    }

    /**
     * @inheritDoc
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        try {
            $platform = ConnectionManager::get('platform');
            if (!$platform instanceof Connection) {
                throw new RuntimeException('Platform database connection is unavailable.');
            }
        } catch (RuntimeException $exception) {
            $io->err($exception->getMessage());

            return self::CODE_ERROR;
        }

        $recovered = (new AbandonedBackupJobRecoveryService($platform))->recover();
        if ($recovered > 0) {
            $io->warning(sprintf('Marked %d abandoned backup job(s) failed.', $recovered));
        }

        $policy = new PlatformBackupPolicyService($platform);
        $now = DateTime::now('UTC');
        $latest = $platform->execute(
            "SELECT MAX(completed_at) FROM platform_database_backups WHERE status = 'completed'",
        )->fetchColumn(0);
        $latest = $latest === null || $latest === false ? null : (string)$latest;
        if ($latest !== null && $latest >= $now->subHours($policy->cadenceHours())->format('Y-m-d H:i:s')) {
            $io->out(sprintf('Platform backup: fresh (last completed %s).', $latest));

            return self::CODE_SUCCESS;
        }

        try {
            (new PlatformAdminJobEnqueuer($platform, new PlatformAuditService($platform)))->enqueue(
                PlatformJobRunner::JOB_PLATFORM_BACKUP,
                null,
                null,
                [
                    'retention_days' => $policy->retentionDays(),
                    'initiator' => 'schedule',
                ],
                sprintf('platform_database_backup_scheduled:%s', gmdate('Ymd')),
                'Scheduled platform database backup',
            );
        } catch (RuntimeException $exception) {
            $criticalBefore = $now->subHours($policy->criticalAfterHours())->format('Y-m-d H:i:s');
            if (
                str_contains($exception->getMessage(), 'already queued or running')
                && $latest !== null
                && $latest >= $criticalBefore
            ) {
                $io->out('Platform backup: skipped (another platform backup is queued or running).');

                return self::CODE_SUCCESS;
            }
            $io->err(sprintf(
                'Platform backup: no completed backup since %s and it could not be enqueued: %s',
                $latest ?? 'ever',
                $exception->getMessage(),
            ));

            return self::CODE_ERROR;
        }

        $io->out('Platform backup: enqueued.');

        return self::CODE_SUCCESS;
    }
}
