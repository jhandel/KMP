<?php
declare(strict_types=1);

namespace Officers\Services;

use Cake\ORM\Locator\LocatorAwareTrait;
use Officers\Model\Entity\Office;

/**
 * Who an office at a branch reports to: the one place that works out the reporting chain.
 *
 * Hiring stores the result on each officer row (`reports_to_office_id`, `reports_to_branch_id`). Reports uses
 * it for an office whether or not anyone holds it, to find the offices above a report.
 *
 * A deputy office reports to the office it deputises for, at the same branch. Any other office reports to its
 * `reports_to` office at the nearest branch above where that office can exist; an office that may skip a level
 * (`can_skip_report`) reports to the nearest branch above where its upline office is actually filled.
 */
final class ReportingChain
{
    use LocatorAwareTrait;

    /** Guard against a misconfigured office tree that loops. */
    private const MAX_LEVELS = 20;

    /**
     * Offices loaded so far.
     *
     * @var array<int, \Officers\Model\Entity\Office|null>
     */
    private array $offices = [];

    /**
     * The reporting fields hiring stores on an officer row.
     *
     * @return array{reports_to_office_id: int|null, reports_to_branch_id: int|null, deputy_to_office_id: int|null, deputy_to_branch_id: int|null}
     */
    public function reportingFields(object $office, int $branchId): array
    {
        $result = [
            'reports_to_office_id' => null,
            'reports_to_branch_id' => null,
            'deputy_to_office_id' => null,
            'deputy_to_branch_id' => null,
        ];

        if ($office->deputy_to_id != null) {
            $result['deputy_to_branch_id'] = $branchId;
            $result['deputy_to_office_id'] = $office->deputy_to_id;
            $result['reports_to_branch_id'] = $branchId;
            $result['reports_to_office_id'] = $office->deputy_to_id;

            return $result;
        }

        $result['reports_to_office_id'] = $office->reports_to_id;
        $branches = $this->fetchTable('Branches');
        $branch = $branches->get($branchId);
        if ($branch->parent_id == null) {
            return $result;
        }

        /** @var \Officers\Model\Table\OfficesTable $offices */
        $offices = $this->fetchTable('Officers.Offices');
        if (!$office->can_skip_report) {
            $result['reports_to_branch_id'] = $offices->findCompatibleBranchForOffice(
                (int)$branch->parent_id,
                $office->reports_to_id,
            );

            return $result;
        }

        $officers = $this->fetchTable('Officers.Officers');
        $currentBranchId = $branch->parent_id;
        $previousBranchId = $branchId;
        while ($currentBranchId != null) {
            $filled = $officers->find('Current')
                ->where(['branch_id' => $currentBranchId, 'office_id' => $office->reports_to_id])
                ->count() > 0;
            if ($filled) {
                $result['reports_to_branch_id'] = (int)$currentBranchId;

                return $result;
            }
            $previousBranchId = (int)$currentBranchId;
            $currentBranchId = $branches->get($currentBranchId)->parent_id;
        }
        $result['reports_to_branch_id'] = $offices->findCompatibleBranchForOffice(
            $previousBranchId,
            $office->reports_to_id,
        );

        return $result;
    }

    /**
     * The office directly above an office at a branch, or null at the top of the tree.
     *
     * @return array{office_id: int, branch_id: int}|null
     */
    public function upline(int $officeId, int $branchId): ?array
    {
        $office = $this->office($officeId);
        if ($office === null) {
            return null;
        }
        $fields = $this->reportingFields($office, $branchId);
        if ($fields['reports_to_office_id'] === null || $fields['reports_to_branch_id'] === null) {
            return null;
        }

        return [
            'office_id' => (int)$fields['reports_to_office_id'],
            'branch_id' => (int)$fields['reports_to_branch_id'],
        ];
    }

    /**
     * Every office above an office at a branch, nearest first, up to the top of the tree.
     *
     * @return list<array{office_id: int, branch_id: int}>
     */
    public function above(int $officeId, int $branchId): array
    {
        $chain = [];
        $seen = [$officeId . ':' . $branchId => true];
        $seat = $this->upline($officeId, $branchId);
        $levels = 0;
        while ($seat !== null && $levels < self::MAX_LEVELS) {
            $key = $seat['office_id'] . ':' . $seat['branch_id'];
            if (isset($seen[$key])) {
                break;
            }
            $seen[$key] = true;
            $chain[] = $seat;
            $levels++;
            $seat = $this->upline($seat['office_id'], $seat['branch_id']);
        }

        return $chain;
    }

    /**
     * An office with the fields the chain needs, cached for the life of this object.
     */
    private function office(int $officeId): ?Office
    {
        if (!array_key_exists($officeId, $this->offices)) {
            /** @var \Officers\Model\Entity\Office|null $office */
            $office = $this->fetchTable('Officers.Offices')->find()
                ->select(['id', 'deputy_to_id', 'reports_to_id', 'can_skip_report'])
                ->where(['id' => $officeId])
                ->first();
            $this->offices[$officeId] = $office;
        }

        return $this->offices[$officeId];
    }
}
