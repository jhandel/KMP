<?php
declare(strict_types=1);

namespace Reports\Services;

use App\Model\Entity\ActionItem;
use App\Services\Security\MemberSecurityGraph;
use Cake\ORM\Locator\LocatorAwareTrait;

/**
 * Who sees a report's to-do: whoever holds the report's office at its branch now, which is the officer and their
 * Emergency Replacement (design section 10). Deputies, past holders and stand-ins can file the report from My
 * Reports but get no to-do.
 *
 * A report after a gathering (`responsible_staff` in the config) is shared instead by the gathering staff
 * responsible for what it covers, looked up each time. Only when none of them has an account does it go to the
 * office. `ReportTodoDelegationProvider` lets the To-Dos badge find those staff as candidates.
 *
 * The item stores `assignee_config {kind: 'office', source_id: <office id>}` and the branch, so the To-Dos
 * badge finds office candidates through the stored office lookup and this class only confirms them.
 */
class ReportTodoAssigneeResolver
{
    use LocatorAwareTrait;

    public const KIND_OFFICE = 'office';

    private ?ResponsibleStaff $staff = null;

    /**
     * Responsible members by obligation id, for items already checked.
     *
     * @var array<int, list<int>>
     */
    private array $responsible = [];

    /**
     * Whether a member holds the item's office at its branch now (the To-Dos fast path).
     */
    public function isMemberEligible(ActionItem $item, int $memberId): bool
    {
        $responsible = $this->responsibleFor($item);
        if ($responsible !== []) {
            return in_array($memberId, $responsible, true);
        }
        [$officeId, $branchId] = $this->seat($item);
        if ($memberId <= 0 || $officeId === null || $branchId === null) {
            return false;
        }
        foreach (MemberSecurityGraph::currentOfficeScopes($memberId) as $scope) {
            if ($scope['office_id'] === $officeId && $scope['branch_id'] === $branchId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Members who hold the item's office at its branch now.
     *
     * @return list<int>
     */
    public function resolveMemberIds(ActionItem $item): array
    {
        $responsible = $this->responsibleFor($item);
        if ($responsible !== []) {
            return $responsible;
        }
        [$officeId, $branchId] = $this->seat($item);
        if ($officeId === null || $branchId === null) {
            return [];
        }

        return array_values(array_unique(array_map(
            'intval',
            $this->fetchTable('Officers.Officers')->find('current')
                ->select(['Officers.member_id'])
                ->where(['Officers.office_id' => $officeId, 'Officers.branch_id' => $branchId])
                ->all()
                ->extract('member_id')
                ->toList(),
        )));
    }

    /**
     * Responsible staff of a report after a gathering; empty for other to-dos, or when nobody responsible has an
     * account (then the office has it).
     *
     * @return list<int>
     */
    private function responsibleFor(ActionItem $item): array
    {
        if (empty(((array)($item->assignee_config ?? []))['responsible_staff'])) {
            return [];
        }
        $obligationId = (int)$item->entity_id;
        if (!isset($this->responsible[$obligationId])) {
            $obligation = $this->fetchTable('Reports.Obligations')->find()
                ->where(['Obligations.id' => $obligationId])
                ->first();
            $this->staff ??= new ResponsibleStaff();
            $this->responsible[$obligationId] = $obligation === null ? [] : $this->staff->forObligation($obligation);
        }

        return $this->responsible[$obligationId];
    }

    /**
     * The item's office and branch.
     *
     * @return array{0: int|null, 1: int|null}
     */
    private function seat(ActionItem $item): array
    {
        $config = (array)($item->assignee_config ?? []);
        if (($config['kind'] ?? null) !== self::KIND_OFFICE) {
            return [null, null];
        }
        $officeId = (int)($config['source_id'] ?? 0);

        return [$officeId > 0 ? $officeId : null, $item->branch_id !== null ? (int)$item->branch_id : null];
    }
}
