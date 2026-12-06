<?php
declare(strict_types=1);

namespace Reports\Services;

use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Reports\Model\Entity\Schedule;

/**
 * Where a schedule expects reports (design section 8). A branch is expected when:
 *
 * 1. the office has a current officer or ER there; or
 * 2. the office is empty there, the schedule lets someone else file (`stand_in_policy` is not `no_one`), and
 *    either the office is required for that kind of branch or it was held there within `vacancy_grace_months`.
 *
 * Branches exempted from the schedule (until their end date) are never expected.
 */
final class ScheduleCoverage
{
    use LocatorAwareTrait;

    /**
     * @var array<int, array<int, true>> Schedule id => exempt branch ids, for the day last asked about.
     */
    private array $exempt = [];

    private ?string $exemptDay = null;

    /**
     * Branch ids where the schedule expects a report now.
     *
     * @return list<int>
     */
    public function branches(Schedule $schedule, Date $today, ?DateTime $now = null): array
    {
        $now ??= DateTime::now();
        $officeId = (int)$schedule->office_id;
        $branches = $this->heldAt($officeId, $now);

        if ($schedule->stand_in_policy !== 'no_one') {
            $office = $this->fetchTable('Officers.Offices')->get($officeId);
            $types = array_values(array_filter($office->branch_types, fn($t) => $t !== ''));
            if ($office->required_office && $types !== []) {
                $required = $this->fetchTable('Branches')->find()
                    ->select(['Branches.id'])
                    ->where(['Branches.type IN' => $types, 'Branches.can_have_officers' => true])
                    ->all()
                    ->extract('id')
                    ->toList();
                $branches = array_merge($branches, array_map('intval', $required));
            }
            $branches = array_merge($branches, $this->heldWithin($schedule, $now));
        }

        $exempt = $this->exemptFor((int)$schedule->id, $today);
        $branches = array_values(array_unique(array_filter($branches, fn($id) => !isset($exempt[$id]))));
        sort($branches);

        return $branches;
    }

    /**
     * Whether the schedule expects a report at one branch now.
     */
    public function expects(Schedule $schedule, int $branchId, Date $today, ?DateTime $now = null): bool
    {
        return in_array($branchId, $this->branches($schedule, $today, $now), true);
    }

    /**
     * Whether a branch is exempt from the schedule on a day.
     */
    public function isExempt(Schedule $schedule, int $branchId, Date $today): bool
    {
        return isset($this->exemptFor((int)$schedule->id, $today)[$branchId]);
    }

    /**
     * Branches where someone holds the office now (officer or ER).
     *
     * @return list<int>
     */
    private function heldAt(int $officeId, DateTime $now): array
    {
        return array_map('intval', $this->fetchTable('Officers.Officers')->find('current', effectiveDate: $now)
            ->select(['Officers.branch_id'])
            ->distinct(['Officers.branch_id'])
            ->where(['Officers.office_id' => $officeId])
            ->all()
            ->extract('branch_id')
            ->toList());
    }

    /**
     * Branches where the office was held within the schedule's grace period.
     *
     * @return list<int>
     */
    private function heldWithin(Schedule $schedule, DateTime $now): array
    {
        $grace = max(0, (int)($schedule->vacancy_grace_months ?? 12));
        if ($grace === 0) {
            return [];
        }

        return array_map('intval', $this->fetchTable('Officers.Officers')->find()
            ->select(['Officers.branch_id'])
            ->distinct(['Officers.branch_id'])
            ->where([
                'Officers.office_id' => (int)$schedule->office_id,
                'Officers.start_on <=' => $now,
                'Officers.expires_on >=' => $now->subMonths($grace),
            ])
            ->all()
            ->extract('branch_id')
            ->toList());
    }

    /**
     * Exempt branches of a schedule on a day, loaded for every schedule at once.
     *
     * @return array<int, true>
     */
    private function exemptFor(int $scheduleId, Date $today): array
    {
        if ($this->exemptDay !== $today->format('Y-m-d')) {
            $ids = $this->fetchTable('Reports.Schedules')->find()->select(['id'])->all()->extract('id')->toList();
            /** @var \Reports\Model\Table\ScheduleExemptionsTable $exemptions */
            $exemptions = $this->fetchTable('Reports.ScheduleExemptions');
            $this->exempt = $exemptions->exemptBranches(array_map('intval', $ids), $today);
            $this->exemptDay = $today->format('Y-m-d');
        }

        return $this->exempt[$scheduleId] ?? [];
    }
}
