<?php
declare(strict_types=1);

namespace Reports\Services;

use App\Services\ModuleAvailability;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Cake\ORM\Locator\LocatorAwareTrait;
use DateTimeZone;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Submission;
use Reports\Model\Entity\Trigger;
use Reports\Model\Table\ObligationsTable;
use Reports\Model\Table\SubmissionsTable;
use Throwable;

/**
 * Keeps reports expected after gatherings in step with the gatherings (design section 12, `gathering_with_activity`).
 *
 * For every active trigger of a published form, each gathering with a matching activity gets one obligation per
 * gathering, activity or scheduled entry. It opens when what it covers ends, in the gathering's time zone, and is
 * due `due_offset_days` later. It is anchored to the gathering at the activity's sponsoring branch (or the host),
 * and owned by the trigger's office for the activity, found at that branch or the nearest one above.
 *
 * Changes are reconciled, never replayed, so the gathering hooks and the hourly generator agree:
 * - a cancelled or deleted gathering cancels its unfiled obligations, and un-cancelling brings them back;
 * - an activity or scheduled entry removed before it ends removes its obligation (cancels it if a draft exists);
 * - a new sponsor or office re-routes obligations not yet filed; dates move only before the report opens;
 * - a report already started for an obligation (a draft, or one returned for changes) follows it: its office,
 *   branch, anchor branch, gathering and period are kept the same as the obligation's. A report that is filed
 *   is left as it was filed;
 * - responsibility is looked up each time (`ResponsibleStaff`), so nothing is stored for it.
 *
 * A report is found through `reports_submissions.obligation_id`, which is set from its first draft; the
 * obligation's own `submission_id` is set only when the report is submitted. Each change locks the obligation's
 * row and then its report's, the order filing uses, so a report being submitted at the same moment is either
 * seen as filed and left alone, or waits and is filed for the new owner.
 */
final class TriggerSync
{
    use LocatorAwareTrait;

    /** Gatherings that ended this long before the due date are still caught up, like schedules. */
    private const CATCH_UP_DAYS = 35;

    private ReportPeriods $periods;

    private ReportRouting $routing;

    private ReportTodos $todos;

    /**
     * @var list<\Reports\Model\Entity\Trigger>|null
     */
    private ?array $triggers = null;

    /**
     * @var array{created: int, updated: int, removed: int, cancelled: int, restored: int}
     */
    private array $stats = ['created' => 0, 'updated' => 0, 'removed' => 0, 'cancelled' => 0, 'restored' => 0];

    /**
     * @param \Reports\Services\ReportPeriods|null $periods Kingdom dates.
     * @param \Reports\Services\ReportTodos|null $todos To-dos.
     * @param \Reports\Services\ReportRouting|null $routing Office lookup.
     */
    public function __construct(
        ?ReportPeriods $periods = null,
        ?ReportTodos $todos = null,
        ?ReportRouting $routing = null,
    ) {
        $this->periods = $periods ?? new ReportPeriods();
        $this->todos = $todos ?? new ReportTodos();
        $this->routing = $routing ?? new ReportRouting();
    }

    /**
     * Called by the gathering tables after a gathering, its activities or its schedule change. Does nothing while
     * the Reports module is off or no trigger is active, and never stops the gathering change.
     */
    public static function gatheringChanged(mixed $gatheringId): void
    {
        $gatheringId = (int)$gatheringId;
        if ($gatheringId <= 0) {
            return;
        }
        try {
            if (!ModuleAvailability::enabled('Reports')) {
                return;
            }
            $sync = new self();
            if (!$sync->hasActiveTriggers()) {
                return;
            }
            // The gathering is usually being saved in a transaction. A savepoint keeps a failure here from
            // aborting it: PostgreSQL refuses every later statement in a transaction after an error.
            $connection = $sync->fetchTable('Reports.Obligations')->getConnection();
            $savePoints = $connection->isSavePointsEnabled();
            $connection->enableSavePoints(true);
            try {
                $connection->transactional(function () use ($sync, $gatheringId): bool {
                    $sync->syncGathering($gatheringId);

                    return true;
                });
            } finally {
                $connection->enableSavePoints($savePoints);
            }
        } catch (Throwable $e) {
            Log::error(sprintf('Reports: syncing gathering %d failed: %s', $gatheringId, $e->getMessage()));
        }
    }

    /**
     * Whether any trigger of a published form is active.
     */
    public function hasActiveTriggers(): bool
    {
        return $this->activeTriggers() !== [];
    }

    /**
     * Reconcile every gathering a trigger can still apply to: those ending after the catch-up window opened,
     * and those that already have triggered obligations still open.
     *
     * @return array{created: int, updated: int, removed: int, cancelled: int, restored: int}
     */
    public function syncAll(?DateTime $now = null): array
    {
        $now ??= DateTime::now();
        if ($this->activeTriggers() === []) {
            return $this->stats;
        }
        $maxOffset = max(array_map(fn(Trigger $t): int => (int)$t->due_offset_days, $this->activeTriggers()));
        $since = $now->subDays(self::CATCH_UP_DAYS + $maxOffset + 1);
        $ids = $this->fetchTable('Gatherings')->find('withTrashed')
            ->select(['Gatherings.id'])
            ->where(['Gatherings.end_date >=' => $since])
            ->all()
            ->extract('id')
            ->toList();
        $open = $this->fetchTable('Reports.Obligations')->find()
            ->select(['Obligations.gathering_id'])
            ->where([
                'Obligations.trigger_id IS NOT' => null,
                'Obligations.status IN' => [Obligation::STATUS_UPCOMING, Obligation::STATUS_OPEN],
            ])
            ->distinct(['Obligations.gathering_id'])
            ->all()
            ->extract('gathering_id')
            ->toList();
        foreach (array_unique(array_map('intval', array_merge($ids, $open))) as $gatheringId) {
            try {
                $this->syncGathering($gatheringId, $now);
            } catch (Throwable $e) {
                Log::error(sprintf('Reports: syncing gathering %d failed: %s', $gatheringId, $e->getMessage()));
            }
        }

        return $this->stats;
    }

    /**
     * Reconcile one gathering's triggered obligations.
     *
     * @return array{created: int, updated: int, removed: int, cancelled: int, restored: int}
     */
    public function syncGathering(int $gatheringId, ?DateTime $now = null): array
    {
        $now ??= DateTime::now();
        $triggers = $this->activeTriggers();
        if ($triggers === []) {
            return $this->stats;
        }
        $gathering = $this->fetchTable('Gatherings')->find('withTrashed')
            ->contain([
                'GatheringActivities',
                'GatheringScheduledActivities' => ['fields' => [
                    'id', 'gathering_id', 'gathering_activity_id', 'start_datetime', 'end_datetime', 'has_end_time',
                    'is_other',
                ]],
            ])
            ->where(['Gatherings.id' => $gatheringId])
            ->first();
        if ($gathering === null) {
            return $this->stats;
        }
        $alive = $gathering->deleted === null && $gathering->cancelled_at === null;
        $existing = [];
        $rows = $this->fetchTable('Reports.Obligations')->find()
            ->where([
                'Obligations.gathering_id' => $gatheringId,
                'Obligations.trigger_id IN' => array_map(fn(Trigger $t): int => (int)$t->id, $triggers),
            ])
            ->all();
        foreach ($rows as $row) {
            $existing[$row->trigger_id . ':' . $row->source_type . ':' . $row->source_id] = $row;
        }
        $wanted = [];
        if ($alive) {
            foreach ($triggers as $trigger) {
                foreach ($this->desired($trigger, $gathering) as $key => $plan) {
                    $wanted[$trigger->id . ':' . $key] = $plan + ['trigger' => $trigger];
                }
            }
        }

        foreach ($wanted as $key => $plan) {
            if (isset($existing[$key])) {
                $this->update($existing[$key], $plan, $now);
            } elseif ($plan['due_at'] >= $now->subDays(self::CATCH_UP_DAYS)) {
                $this->create($plan, $gatheringId, $now);
            }
        }
        foreach ($existing as $key => $obligation) {
            if (!isset($wanted[$key])) {
                $this->retire($obligation, $alive, $now);
            }
        }

        return $this->stats;
    }

    /**
     * Active triggers of published, unretired forms.
     *
     * @return list<\Reports\Model\Entity\Trigger>
     */
    private function activeTriggers(): array
    {
        return $this->triggers ??= $this->fetchTable('Reports.Triggers')->find()
            ->contain(['Forms'])
            ->where([
                'Triggers.active' => true,
                'Triggers.trigger_type' => Trigger::TYPE_GATHERING_WITH_ACTIVITY,
                'Forms.current_version_id IS NOT' => null,
                'Forms.retired_at IS' => null,
            ])
            ->orderBy(['Triggers.id' => 'ASC'])
            ->all()
            ->toList();
    }

    /**
     * The obligations one trigger wants for a live gathering, keyed by source type and id.
     *
     * @param \App\Model\Entity\Gathering $gathering With activities and scheduled entries.
     * @return array<string, array<string, mixed>>
     */
    private function desired(Trigger $trigger, $gathering): array
    {
        if (in_array((int)$gathering->gathering_type_id, $trigger->excludedGatheringTypeIds(), true)) {
            return [];
        }
        $host = (int)$gathering->branch_id;
        $zone = $this->gatheringZone($gathering);
        $matching = [];
        foreach ($gathering->gathering_activities as $activity) {
            if ($activity->deleted === null && $trigger->matches((int)$activity->id, $activity->activity_type)) {
                $sponsor = (int)($activity->_joinData->sponsoring_branch_id ?? 0);
                $matching[(int)$activity->id] = $sponsor > 0 ? $sponsor : $host;
            }
        }
        if ($matching === []) {
            return [];
        }
        $gatheringDays = $this->days($gathering->start_date, $gathering->end_date, $zone);
        $plans = [];
        switch ($trigger->granularity) {
            case Trigger::GATHERING:
                $plans[Trigger::SOURCE_TYPES[Trigger::GATHERING] . ':' . $gathering->id] = $this->plan(
                    $trigger,
                    Trigger::SOURCE_TYPES[Trigger::GATHERING],
                    (int)$gathering->id,
                    $host,
                    $trigger->defaultOfficeIds(),
                    $gathering->end_date,
                    $gatheringDays,
                );
                break;
            case Trigger::GATHERING_ACTIVITY:
                foreach ($matching as $activityId => $anchor) {
                    $plans[Trigger::SOURCE_TYPES[Trigger::GATHERING_ACTIVITY] . ':' . $activityId] = $this->plan(
                        $trigger,
                        Trigger::SOURCE_TYPES[Trigger::GATHERING_ACTIVITY],
                        $activityId,
                        $anchor,
                        $trigger->officesFor($activityId),
                        $gathering->end_date,
                        $gatheringDays,
                    );
                }
                break;
            case Trigger::SCHEDULED_ACTIVITY:
                foreach ($gathering->gathering_scheduled_activities as $entry) {
                    $activityId = (int)$entry->gathering_activity_id;
                    if ($entry->is_other || !isset($matching[$activityId])) {
                        continue;
                    }
                    $ends = $entry->has_end_time && $entry->end_datetime !== null
                        ? $entry->end_datetime
                        : new DateTime(
                            $entry->start_datetime->setTimezone($zone)->format('Y-m-d') . ' 23:59:59',
                            $zone,
                        );
                    $plans[Trigger::SOURCE_TYPES[Trigger::SCHEDULED_ACTIVITY] . ':' . $entry->id] = $this->plan(
                        $trigger,
                        Trigger::SOURCE_TYPES[Trigger::SCHEDULED_ACTIVITY],
                        (int)$entry->id,
                        $matching[$activityId],
                        $trigger->officesFor($activityId),
                        $ends,
                        $this->days($entry->start_datetime, $ends, $zone),
                    );
                }
                break;
        }

        return array_filter($plans);
    }

    /**
     * One wanted obligation, or null when no listed office can own it from that branch.
     *
     * @param list<int> $officeIds Offices in order.
     * @param array{0: \Cake\I18n\Date, 1: \Cake\I18n\Date} $days First and last local day.
     * @return array<string, mixed>|null
     */
    private function plan(
        Trigger $trigger,
        string $sourceType,
        int $sourceId,
        int $anchorBranchId,
        array $officeIds,
        DateTime $ends,
        array $days,
    ): ?array {
        $owner = $this->routing->resolve($officeIds, $anchorBranchId)
            ?? $this->routing->resolve($trigger->defaultOfficeIds(), $anchorBranchId);
        if ($owner === null) {
            Log::warning(sprintf(
                'Reports: trigger %d found no office for %s %d at branch %d.',
                $trigger->id,
                $sourceType,
                $sourceId,
                $anchorBranchId,
            ));

            return null;
        }
        $opensAt = new DateTime($ends->setTimezone('UTC')->format('Y-m-d H:i:s'), 'UTC');
        $dueOn = $days[1]->addDays((int)$trigger->due_offset_days);

        return [
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'anchor_branch_id' => $anchorBranchId,
            'office_id' => $owner['office_id'],
            'branch_id' => $owner['branch_id'],
            'period_start' => $days[0],
            'period_end' => $days[1],
            'opens_at' => $opensAt,
            'due_at' => $this->periods->endOfDay($dueOn),
        ];
    }

    /**
     * Create a wanted obligation.
     *
     * @param array<string, mixed> $plan
     */
    private function create(array $plan, int $gatheringId, DateTime $now): void
    {
        /** @var \Reports\Model\Entity\Trigger $trigger */
        $trigger = $plan['trigger'];
        $table = $this->fetchTable('Reports.Obligations');
        $obligation = $table->newEmptyEntity();
        $obligation->patch([
            'form_id' => $trigger->form_id,
            'trigger_id' => $trigger->id,
            'gathering_id' => $gatheringId,
            'source_type' => $plan['source_type'],
            'source_id' => $plan['source_id'],
            'anchor_branch_id' => $plan['anchor_branch_id'],
            'office_id' => $plan['office_id'],
            'branch_id' => $plan['branch_id'],
            'period_start' => $plan['period_start'],
            'period_end' => $plan['period_end'],
            'opens_at' => $plan['opens_at'],
            'due_at' => $plan['due_at'],
            'status' => $plan['opens_at'] <= $now ? Obligation::STATUS_OPEN : Obligation::STATUS_UPCOMING,
        ], ['guard' => false]);
        $table->saveOrFail($obligation);
        // A gathering that already ended gets its to-do now; the open email waits for the hourly run.
        $this->todos->materialize($obligation);
        $this->stats['created']++;
    }

    /**
     * Bring an existing obligation in line with what is wanted: restore it after an un-cancel, re-route it to a
     * new sponsor or office, and move its dates while it has not opened. Its report, when one was started and is
     * not filed, is brought in line with it.
     *
     * @param array<string, mixed> $plan
     */
    private function update(Obligation $existing, array $plan, DateTime $now): void
    {
        $obligations = $this->obligations();
        $obligations->getConnection()->transactional(function () use ($obligations, $existing, $plan, $now): bool {
            $obligation = $obligations->lock((int)$existing->id);
            if ($obligation === null) {
                return true;
            }
            $restoring = $obligation->status === Obligation::STATUS_CANCELLED;
            if (!$restoring && !$obligation->acceptsFiling()) {
                return true;
            }
            if ($restoring && (new RetentionService())->returnedReportRemoved((int)$obligation->id)) {
                // Its report was removed while it was returned: nothing can be filed, so it is not opened.
                $obligations->updateAll(
                    ['status' => Obligation::STATUS_REPORT_REMOVED],
                    ['id' => $obligation->id],
                );
                $this->stats['restored']++;

                return true;
            }
            $changes = [];
            foreach (['anchor_branch_id', 'office_id', 'branch_id'] as $field) {
                if ((int)$obligation->get($field) !== (int)$plan[$field]) {
                    $changes[$field] = $plan[$field];
                }
            }
            $rerouted = $changes !== [];
            if ($restoring || $obligation->status === Obligation::STATUS_UPCOMING) {
                foreach (['opens_at', 'due_at'] as $field) {
                    if ($obligation->get($field) == null || !$obligation->get($field)->equals($plan[$field])) {
                        $changes[$field] = $plan[$field];
                    }
                }
                foreach (['period_start', 'period_end'] as $field) {
                    if ((string)$obligation->get($field) !== (string)$plan[$field]) {
                        $changes[$field] = $plan[$field];
                    }
                }
                $status = ($changes['opens_at'] ?? $obligation->opens_at) <= $now
                    ? Obligation::STATUS_OPEN : Obligation::STATUS_UPCOMING;
                if ($status !== $obligation->status) {
                    $changes['status'] = $status;
                }
            }
            if ($changes !== []) {
                $obligations->updateAll($changes, ['id' => $obligation->id]);
                $obligation->patch($changes, ['guard' => false]);
            }
            // Also when nothing changed now: a report started before an earlier change may still be behind.
            $moved = $this->alignReport($obligation);
            if ($restoring) {
                $this->todos->reinstate($obligation);
                $this->stats['restored']++;
            } elseif ($rerouted) {
                $this->todos->refresh($obligation);
                $this->stats['updated']++;
            } elseif ($changes !== [] || $moved) {
                $this->stats['updated']++;
            }

            return true;
        });
    }

    /**
     * Keep the report started for an obligation the same as the obligation: who owns it, which branch and
     * gathering it is about, and the period it covers. A filed report is left as it was filed.
     *
     * @return bool Whether the report changed.
     */
    private function alignReport(Obligation $obligation): bool
    {
        $submissions = $this->submissions();
        $report = $submissions->lockForObligation((int)$obligation->id);
        if ($report === null || $report->status === Submission::STATUS_SUBMITTED) {
            return false;
        }
        $changes = [];
        foreach (['office_id', 'branch_id', 'anchor_branch_id', 'gathering_id'] as $field) {
            if ((int)$report->get($field) !== (int)$obligation->get($field)) {
                $changes[$field] = $obligation->get($field);
            }
        }
        foreach (['period_start', 'period_end'] as $field) {
            if ((string)$report->get($field) !== (string)$obligation->get($field)) {
                $changes[$field] = $obligation->get($field);
            }
        }
        if ($changes === []) {
            return false;
        }
        $submissions->updateAll($changes, ['id' => $report->id]);

        return true;
    }

    /**
     * An obligation no longer wanted. A cancelled or deleted gathering cancels it until the gathering comes back.
     * An activity or entry removed before it ends removes it, or cancels it when a report was started for it
     * (the draft is kept). One that already opened is kept.
     */
    private function retire(Obligation $existing, bool $gatheringAlive, DateTime $now): void
    {
        $obligations = $this->obligations();
        $obligations->getConnection()->transactional(function () use (
            $obligations,
            $existing,
            $gatheringAlive,
            $now,
        ): bool {
            $obligation = $obligations->lock((int)$existing->id);
            if ($obligation === null || !$obligation->acceptsFiling()) {
                return true;
            }
            if (!$gatheringAlive) {
                $obligations->updateAll(['status' => Obligation::STATUS_CANCELLED], ['id' => $obligation->id]);
                $this->todos->cancel((int)$obligation->id, 0, __('Gathering cancelled.'));
                $this->stats['cancelled']++;

                return true;
            }
            if ($obligation->opens_at <= $now) {
                return true;
            }
            if ($this->submissions()->lockForObligation((int)$obligation->id) !== null) {
                $obligations->updateAll(['status' => Obligation::STATUS_CANCELLED], ['id' => $obligation->id]);
                $this->stats['cancelled']++;

                return true;
            }
            $this->todos->remove((int)$obligation->id);
            $obligations->deleteAll(['id' => $obligation->id]);
            $this->stats['removed']++;

            return true;
        });
    }

    /**
     * The obligations table.
     */
    private function obligations(): ObligationsTable
    {
        $table = $this->fetchTable('Reports.Obligations');
        assert($table instanceof ObligationsTable);

        return $table;
    }

    /**
     * The submissions table.
     */
    private function submissions(): SubmissionsTable
    {
        $table = $this->fetchTable('Reports.Submissions');
        assert($table instanceof SubmissionsTable);

        return $table;
    }

    /**
     * The gathering's own time zone, or the kingdom's.
     *
     * @param \App\Model\Entity\Gathering $gathering
     */
    private function gatheringZone($gathering): DateTimeZone
    {
        $named = (string)$gathering->timezone;
        if ($named !== '' && in_array($named, DateTimeZone::listIdentifiers(), true)) {
            return new DateTimeZone($named);
        }

        return $this->periods->timezone();
    }

    /**
     * First and last local days of a span.
     *
     * @return array{0: \Cake\I18n\Date, 1: \Cake\I18n\Date}
     */
    private function days(DateTime $start, ?DateTime $end, DateTimeZone $zone): array
    {
        $first = new Date($start->setTimezone($zone)->format('Y-m-d'));
        $last = $end !== null ? new Date($end->setTimezone($zone)->format('Y-m-d')) : $first;

        return [$first, $last < $first ? $first : $last];
    }
}
