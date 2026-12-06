<?php
declare(strict_types=1);

namespace Reports\Services;

use Cake\Database\Exception\QueryException;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Schedule;

/**
 * Creates and finds obligations. The hourly generator creates them at every expected branch, and My Reports
 * creates the current period's obligation when someone who can file it gets there first. Both rely on the
 * unique (schedule, branch, period) index, so creating twice returns the same row.
 */
final class ObligationService
{
    use LocatorAwareTrait;

    private ReportPeriods $periods;

    /**
     * Whether the last `ensure` call inserted a row.
     */
    private bool $created = false;

    /**
     * @param \Reports\Services\ReportPeriods|null $periods Period calculator.
     */
    public function __construct(?ReportPeriods $periods = null)
    {
        $this->periods = $periods ?? new ReportPeriods();
    }

    /**
     * The period calculator this service uses.
     */
    public function periods(): ReportPeriods
    {
        return $this->periods;
    }

    /**
     * The obligation for the latest opened period of a schedule at a branch, created if missing.
     * Null when the schedule is inactive or no period has opened yet.
     */
    public function ensureCurrent(Schedule $schedule, int $branchId, ?DateTime $now = null): ?Obligation
    {
        if (!$schedule->active) {
            return null;
        }
        $period = $this->periods->latestOpened($schedule, $now);

        return $period === null ? null : $this->ensure($schedule, $branchId, $period, $now);
    }

    /**
     * The obligation for one period of a schedule at a branch, created if missing.
     *
     * @param array{period_start: \Cake\I18n\Date, period_end: \Cake\I18n\Date, opens_at: \Cake\I18n\DateTime, due_at: \Cake\I18n\DateTime, warrant_period_id?: int|null} $period Period dates.
     */
    public function ensure(Schedule $schedule, int $branchId, array $period, ?DateTime $now = null): Obligation
    {
        $this->created = false;
        $existing = $this->find((int)$schedule->id, $branchId, $period);
        if ($existing !== null) {
            return $existing;
        }

        $table = $this->fetchTable('Reports.Obligations');
        $obligation = $table->newEmptyEntity();
        $obligation->patch([
            'form_id' => $schedule->form_id,
            'schedule_id' => $schedule->id,
            'office_id' => $schedule->office_id,
            'branch_id' => $branchId,
            'warrant_period_id' => $period['warrant_period_id'] ?? null,
            'period_start' => $period['period_start'],
            'period_end' => $period['period_end'],
            'opens_at' => $period['opens_at'],
            'due_at' => $period['due_at'],
            'status' => $period['opens_at'] <= ($now ?? DateTime::now())
                ? Obligation::STATUS_OPEN : Obligation::STATUS_UPCOMING,
        ], ['guard' => false]);
        try {
            $table->saveOrFail($obligation);
        } catch (QueryException $e) {
            // Someone else created it between the lookup and the insert.
            $existing = $this->find((int)$schedule->id, $branchId, $period);
            if ($existing === null) {
                throw $e;
            }

            return $existing;
        }
        $this->created = true;

        return $obligation;
    }

    /**
     * Whether the last `ensure` call created the obligation.
     */
    public function lastCreated(): bool
    {
        return $this->created;
    }

    /**
     * Excuse an open report with a reason (design section 8). Its to-do is cancelled. Reports already filed
     * can't be excused.
     *
     * @return bool Whether the report was excused.
     */
    public function excuse(Obligation $obligation, int $actorId, string $reason, ?ReportTodos $todos = null): bool
    {
        $reason = trim($reason);
        if (!$obligation->acceptsFiling() || $reason === '') {
            return false;
        }
        $obligation->patch([
            'status' => Obligation::STATUS_EXCUSED,
            'excused_by' => $actorId,
            'excused_reason' => $reason,
            'excused_at' => DateTime::now(),
        ], ['guard' => false]);
        $this->fetchTable('Reports.Obligations')->saveOrFail($obligation);
        ($todos ?? new ReportTodos())->cancel((int)$obligation->id, $actorId);

        return true;
    }

    /**
     * Undo an excuse: the report is expected again and its to-do comes back.
     *
     * @return bool Whether the report was reinstated.
     */
    public function reinstate(Obligation $obligation, int $actorId, ?ReportTodos $todos = null): bool
    {
        if ($obligation->status !== Obligation::STATUS_EXCUSED) {
            return false;
        }
        $obligation->patch([
            'status' => $obligation->opens_at > DateTime::now() ? Obligation::STATUS_UPCOMING : Obligation::STATUS_OPEN,
            'excused_by' => null,
            'excused_reason' => null,
            'excused_at' => null,
        ], ['guard' => false]);
        $this->fetchTable('Reports.Obligations')->saveOrFail($obligation);
        $todos ??= new ReportTodos();
        if ($todos->item((int)$obligation->id) === null) {
            $todos->materialize($obligation);
        } else {
            $todos->reopen((int)$obligation->id, $actorId);
        }

        return true;
    }

    /**
     * @param array{period_start: \Cake\I18n\Date} $period Period dates.
     */
    private function find(int $scheduleId, int $branchId, array $period): ?Obligation
    {
        /** @var \Reports\Model\Entity\Obligation|null $found */
        $found = $this->fetchTable('Reports.Obligations')->find()
            ->where([
                'Obligations.schedule_id' => $scheduleId,
                'Obligations.branch_id' => $branchId,
                'Obligations.period_start' => $period['period_start'],
            ])
            ->first();

        return $found;
    }
}
