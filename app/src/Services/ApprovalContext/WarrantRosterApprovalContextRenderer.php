<?php
declare(strict_types=1);

namespace App\Services\ApprovalContext;

use App\Model\Entity\Warrant;
use App\Model\Entity\WarrantRoster;
use App\Model\Entity\WorkflowInstance;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use Cake\Routing\Router;
use Reports\Services\Compliance;
use Reports\Services\ReportPeriods;
use Throwable;

/**
 * Provides rich display context for warrant roster approvals
 * shown in the unified approvals queue.
 */
class WarrantRosterApprovalContextRenderer implements ApprovalContextRendererInterface
{
    /**
     * @inheritDoc
     */
    public function canRender(WorkflowInstance $instance): bool
    {
        return $instance->entity_type === 'WarrantRosters';
    }

    /**
     * @inheritDoc
     */
    public function render(WorkflowInstance $instance): ApprovalContext
    {
        $context = $instance->context ?? [];
        $triggerData = $context['trigger'] ?? $context['event'] ?? $context;

        $rosterId = $triggerData['rosterId'] ?? $instance->entity_id;
        $rosterName = $triggerData['rosterName'] ?? null;
        $approvalsRequired = $triggerData['approvalsRequired'] ?? null;

        $roster = $this->loadRoster((int)$rosterId);

        if ($roster !== null) {
            $rosterName = $rosterName ?? $roster->name;
            $approvalsRequired = $approvalsRequired ?? $roster->approvals_required;
        }

        $rosterName = $rosterName ?? __('Unknown Roster');
        $warrantCount = $this->getWarrantCount((int)$rosterId, $roster?->status);
        $creatorName = $this->loadCreatorName($roster->created_by ?? null);

        $title = __('Warrant Roster: {0}', $rosterName);

        $description = $creatorName
            ? __('{0} submitted {1} warrant(s) for approval', $creatorName, $warrantCount)
            : __('{0} warrant(s) submitted for approval', $warrantCount);

        $fields = [
            ['label' => __('Roster Name'), 'value' => (string)$rosterName],
            ['label' => __('Warrant Count'), 'value' => (string)$warrantCount],
            ['label' => __('Approvals Required'), 'value' => (string)($approvalsRequired ?? __('N/A'))],
            ['label' => __('Status'), 'value' => (string)($roster->status ?? __('Pending'))],
            ['label' => __('Created By'), 'value' => $creatorName ?? __('Unknown')],
        ];
        foreach ($this->missedReports((int)$rosterId, $roster?->status) as $warning) {
            $fields[] = $warning;
        }

        $entityUrl = $this->buildEntityUrl($rosterId);

        return new ApprovalContext(
            title: $title,
            description: $description,
            fields: $fields,
            entityUrl: $entityUrl,
            icon: 'file-check',
            requester: $creatorName,
            requesterMemberId: $creatorName === null ? null : (int)$roster->created_by,
        );
    }

    /**
     * Load the warrant roster entity.
     *
     * @param int|null $rosterId Roster ID.
     * @return \App\Model\Entity\WarrantRoster|null
     */
    private function loadRoster(?int $rosterId): ?WarrantRoster
    {
        if ($rosterId === null) {
            return null;
        }

        try {
            return TableRegistry::getTableLocator()
                ->get('WarrantRosters')
                ->find()
                ->where(['WarrantRosters.id' => $rosterId])
                ->first();
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Get the count of warrants in a roster.
     *
     * @param int|null $rosterId Roster ID.
     * @param string|null $rosterStatus Current roster status.
     * @return int
     */
    private function getWarrantCount(?int $rosterId, ?string $rosterStatus): int
    {
        if ($rosterId === null) {
            return 0;
        }

        try {
            $conditions = ['warrant_roster_id' => $rosterId];
            if ($rosterStatus === WarrantRoster::STATUS_PENDING) {
                $conditions['status'] = Warrant::PENDING_STATUS;
            }

            return TableRegistry::getTableLocator()
                ->get('Warrants')
                ->find()
                ->where($conditions)
                ->count();
        } catch (Throwable $e) {
            return 0;
        }
    }

    /**
     * One field per officer on the roster whose office has reports still missing from their term, so the
     * approver sees them before renewing. Renewal is never blocked by them.
     *
     * @param int $rosterId Roster ID.
     * @param string|null $rosterStatus Current roster status.
     * @return list<array{label: string, value: string}>
     */
    private function missedReports(int $rosterId, ?string $rosterStatus): array
    {
        try {
            $conditions = [
                'Warrants.warrant_roster_id' => $rosterId,
                'Warrants.entity_type' => 'Officers.Officers',
            ];
            if ($rosterStatus === WarrantRoster::STATUS_PENDING) {
                $conditions['Warrants.status'] = Warrant::PENDING_STATUS;
            }
            $officerIds = TableRegistry::getTableLocator()->get('Warrants')->find()
                ->select(['Warrants.entity_id'])
                ->where($conditions)
                ->all()
                ->extract('entity_id')
                ->toList();
            if ($officerIds === []) {
                return [];
            }
            $officers = TableRegistry::getTableLocator()->get('Officers.Officers')->find()
                ->contain([
                    'Members' => fn($q) => $q->select(['id', 'sca_name']),
                    'Offices' => fn($q) => $q->select(['id', 'name']),
                    'Branches' => fn($q) => $q->select(['id', 'name']),
                ])
                ->where(['Officers.id IN' => array_map('intval', $officerIds)])
                ->all();
            $compliance = new Compliance();
            $periods = new ReportPeriods();
            $fields = [];
            foreach ($officers as $officer) {
                if ($officer->start_on === null) {
                    continue;
                }
                $missed = $compliance->missedBetween(
                    (int)$officer->office_id,
                    (int)$officer->branch_id,
                    new DateTime($officer->start_on->format('Y-m-d')),
                );
                if ($missed === []) {
                    continue;
                }
                $names = array_map(
                    fn($obligation) => __(
                        '{0} ({1}), due {2}',
                        $obligation->form->name ?? __('Report'),
                        ReportPeriods::label($obligation->period_start, $obligation->period_end),
                        $periods->localDate($obligation->due_at)->format('j M Y'),
                    ),
                    $missed,
                );
                $fields[] = [
                    'label' => __(
                        'Missed reports: {0}, {1} ({2})',
                        $officer->member->sca_name ?? __('Unknown'),
                        $officer->office->name ?? __('Unknown office'),
                        $officer->branch->name ?? __('Unknown branch'),
                    ),
                    'value' => implode('; ', $names),
                ];
            }

            return $fields;
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Load creator SCA name by member ID.
     *
     * @param string|int|null $memberId Member ID.
     * @return string|null
     */
    private function loadCreatorName(int|string|null $memberId): ?string
    {
        if ($memberId === null) {
            return null;
        }

        try {
            $member = TableRegistry::getTableLocator()
                ->get('Members')
                ->find()
                ->where(['id' => (int)$memberId])
                ->select(['sca_name'])
                ->first();

            if ($member) {
                return $member->sca_name;
            }
        } catch (Throwable $e) {
            // Fallback on DB/table errors
        }

        return null;
    }

    /**
     * Build a URL to the warrant roster view.
     *
     * @param string|int|null $rosterId Roster ID.
     * @return string|null
     */
    private function buildEntityUrl(int|string|null $rosterId): ?string
    {
        if ($rosterId === null) {
            return null;
        }

        try {
            return Router::url([
                'controller' => 'WarrantRosters',
                'action' => 'view',
                $rosterId,
            ]);
        } catch (Throwable $e) {
            return null;
        }
    }
}
