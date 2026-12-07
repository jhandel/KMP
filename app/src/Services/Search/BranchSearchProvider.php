<?php
declare(strict_types=1);

namespace App\Services\Search;

use App\Model\Entity\Branch;
use App\Model\Entity\Member;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;

/** Branches, which every signed-in member may list and open. */
final class BranchSearchProvider extends TableSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'branches';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Branches');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'sitemap';
    }

    /**
     * @inheritDoc
     */
    protected function tableAlias(): string
    {
        return 'Branches';
    }

    /**
     * @inheritDoc
     */
    protected function matchQuery(Table $table, string $term, Member $viewer): SelectQuery
    {
        $query = $table->find()
            ->select(['Branches.id', 'Branches.public_id', 'Branches.name', 'Branches.type', 'Branches.location'])
            ->where([
                'OR' => [
                    $this->contains('Branches.name', $term),
                    $this->contains('Branches.location', $term),
                ],
            ]);

        return $this->prefixFirst($query, 'Branches.name', $term)
            ->orderBy(['Branches.name' => 'ASC', 'Branches.id' => 'ASC']);
    }

    /**
     * @inheritDoc
     */
    protected function toHit(EntityInterface $row, Member $viewer): SearchHit
    {
        assert($row instanceof Branch);
        $details = array_filter([$row->type, $row->location]);

        return new SearchHit(
            (string)$row->name,
            $details === [] ? null : implode(' · ', $details),
            $viewer->checkCan('view', $row)
                ? ['controller' => 'Branches', 'action' => 'view', $row->public_id, 'plugin' => null]
                : null,
        );
    }
}
