<?php
declare(strict_types=1);

namespace Officers\Services;

use App\Model\Entity\ActiveWindowBaseEntity;
use App\Model\Entity\Member;
use App\Services\Search\SearchHit;
use App\Services\Search\TableSearchProvider;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use Officers\Model\Entity\Officer;

/**
 * Current officers, as each branch's Officers tab shows them.
 *
 * That tab is open to every signed-in member (`OfficerPolicy::canBranchOfficers`) and has
 * no row scope, so this provider uses the same rule. It matches the office, branch, and
 * holder's SCA name; the office contact address and revocation reasons are never searched
 * or shown. A result links to the branch's Officers tab.
 */
final class OfficerSearchProvider extends TableSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'officers';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Officers');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'id-badge';
    }

    /**
     * @inheritDoc
     */
    public function module(): ?string
    {
        return 'Officers';
    }

    /**
     * @inheritDoc
     */
    protected function tableAlias(): string
    {
        return 'Officers.Officers';
    }

    /**
     * @inheritDoc
     */
    protected function canSearch(Member $viewer, Table $table): bool
    {
        return $viewer->checkCan('BranchOfficers', $table->newEmptyEntity());
    }

    /**
     * @inheritDoc
     */
    protected function scope(Member $viewer, SelectQuery $query): SelectQuery
    {
        return $query;
    }

    /**
     * @inheritDoc
     */
    protected function matchQuery(Table $table, string $term, Member $viewer): SelectQuery
    {
        $query = $table->find()
            ->select([
                'Officers.id',
                'Officers.branch_id',
                'Officers.office_id',
                'Officers.member_id',
                'Officers.deputy_description',
                'Officers.is_emergency_replacement',
            ])
            ->contain([
                'Offices' => ['fields' => ['Offices.id', 'Offices.name']],
                'Branches' => ['fields' => ['Branches.id', 'Branches.public_id', 'Branches.name']],
                'Members' => ['fields' => ['Members.id', 'Members.sca_name']],
            ])
            ->where([
                'Officers.status' => ActiveWindowBaseEntity::CURRENT_STATUS,
                'OR' => [
                    $this->contains('Offices.name', $term),
                    $this->contains('Branches.name', $term),
                    $this->contains('Officers.deputy_description', $term),
                    ...$this->scaNameContains('Members.sca_name', $term),
                ],
            ]);

        return $this->prefixFirst($query, 'Offices.name', $term)
            ->orderBy(['Branches.name' => 'ASC', 'Offices.name' => 'ASC', 'Officers.id' => 'ASC']);
    }

    /**
     * @inheritDoc
     */
    protected function toHit(EntityInterface $row, Member $viewer): SearchHit
    {
        assert($row instanceof Officer);
        $office = Officer::labelOfficeName((string)$row->office?->name, $row->is_emergency_replacement);
        $title = implode(' — ', array_filter([$office, $row->branch?->name]));
        $details = array_filter([$row->member?->sca_name, $row->deputy_description]);

        $url = null;
        if ($row->branch !== null && $viewer->checkCan('view', $row->branch)) {
            $url = [
                'controller' => 'Branches',
                'action' => 'view',
                $row->branch->public_id,
                'plugin' => null,
                '?' => ['tab' => 'branch-officers'],
            ];
        }

        return new SearchHit($title, $details === [] ? null : implode(' · ', $details), $url);
    }
}
