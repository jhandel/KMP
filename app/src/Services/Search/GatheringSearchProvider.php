<?php
declare(strict_types=1);

namespace App\Services\Search;

use App\KMP\TimezoneHelper;
use App\Model\Entity\Gathering;
use App\Model\Entity\Member;
use Cake\Datasource\EntityInterface;
use Cake\I18n\DateTime;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;

/**
 * Gatherings, as the Gatherings list shows them, split into upcoming and past.
 *
 * That list authorizes `index` on a gathering and shows every gathering to a signed-in
 * member, so this provider applies the same rule instead of a branch scope. A result links
 * to the management page only for a viewer who may open it, and otherwise to the public
 * event page when the gathering has one.
 *
 * Members searching for a gathering usually want the next one, so the default instance finds
 * gatherings not yet over, ordered by `soonestFirst()`, and appears in the search box. The
 * `past: true` instance finds the rest, most recent first, under its own heading on the full
 * results page only.
 */
final class GatheringSearchProvider extends TableSearchProvider
{
    /**
     * @param bool $past Find gatherings that are over instead of upcoming ones.
     */
    public function __construct(private readonly bool $past = false)
    {
    }

    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return $this->past ? 'past-gatherings' : 'gatherings';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return $this->past ? __('Past gatherings') : __('Upcoming gatherings');
    }

    /**
     * Past gatherings are left to the full results page.
     */
    public function inSuggestions(): bool
    {
        return !$this->past;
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
                // The host branch counts, so "Stargate practice" finds Stargate's practices.
                $this->everyWord($term, ['Gatherings.name', 'Gatherings.location', 'Branches.name']),
            ]);

        $now = DateTime::now();
        if ($this->past) {
            return $query->where(['Gatherings.end_date <' => $now])
                ->orderBy(['Gatherings.start_date' => 'DESC', 'Gatherings.id' => 'DESC']);
        }

        return $this->soonestFirst($query->where(['Gatherings.end_date >=' => $now]));
    }

    /**
     * Order upcoming gatherings so the next one that matches comes first.
     *
     * Soonest first, so a gathering under way leads. Only the next occurrence of a repeating
     * gathering (same name and branch, such as a weekly practice) is placed there; its later
     * occurrences follow every other upcoming gathering, so one series cannot fill the
     * suggestions. A cancelled gathering sorts after the live ones.
     *
     * @param \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface> $query Upcoming matches.
     * @return \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface>
     */
    private function soonestFirst(SelectQuery $query): SelectQuery
    {
        $occurrence = $query->func()->rowNumber()
            ->partition([
                'Gatherings.name',
                'Gatherings.branch_id',
                $query->expr()->isNull('Gatherings.cancelled_at'),
            ])
            ->orderBy(['Gatherings.start_date' => 'ASC', 'Gatherings.id' => 'ASC']);
        // 0 next live occurrence, 1 next cancelled one, 2 a later repeat.
        $rank = $query->expr()->case()
            ->when($query->expr()->gt($occurrence, 1, 'integer'))
            ->then(2)
            ->when(['Gatherings.cancelled_at IS' => null])
            ->then(0)
            ->else(1);

        return $query->orderBy([$rank])
            ->orderBy(['Gatherings.start_date' => 'ASC', 'Gatherings.id' => 'ASC']);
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
