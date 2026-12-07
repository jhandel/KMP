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
     * can't be excused: the obligation row is locked and read again, so a report filed a moment ago wins.
     *
     * @return bool Whether the report was excused.
     */
    public function excuse(Obligation $obligation, int $actorId, string $reason, ?ReportTodos $todos = null): bool
    {
        $reason = trim($reason);
        if ($reason === '') {
            return false;
        }
        $excused = $this->change(
            $obligation,
            fn(Obligation $current): ?array => $current->acceptsFiling() ? [
                'status' => Obligation::STATUS_EXCUSED,
                'excused_by' => $actorId,
                'excused_reason' => $reason,
                'excused_at' => DateTime::now(),
            ] : null,
        );
        if ($excused) {
            ($todos ?? new ReportTodos())->cancel((int)$obligation->id, $actorId);
        }

        return $excused;
    }

    /**
     * Undo an excuse: the report is expected again and its to-do comes back. When the report filed for it was
     * removed while it was returned, nothing can be filed any more, so the obligation becomes
     * `Obligation::STATUS_REPORT_REMOVED` instead and gets no to-do.
     *
     * @return bool Whether the excuse was undone.
     */
    public function reinstate(Obligation $obligation, int $actorId, ?ReportTodos $todos = null): bool
    {
        $retention = new RetentionService();
        $reinstated = $this->change(
            $obligation,
            fn(Obligation $current): ?array => $current->status === Obligation::STATUS_EXCUSED ? [
                'status' => match (true) {
                    $retention->returnedReportRemoved((int)$current->id) => Obligation::STATUS_REPORT_REMOVED,
                    $current->hasOpened() => Obligation::STATUS_OPEN,
                    default => Obligation::STATUS_UPCOMING,
                },
                'excused_by' => null,
                'excused_reason' => null,
                'excused_at' => null,
            ] : null,
        );
        if (!$reinstated) {
            return false;
        }
        if (!$obligation->acceptsFiling()) {
            return true;
        }
        $todos ??= new ReportTodos();
        if ($todos->item((int)$obligation->id) === null) {
            $todos->materialize($obligation);
        } else {
            $todos->reopen((int)$obligation->id, $actorId);
        }

        return true;
    }

    /**
     * Change an obligation's state against the row as it is now. Filing and trigger sync lock the same row
     * first, so the decision is never made on a copy that has since been filed, excused or cancelled.
     *
     * @param \Reports\Model\Entity\Obligation $obligation The caller's copy; it is brought up to date.
     * @param callable(\Reports\Model\Entity\Obligation): (array<string, mixed>|null) $decide The fields to
     *   write for the locked row, or null to leave it alone.
     * @return bool Whether the row was changed.
     */
    private function change(Obligation $obligation, callable $decide): bool
    {
        /** @var \Reports\Model\Table\ObligationsTable $obligations */
        $obligations = $this->fetchTable('Reports.Obligations');
        $current = null;
        $changed = (bool)$obligations->getConnection()->transactional(
            function () use ($obligations, $obligation, $decide, &$current): bool {
                $current = $obligations->lock((int)$obligation->id);
                $fields = $current === null ? null : $decide($current);
                if ($current === null || $fields === null) {
                    return false;
                }
                $current->patch($fields, ['guard' => false]);
                $obligations->saveOrFail($current);

                return true;
            },
        );
        if ($current !== null) {
            $obligation->patch($current->extract(['status', 'excused_by', 'excused_reason', 'excused_at']), [
                'guard' => false,
            ]);
            $obligation->clean();
        }

        return $changed;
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
