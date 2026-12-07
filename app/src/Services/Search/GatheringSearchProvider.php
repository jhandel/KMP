<?php
declare(strict_types=1);

namespace App\Services\Search;

use App\KMP\TimezoneHelper;
use App\Model\Entity\Gathering;
use App\Model\Entity\Member;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;

/**
 * Gatherings, as the Gatherings list shows them.
 *
 * That list authorizes `index` on a gathering and shows every gathering to a signed-in
 * member, so this provider applies the same rule instead of a branch scope. A result links
 * to the management page only for a viewer who may open it, and otherwise to the public
 * event page when the gathering has one.
 */
final class GatheringSearchProvider extends TableSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'gatherings';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Gatherings');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'calendar-event';
    }

    /**
     * @inheritDoc
     */
    protected function tableAlias(): string
    {
        return 'Gatherings';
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
                'Gatherings.id',
                'Gatherings.public_id',
                'Gatherings.name',
                'Gatherings.branch_id',
                'Gatherings.start_date',
                'Gatherings.end_date',
                'Gatherings.timezone',
                'Gatherings.location',
                'Gatherings.public_page_enabled',
                'Gatherings.cancelled_at',
            ])
            ->contain(['Branches' => ['fields' => ['Branches.id', 'Branches.name']]])
            ->where([
                'OR' => [
                    $this->contains('Gatherings.name', $term),
                    $this->contains('Gatherings.location', $term),
                ],
            ]);

        return $this->prefixFirst($query, 'Gatherings.name', $term)
            ->orderBy(['Gatherings.start_date' => 'DESC', 'Gatherings.id' => 'DESC']);
    }

    /**
     * @inheritDoc
     */
    protected function toHit(EntityInterface $row, Member $viewer): SearchHit
    {
        assert($row instanceof Gathering);
        $start = TimezoneHelper::formatDate(TimezoneHelper::toUserTimezone($row->start_date, $viewer, null, $row));
        $details = array_filter([
            $row->cancelled_at !== null ? __('Cancelled') : null,
            $start,
            $row->branch?->name,
        ]);

        $url = null;
        if ($viewer->checkCan('view', $row)) {
            $url = ['controller' => 'Gatherings', 'action' => 'view', $row->public_id, 'plugin' => null];
        } elseif ($row->public_page_enabled) {
            $url = ['controller' => 'Gatherings', 'action' => 'publicLanding', $row->public_id, 'plugin' => null];
        }

        return new SearchHit((string)$row->name, $details === [] ? null : implode(' · ', $details), $url);
    }
}
