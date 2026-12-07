<?php
declare(strict_types=1);

namespace Awards\Services;

use App\Model\Entity\Member;
use App\Services\Search\SearchHit;
use App\Services\Search\TableSearchProvider;
use Awards\Model\Entity\Bestowal;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use Cake\Utility\Inflector;

/**
 * Bestowals, as the Bestowals list shows them.
 *
 * The viewer must pass `index` on a bestowal and the list's `index` scope decides which
 * bestowals remain. Only the recipient's SCA name is matched; notes and the crown and herald
 * fields are never searched or shown.
 */
final class BestowalSearchProvider extends TableSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'bestowals';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Bestowals');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'award';
    }

    /**
     * @inheritDoc
     */
    public function module(): ?string
    {
        return 'Awards';
    }

    /**
     * @inheritDoc
     */
    protected function tableAlias(): string
    {
        return 'Awards.Bestowals';
    }

    /**
     * @inheritDoc
     */
    protected function canSearch(Member $viewer, Table $table): bool
    {
        return $viewer->checkCan('index', $table->newEmptyEntity());
    }

    /**
     * @inheritDoc
     */
    protected function matchQuery(Table $table, string $term, Member $viewer): SelectQuery
    {
        $query = $table->find()
            ->select([
                'Bestowals.id',
                'Bestowals.member_sca_name',
                'Bestowals.award_id',
                'Bestowals.lifecycle_status',
                'Bestowals.created',
            ])
            ->contain(['Awards' => ['fields' => ['Awards.id', 'Awards.name', 'Awards.branch_id']]])
            ->where(['OR' => $this->scaNameContains('Bestowals.member_sca_name', $term)]);

        return $this->prefixFirst($query, 'Bestowals.member_sca_name', $term)
            ->orderBy(['Bestowals.created' => 'DESC', 'Bestowals.id' => 'DESC']);
    }

    /**
     * @inheritDoc
     */
    protected function toHit(EntityInterface $row, Member $viewer): SearchHit
    {
        assert($row instanceof Bestowal);
        $details = array_filter([
            $row->award?->name,
            $row->lifecycle_status ? Inflector::humanize((string)$row->lifecycle_status) : null,
        ]);

        return new SearchHit(
            (string)$row->member_sca_name,
            $details === [] ? null : implode(' · ', $details),
            $viewer->checkCan('view', $row)
                ? ['plugin' => 'Awards', 'controller' => 'Bestowals', 'action' => 'view', $row->id]
                : null,
        );
    }
}
