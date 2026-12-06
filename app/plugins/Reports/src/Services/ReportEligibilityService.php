<?php
declare(strict_types=1);

namespace Reports\Services;

use Activities\Model\Entity\Authorization;
use App\KMP\KmpIdentityInterface;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Schedule;

/**
 * Who can file a scheduled report (design section 9), and the reports a member can file now.
 *
 * In order: the officer or their Emergency Replacement (ER); anyone who held the office during the period;
 * the office's deputies when the schedule allows them; then, only while the office is empty at that
 * branch, stand-ins under the schedule's policy: officers above the office for every policy except
 * `no_one`, plus warranted officers, authorized members or any member of the branch.
 */
final class ReportEligibilityService
{
    use LocatorAwareTrait;

    /** How far back a past holder's term can end and still matter. */
    private const PAST_HOLDER_MONTHS = 13;

    /** Capacities that only exist while the office is empty. */
    private const STAND_IN_CAPACITIES = ['upline', 'stand_in', 'authorized', 'member'];

    /** Stand-in policies open to members of the branch, not only officers above the office. */
    private const BRANCH_WIDE_POLICIES = ['other_officer', 'authorized_for_activity', 'any_member'];

    private ObligationService $obligations;

    private OfficeReach $reach;

    /**
     * @var array<string, bool>
     */
    private array $vacancy = [];

    /**
     * @param \Reports\Services\ObligationService|null $obligations Obligation service.
     * @param \Reports\Services\OfficeReach|null $reach Upline reach.
     */
    public function __construct(?ObligationService $obligations = null, ?OfficeReach $reach = null)
    {
        $this->obligations = $obligations ?? new ObligationService();
        $this->reach = $reach ?? new OfficeReach();
    }

    /**
     * The capacity the member may file this obligation in, or null when they can't.
     *
     * @return string|null One of `Submission::CAPACITIES` keys.
     */
    public function capacityFor(KmpIdentityInterface $user, Obligation $obligation, ?DateTime $now = null): ?string
    {
        $memberId = (int)$user->getIdentifier();
        $officeId = (int)$obligation->office_id;
        $branchId = (int)$obligation->branch_id;
        $schedule = $obligation->schedule
            ?? ($obligation->schedule_id !== null
                ? $this->fetchTable('Reports.Schedules')->get($obligation->schedule_id)
                : null);

        $holding = $this->currentHolding($memberId, $officeId, $branchId, $now);
        if ($holding !== null) {
            return $holding ? 'emergency_replacement' : 'officer';
        }
        if ($this->heldDuring($memberId, $officeId, $branchId, $obligation->period_start, $obligation->period_end)) {
            return 'past_holder';
        }
        if ($schedule?->allow_deputies && $this->isDeputy($memberId, $officeId, $branchId, $now)) {
            return 'deputy';
        }

        $policy = $schedule?->stand_in_policy ?? 'no_one';
        if ($policy === 'no_one' || !$this->isVacant($officeId, $branchId, $now)) {
            return null;
        }
        if ($this->reach->reaches($user, $officeId, $branchId)) {
            return 'upline';
        }

        return $this->standInCapacity($user, $schedule, $branchId, $now);
    }

    /**
     * Open reports the member can file, with their capacity, soonest due first. Creates the current
     * period's obligation for each schedule they file as officer, ER, deputy, past holder or stand-in.
     *
     * @return list<array{obligation: \Reports\Model\Entity\Obligation, capacity: string}>
     */
    public function fileable(KmpIdentityInterface $user, ?DateTime $now = null): array
    {
        $memberId = (int)$user->getIdentifier();
        $schedules = $this->activeSchedules();
        if ($schedules === []) {
            return [];
        }

        // (office, branch) pairs worth looking at, and the schedules to open there.
        $pairs = [];
        $positions = $this->fetchTable('Officers.Officers')->find('current', effectiveDate: $now)
            ->contain(['Offices' => ['fields' => ['Offices.id', 'Offices.deputy_to_id']]])
            ->select(['Officers.office_id', 'Officers.branch_id'])
            ->where(['Officers.member_id' => $memberId])
            ->all();
        foreach ($positions as $position) {
            $pairs[$position->office_id . ':' . $position->branch_id] = [$position->office_id, $position->branch_id];
            $deputyTo = $position->office?->deputy_to_id;
            if ($deputyTo !== null) {
                $pairs[$deputyTo . ':' . $position->branch_id] = [(int)$deputyTo, $position->branch_id];
            }
        }
        $past = $this->fetchTable('Officers.Officers')->find()
            ->select(['Officers.office_id', 'Officers.branch_id'])
            ->where([
                'Officers.member_id' => $memberId,
                'Officers.office_id IN' => array_keys($schedules),
                'Officers.expires_on >=' => ($now ?? DateTime::now())->subMonths(self::PAST_HOLDER_MONTHS),
            ])
            ->enableHydration(false)
            ->all();
        foreach ($past as $row) {
            $pairs[$row['office_id'] . ':' . $row['branch_id']] = [(int)$row['office_id'], (int)$row['branch_id']];
        }
        $homeBranch = $user->getAsMember()->branch_id;
        if ($homeBranch !== null) {
            foreach ($schedules as $officeId => $officeSchedules) {
                foreach ($officeSchedules as $schedule) {
                    if (in_array($schedule->stand_in_policy, self::BRANCH_WIDE_POLICIES, true)) {
                        $pairs[$officeId . ':' . $homeBranch] = [$officeId, (int)$homeBranch];
                    }
                }
            }
        }

        // Open the current period wherever the member can file it.
        $periods = $this->obligations->periods();
        foreach ($pairs as [$officeId, $branchId]) {
            foreach ($schedules[$officeId] ?? [] as $schedule) {
                $period = $periods->latestOpened($schedule, $now);
                if ($period === null) {
                    continue;
                }
                $probe = new Obligation([
                    'office_id' => $officeId,
                    'branch_id' => $branchId,
                    'schedule_id' => $schedule->id,
                    'period_start' => $period['period_start'],
                    'period_end' => $period['period_end'],
                ], ['guard' => false]);
                $probe->set('schedule', $schedule);
                $capacity = $this->capacityFor($user, $probe, $now);
                if ($capacity === null) {
                    continue;
                }
                $standIn = in_array($capacity, self::STAND_IN_CAPACITIES, true);
                if ($standIn && !$this->isExpected($schedule, $branchId, $now)) {
                    continue;
                }
                $this->obligations->ensure($schedule, $branchId, $period, $now);
            }
        }

        if ($pairs === []) {
            return [];
        }
        $conditions = [];
        foreach ($pairs as [$officeId, $branchId]) {
            $conditions[] = ['Obligations.office_id' => $officeId, 'Obligations.branch_id' => $branchId];
        }
        $open = $this->fetchTable('Reports.Obligations')->find()
            ->contain(['Forms', 'Offices', 'Branches', 'Schedules', 'Submissions'])
            ->where([
                'Obligations.status IN' => [Obligation::STATUS_OPEN, Obligation::STATUS_UPCOMING],
                'Obligations.opens_at <=' => $now ?? DateTime::now(),
                'OR' => $conditions,
            ])
            ->orderBy(['Obligations.due_at' => 'ASC', 'Obligations.id' => 'ASC'])
            ->all();

        $result = [];
        foreach ($open as $obligation) {
            $capacity = $this->capacityFor($user, $obligation, $now);
            if ($capacity !== null) {
                $result[] = ['obligation' => $obligation, 'capacity' => $capacity];
            }
        }

        return $result;
    }

    /**
     * Active schedules of published, unretired forms, by office id.
     *
     * @return array<int, list<\Reports\Model\Entity\Schedule>>
     */
    private function activeSchedules(): array
    {
        $byOffice = [];
        $schedules = $this->fetchTable('Reports.Schedules')->find()
            ->contain(['Forms'])
            ->where([
                'Schedules.active' => true,
                'Forms.current_version_id IS NOT' => null,
                'Forms.retired_at IS' => null,
            ])
            ->all();
        foreach ($schedules as $schedule) {
            $byOffice[(int)$schedule->office_id][] = $schedule;
        }

        return $byOffice;
    }

    /**
     * Whether the member holds the office there now: null if not, true for an ER assignment.
     */
    private function currentHolding(int $memberId, int $officeId, int $branchId, ?DateTime $now): ?bool
    {
        $row = $this->fetchTable('Officers.Officers')->find('current', effectiveDate: $now)
            ->select(['Officers.is_emergency_replacement'])
            ->where([
                'Officers.member_id' => $memberId,
                'Officers.office_id' => $officeId,
                'Officers.branch_id' => $branchId,
            ])
            ->orderBy(['Officers.is_emergency_replacement' => 'ASC'])
            ->enableHydration(false)
            ->first();

        return $row === null ? null : (bool)$row['is_emergency_replacement'];
    }

    /**
     * Whether the member held the office there at any time in the period.
     */
    private function heldDuring(int $memberId, int $officeId, int $branchId, ?Date $start, ?Date $end): bool
    {
        if ($start === null || $end === null) {
            return false;
        }

        return $this->fetchTable('Officers.Officers')->exists([
            'Officers.member_id' => $memberId,
            'Officers.office_id' => $officeId,
            'Officers.branch_id' => $branchId,
            'Officers.start_on <=' => $end->format('Y-m-d') . ' 23:59:59',
            'OR' => [
                'Officers.expires_on >=' => $start->format('Y-m-d'),
                'Officers.expires_on IS' => null,
            ],
        ]);
    }

    /**
     * Whether the member is a current deputy of the office at that branch.
     */
    private function isDeputy(int $memberId, int $officeId, int $branchId, ?DateTime $now): bool
    {
        return $this->fetchTable('Officers.Officers')->find('current', effectiveDate: $now)
            ->innerJoinWith('Offices')
            ->where([
                'Officers.member_id' => $memberId,
                'Officers.branch_id' => $branchId,
                'Offices.deputy_to_id' => $officeId,
            ])
            ->count() > 0;
    }

    /**
     * Whether nobody holds the office at that branch now (neither an officer nor an ER).
     */
    private function isVacant(int $officeId, int $branchId, ?DateTime $now): bool
    {
        $key = $officeId . ':' . $branchId;

        return $this->vacancy[$key] ??= $this->fetchTable('Officers.Officers')->find('current', effectiveDate: $now)
            ->where(['Officers.office_id' => $officeId, 'Officers.branch_id' => $branchId])
            ->count() === 0;
    }

    /**
     * Whether an empty office is still expected to report at a branch (design section 8): it is a required
     * office for that kind of branch, or it was held there within the schedule's grace period.
     */
    private function isExpected(Schedule $schedule, int $branchId, ?DateTime $now): bool
    {
        /** @var \Officers\Model\Entity\Office $office */
        $office = $this->fetchTable('Officers.Offices')->get($schedule->office_id);
        if ($office->required_office) {
            $branch = $this->fetchTable('Branches')->find()
                ->select(['type'])
                ->where(['id' => $branchId])
                ->enableHydration(false)
                ->first();
            $types = $office->branch_types;
            if ($types === [] || in_array($branch['type'] ?? null, $types, true)) {
                return true;
            }
        }
        $grace = max(0, (int)($schedule->vacancy_grace_months ?? 12));

        return $this->fetchTable('Officers.Officers')->exists([
            'Officers.office_id' => $schedule->office_id,
            'Officers.branch_id' => $branchId,
            'Officers.expires_on >=' => ($now ?? DateTime::now())->subMonths($grace),
        ]);
    }

    /**
     * Stand-in capacity under the branch-wide policies.
     */
    private function standInCapacity(
        KmpIdentityInterface $user,
        ?Schedule $schedule,
        int $branchId,
        ?DateTime $now,
    ): ?string {
        $memberId = (int)$user->getIdentifier();
        $config = (array)($schedule?->stand_in_config ?? []);
        switch ($schedule?->stand_in_policy) {
            case 'other_officer':
                $query = $this->fetchTable('Officers.Officers')->find('current', effectiveDate: $now)
                    ->innerJoinWith('Offices')
                    ->where(['Officers.member_id' => $memberId, 'Officers.branch_id' => $branchId]);
                $departments = array_values(array_filter((array)($config['department_ids'] ?? []), 'is_int'));
                if ($departments !== []) {
                    $query->where(['Offices.department_id IN' => $departments]);
                }

                return $query->count() > 0 ? 'stand_in' : null;
            case 'authorized_for_activity':
                $activities = array_values(array_filter((array)($config['activity_ids'] ?? []), 'is_int'));
                if ($activities === [] || (int)$user->getAsMember()->branch_id !== $branchId) {
                    return null;
                }
                $authorized = $this->fetchTable('Activities.Authorizations')->find('current', effectiveDate: $now)
                    ->where([
                        'Authorizations.member_id' => $memberId,
                        'Authorizations.activity_id IN' => $activities,
                        'Authorizations.status' => Authorization::APPROVED_STATUS,
                    ])
                    ->count() > 0;

                return $authorized ? 'authorized' : null;
            case 'any_member':
                return (int)$user->getAsMember()->branch_id === $branchId ? 'member' : null;
        }

        return null;
    }
}
