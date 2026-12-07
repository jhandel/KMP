<?php
declare(strict_types=1);

namespace Reports\Command;

use App\KMP\TimezoneHelper;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\I18n\DateTime;
use Reports\Services\ReportGenerator;
use Reports\Services\ReportPeriods;

/**
 * The hourly report generator for the current kingdom (design section 8). The platform scheduler runs it in
 * every active kingdom on a UTC clock; it applies the kingdom's own time zone and does nothing where the Reports
 * module is off. Safe to run more often.
 */
class GenerateCommand extends Command
{
    /**
     * Work done by the last run, for the platform job record.
     */
    private int $work = 0;

    /**
     * @inheritDoc
     */
    public static function defaultName(): string
    {
        return 'reports_generate';
    }

    /**
     * @inheritDoc
     */
    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)
            ->setDescription(
                'Create scheduled report obligations, give open reports their to-dos, and send the open, reminder, '
                . 'overdue and digest emails for this kingdom.',
            )
            ->addOption('now', ['help' => 'Run as if it were this time (ISO 8601), for testing.']);
    }

    /**
     * @inheritDoc
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        // The scheduler runs kingdoms one after another in one process, so drop the last kingdom's time zone.
        TimezoneHelper::clearCache();
        $now = $args->getOption('now') ? new DateTime((string)$args->getOption('now')) : null;

        $stats = (new ReportGenerator(new ReportPeriods()))->run($now);
        if ($stats['skipped']) {
            $io->verbose('Reports is off for this kingdom.');
            $this->work = $stats['removed'];
            if ($stats['removed'] > 0) {
                $io->out(sprintf('Removed %d under retention policies.', $stats['removed']));
            }

            return self::CODE_SUCCESS;
        }
        $this->work = $stats['created'] + $stats['triggered'] + $stats['opened'] + $stats['todos']
            + $stats['reminders'] + $stats['overdue'] + $stats['digests'] + $stats['removed'];
        $io->out(sprintf(
            'Created %d, opened %d, to-dos %d, reminders %d, overdue notices %d, digests %d, gathering changes %d, '
                . 'retention removals %d.',
            $stats['created'],
            $stats['opened'],
            $stats['todos'],
            $stats['reminders'],
            $stats['overdue'],
            $stats['digests'],
            $stats['triggered'],
            $stats['removed'],
        ));

        return self::CODE_SUCCESS;
    }

    /**
     * Items handled by the last run (0 when nothing changed).
     */
    public function lastWork(): int
    {
        return $this->work;
    }
}
