<?php
declare(strict_types=1);

namespace Reports\Services;

use App\Services\ModuleAvailability;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Cake\ORM\Locator\LocatorAwareTrait;
use Reports\Model\Entity\Obligation;
use Throwable;

/**
 * The hourly work for scheduled and triggered reports in one kingdom (design sections 8 and 12). Creates each
 * schedule's opened periods at every expected branch, reconciles reports expected after gatherings
 * (`TriggerSync`), gives open reports their to-do, and sends the open, reminder and overdue notices and the daily
 * upline digest. Every step checks what was already done, so running it more often changes nothing.
 */
final class ReportGenerator
{
    use LocatorAwareTrait;

    /** How far back a period may have opened and still be created, for runs missed while the job was down. */
    private const CATCH_UP_DAYS = 35;

    /** Open notices are only sent for reports that opened this recently. */
    private const OPEN_NOTICE_DAYS = 7;

    private ReportPeriods $periods;

    private ObligationService $obligations;

    private ScheduleCoverage $coverage;

    private ReportTodos $todos;

    private ReportNotifier $notifier;

    /**
     * @param \Reports\Services\ReportPeriods|null $periods Kingdom dates.
     * @param \Reports\Services\ReportNotifier|null $notifier Email.
     * @param \Reports\Services\ReportTodos|null $todos To-dos.
     */
    public function __construct(
        ?ReportPeriods $periods = null,
        ?ReportNotifier $notifier = null,
        ?ReportTodos $todos = null,
    ) {
        $this->periods = $periods ?? new ReportPeriods();
        $this->obligations = new ObligationService($this->periods);
        $this->coverage = new ScheduleCoverage();
        $this->todos = $todos ?? new ReportTodos();
        $this->notifier = $notifier ?? new ReportNotifier(null, $this->periods);
    }

    /**
     * Run once.
     *
     * @return array{created: int, triggered: int, opened: int, todos: int, reminders: int, overdue: int,
     *   digests: int, removed: int, skipped: bool}
     */
    public function run(?DateTime $now = null): array
    {
        $stats = [
            'created' => 0,
            'triggered' => 0,
            'opened' => 0,
            'todos' => 0,
            'reminders' => 0,
            'overdue' => 0,
            'digests' => 0,
            'removed' => 0,
            'skipped' => false,
        ];
        $now ??= DateTime::now();
        // Retention keeps running while the module is off, so data a kingdom stopped using still ages out.
        try {
            $stats['removed'] = (new RetentionService())->applyDue($now);
        } catch (Throwable $e) {
            Log::error('Reports: retention failed: ' . $e->getMessage());
        }
        if (!ModuleAvailability::enabled('Reports')) {
            $stats['skipped'] = true;

            return $stats;
        }

        $stats['created'] = $this->createObligations($now);
        try {
            $sync = (new TriggerSync($this->periods, $this->todos))->syncAll($now);
            $stats['triggered'] = $sync['created'] + $sync['updated'] + $sync['removed'] + $sync['cancelled']
                + $sync['restored'];
        } catch (Throwable $e) {
            Log::error('Reports: gathering triggers failed: ' . $e->getMessage());
        }
        $stats['opened'] = $this->openUpcoming($now);
        foreach ($this->openObligations() as $obligation) {
            try {
                $this->notices($obligation, $now, $stats);
            } catch (Throwable $e) {
                Log::error(sprintf('Reports: notices for obligation %d failed: %s', $obligation->id, $e::class));
            }
        }
        $stats['digests'] = $this->notifier->digests($now);

        return $stats;
    }

    /**
     * Create each active schedule's recently opened periods at every expected branch.
     */
    private function createObligations(DateTime $now): int
    {
        $today = $this->periods->localDate($now);
        $schedules = $this->fetchTable('Reports.Schedules')->find()
            ->contain(['Forms'])
            ->where([
                'Schedules.active' => true,
                'Forms.current_version_id IS NOT' => null,
                'Forms.retired_at IS' => null,
            ])
            ->all();
        $created = 0;
        foreach ($schedules as $schedule) {
            $since = $now->subDays(self::CATCH_UP_DAYS);
            if ($schedule->created !== null && $schedule->created > $since) {
                $since = $schedule->created;
            }
            $periods = $this->periods->openedSince($schedule, $since, $now);
            // A new schedule also gets the period already open, unless it fell due long ago: a half-yearly
            // schedule added in December must not start with a report six months overdue.
            $latest = $this->periods->latestOpened($schedule, $now);
            if (
                $latest !== null
                && $latest['due_at'] >= $now->subDays(self::CATCH_UP_DAYS)
                && !in_array($latest['period_start'], array_column($periods, 'period_start'), false)
            ) {
                $periods[] = $latest;
            }
            if ($periods === []) {
                continue;
            }
            foreach ($this->coverage->branches($schedule, $today, $now) as $branchId) {
                foreach ($periods as $period) {
                    $this->obligations->ensure($schedule, $branchId, $period, $now);
                    $created += (int)$this->obligations->lastCreated();
                }
            }
        }

        return $created;
    }

    /**
     * Open upcoming obligations whose open date has passed.
     */
    private function openUpcoming(DateTime $now): int
    {
        return $this->fetchTable('Reports.Obligations')->updateAll(
            ['status' => Obligation::STATUS_OPEN],
            ['status' => Obligation::STATUS_UPCOMING, 'opens_at <=' => $now],
        );
    }

    /**
     * Open scheduled and triggered obligations with what notices need.
     *
     * @return iterable<\Reports\Model\Entity\Obligation>
     */
    private function openObligations(): iterable
    {
        return $this->fetchTable('Reports.Obligations')->find()
            ->contain(['Schedules'])
            ->where(['Obligations.status' => Obligation::STATUS_OPEN])
            ->orderBy(['Obligations.id' => 'ASC'])
            ->all();
    }

    /**
     * The to-do and the open, reminder and overdue notices of one open obligation.
     *
     * @param array<string, int|bool> $stats
     */
    private function notices(Obligation $obligation, DateTime $now, array &$stats): void
    {
        // Most open reports have no work due this hour. Only lock candidates, then decide again
        // in case a filer, a gathering update or another worker got there first.
        if (
            $obligation->opened_notice_at !== null
            && ($obligation->overdue_notice_at !== null || $obligation->due_at >= $now)
            && $this->dueReminder($obligation, $now) === null
        ) {
            return;
        }
        $table = $this->fetchTable('Reports.Obligations');
        $updated = $table->getConnection()->transactional(function () use ($table, $obligation, $now, $stats) {
            $current = $table->lock((int)$obligation->id);
            if ($current !== null && $current->status === Obligation::STATUS_OPEN) {
                $table->loadInto($current, ['Forms', 'Offices', 'Branches', 'Schedules']);
                $this->sendNotices($current, $now, $stats);
            }

            return $stats;
        });
        $stats = $updated;
    }

    /**
     * @param array<string, int|bool> $stats
     */
    private function sendNotices(Obligation $obligation, DateTime $now, array &$stats): void
    {
        $changes = [];

        if ($obligation->opened_notice_at === null) {
            if ($this->todos->item((int)$obligation->id) === null) {
                $this->todos->materialize($obligation);
                $stats['todos']++;
            }
            if ($obligation->opens_at > $now->subDays(self::OPEN_NOTICE_DAYS) && $obligation->due_at > $now) {
                $this->notifier->opened($obligation);
            }
            $changes['opened_notice_at'] = $now;
        }

        $day = $this->dueReminder($obligation, $now);
        if ($day !== null) {
            [$daysBefore, $sentDays] = $day;
            if ($daysBefore !== null) {
                $stats['reminders'] += $this->notifier->reminder($obligation, $daysBefore) > 0 ? 1 : 0;
            }
            $changes['reminders_sent'] = $sentDays;
        }

        if ($obligation->overdue_notice_at === null && $obligation->due_at < $now) {
            $stats['overdue'] += $this->notifier->overdue($obligation) > 0 ? 1 : 0;
            $changes['overdue_notice_at'] = $now;
        }

        if ($changes !== []) {
            $this->fetchTable('Reports.Obligations')->updateAll($changes, ['id' => $obligation->id]);
        }
    }

    /**
     * The reminder to send now, if any, and the reminder days to mark sent. When several have come due
     * (the job was down), only the latest is sent, and one more than a day old is only marked sent. Reminders
     * dated before the report opened are skipped.
     *
     * @return array{0: int|null, 1: list<int>}|null
     */
    private function dueReminder(Obligation $obligation, DateTime $now): ?array
    {
        $days = array_values(array_filter((array)($obligation->schedule?->reminder_days ?? []), 'is_int'));
        if ($days === []) {
            return null;
        }
        $sent = array_values(array_filter((array)($obligation->reminders_sent ?? []), 'is_int'));
        $today = $this->periods->localDate($now);
        $dueOn = $this->periods->localDate($obligation->due_at);
        $opensOn = $this->periods->localDate($obligation->opens_at);
        $pending = [];
        foreach ($days as $day) {
            $date = $dueOn->subDays($day);
            if (!in_array($day, $sent, true) && $date <= $today && $date >= $opensOn) {
                $pending[$day] = $date;
            }
        }
        if ($pending === []) {
            return null;
        }
        // The most recent reminder date is the smallest number of days before the due date.
        $latest = min(array_keys($pending));
        $markSent = array_values(array_unique(array_merge($sent, array_keys($pending))));
        sort($markSent);

        return [$pending[$latest] < $today->subDays(1) ? null : $latest, $markSent];
    }
}
