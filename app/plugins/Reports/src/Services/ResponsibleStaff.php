<?php
declare(strict_types=1);

namespace Reports\Services;

use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\ORM\Query\SelectQuery;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Trigger;

/**
 * Gathering staff responsible for what a report after a gathering covers (design section 12). Responsibility is
 * looked up each time, so changing who is responsible reassigns the to-do straight away.
 *
 * - a scheduled entry: staff responsible for that entry, or failing that for its activity;
 * - a gathering activity: staff responsible for that activity or any of its scheduled entries;
 * - a whole gathering: staff responsible for any matching activity or its entries.
 *
 * Only staff with a linked member account count.
 */
final class ResponsibleStaff
{
    use LocatorAwareTrait;

    /**
     * Members by obligation id, worked out so far.
     *
     * @var array<int, list<int>>
     */
    private array $byObligation = [];

    /**
     * Members responsible for what an obligation covers. Empty for a scheduled report.
     *
     * @return list<int>
     */
    public function forObligation(Obligation $obligation): array
    {
        $id = (int)$obligation->id;
        if ($id > 0 && isset($this->byObligation[$id])) {
            return $this->byObligation[$id];
        }
        $members = $this->resolve($obligation);
        if ($id > 0) {
            $this->byObligation[$id] = $members;
        }

        return $members;
    }

    /**
     * Whether the member is responsible for what the obligation covers.
     */
    public function isResponsible(int $memberId, Obligation $obligation): bool
    {
        return $memberId > 0 && in_array($memberId, $this->forObligation($obligation), true);
    }

    /**
     * Gatherings where the member is staff responsible for something. Cheap enough for every to-do badge.
     */
    public function gatheringIdsQuery(int $memberId): SelectQuery
    {
        return $this->fetchTable('GatheringStaff')->find()
            ->select(['GatheringStaff.gathering_id'])
            ->innerJoinWith('GatheringResponsibilities')
            ->where(['GatheringStaff.member_id' => $memberId, 'GatheringStaff.deleted IS' => null])
            ->distinct(['GatheringStaff.gathering_id']);
    }

    /**
     * Whether the member is responsible, on a gathering that ran within the window, for one of the chosen
     * gathering activities (any activity when none are chosen), directly or through a scheduled entry. This is
     * the `responsible_staff` filing rule.
     *
     * @param list<int> $activityIds Gathering activities; empty for any.
     * @param int $daysAfter Days after the gathering ends that the rule still matches.
     */
    public function matchesRule(int $memberId, array $activityIds, int $daysAfter, ?DateTime $now = null): bool
    {
        $now ??= DateTime::now();
        $query = $this->fetchTable('GatheringResponsibilities')->find()
            ->innerJoinWith('GatheringStaff.Gatherings')
            ->leftJoinWith('GatheringsGatheringActivities')
            ->leftJoinWith('GatheringScheduledActivities')
            ->where([
                'GatheringStaff.member_id' => $memberId,
                'GatheringStaff.deleted IS' => null,
                'Gatherings.deleted IS' => null,
                'Gatherings.cancelled_at IS' => null,
                'Gatherings.start_date <=' => $now,
                'Gatherings.end_date >=' => $now->subDays(max(0, $daysAfter)),
            ]);
        if ($activityIds !== []) {
            $query->where(['OR' => [
                'GatheringsGatheringActivities.gathering_activity_id IN' => $activityIds,
                'GatheringScheduledActivities.gathering_activity_id IN' => $activityIds,
            ]]);
        }

        return $query->count() > 0;
    }

    /**
     * Work out the members for one obligation.
     *
     * @return list<int>
     */
    private function resolve(Obligation $obligation): array
    {
        $gatheringId = (int)$obligation->gathering_id;
        if ($gatheringId <= 0 || $obligation->source_type === null) {
            return [];
        }
        switch ($obligation->source_type) {
            case Trigger::SOURCE_TYPES[Trigger::SCHEDULED_ACTIVITY]:
                $entry = $this->fetchTable('GatheringScheduledActivities')->find()
                    ->select(['id', 'gathering_activity_id'])
                    ->where(['id' => (int)$obligation->source_id, 'gathering_id' => $gatheringId])
                    ->first();
                if ($entry === null) {
                    return [];
                }
                $members = $this->members($gatheringId, ['GatheringScheduledActivities.id' => (int)$entry->id]);
                if ($members === [] && $entry->gathering_activity_id !== null) {
                    $members = $this->members($gatheringId, [
                        'GatheringsGatheringActivities.gathering_activity_id' => (int)$entry->gathering_activity_id,
                    ]);
                }

                return $members;
            case Trigger::SOURCE_TYPES[Trigger::GATHERING_ACTIVITY]:
                return $this->forActivities($gatheringId, [(int)$obligation->source_id]);
            case Trigger::SOURCE_TYPES[Trigger::GATHERING]:
                $trigger = $obligation->trigger
                    ?? ($obligation->trigger_id !== null
                        ? $this->fetchTable('Reports.Triggers')->find()
                            ->where(['id' => $obligation->trigger_id])
                            ->first()
                        : null);

                $activityIds = $trigger === null ? null : $this->matching($trigger, $gatheringId);

                return $this->forActivities($gatheringId, $activityIds);
        }

        return [];
    }

    /**
     * Members responsible for any of the activities (every activity when null), or their scheduled entries.
     *
     * @param list<int>|null $activityIds
     * @return list<int>
     */
    private function forActivities(int $gatheringId, ?array $activityIds): array
    {
        if ($activityIds === []) {
            return [];
        }
        if ($activityIds === null) {
            return $this->members($gatheringId, []);
        }

        return $this->members($gatheringId, ['OR' => [
            'GatheringsGatheringActivities.gathering_activity_id IN' => $activityIds,
            'GatheringScheduledActivities.gathering_activity_id IN' => $activityIds,
        ]]);
    }

    /**
     * The trigger's matching activities at the gathering.
     *
     * @return list<int>
     */
    private function matching(Trigger $trigger, int $gatheringId): array
    {
        $rows = $this->fetchTable('GatheringsGatheringActivities')->find()
            ->contain(['GatheringActivities' => ['fields' => ['id', 'activity_type']]])
            ->where(['GatheringsGatheringActivities.gathering_id' => $gatheringId])
            ->all();
        $ids = [];
        foreach ($rows as $row) {
            $activity = $row->gathering_activity;
            if ($activity !== null && $trigger->matches((int)$activity->id, $activity->activity_type)) {
                $ids[] = (int)$activity->id;
            }
        }

        return $ids;
    }

    /**
     * Distinct member ids of live staff at the gathering with a matching responsibility.
     *
     * @param array<mixed> $conditions On the responsibility's activity link or scheduled entry.
     * @return list<int>
     */
    private function members(int $gatheringId, array $conditions): array
    {
        $query = $this->fetchTable('GatheringResponsibilities')->find()
            ->select(['member_id' => 'GatheringStaff.member_id'])
            ->innerJoinWith('GatheringStaff')
            ->leftJoinWith('GatheringsGatheringActivities')
            ->leftJoinWith('GatheringScheduledActivities')
            ->where([
                'GatheringStaff.gathering_id' => $gatheringId,
                'GatheringStaff.member_id IS NOT' => null,
                'GatheringStaff.deleted IS' => null,
            ])
            ->distinct(['GatheringStaff.member_id'])
            ->enableHydration(false);
        if ($conditions !== []) {
            $query->where($conditions);
        }
        $ids = array_map(static fn(array $row): int => (int)$row['member_id'], $query->all()->toList());
        sort($ids);

        return array_values(array_unique($ids));
    }
}
