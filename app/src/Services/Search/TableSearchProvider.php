<?php
declare(strict_types=1);

namespace App\Services\Search;

use App\KMP\CaseInsensitiveQuery;
use App\Model\Entity\Member;
use App\Services\MemberSearchService;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use WeakMap;

/**
 * Searches one table the way its list page shows it.
 *
 * The viewer must pass the list page's `index` check, and the list page's `index` scope is
 * applied before any row is returned. A subclass only says which fields match and how a row
 * becomes a result, so it cannot forget the scope.
 *
 * Cost rule: one query per search. `canSearch()` is asked once per viewer and should not query
 * the database, and `toHit()` must not query beyond the record's own `view` check; load what a
 * result shows in `matchQuery()`. A list page with no row scope uses
 * {@see NamedListSearchProvider} or overrides `scope()`, because the default scope filters by
 * `Branches.id` and fails on a table that is not joined to branches.
 */
abstract class TableSearchProvider implements SearchProviderInterface
{
    use LocatorAwareTrait;

    /**
     * @inheritDoc
     */
    public function module(): ?string
    {
        return null;
    }

    /**
     * Availability per viewer, so a policy that queries is asked once per request.
     *
     * @var \WeakMap<\App\Model\Entity\Member, bool>|null
     */
    private ?WeakMap $availability = null;

    /**
     * @inheritDoc
     */
    public function inSuggestions(): bool
    {
        return true;
    }

    /**
     * @inheritDoc
     */
    final public function isAvailableTo(Member $viewer): bool
    {
        $this->availability ??= new WeakMap();

        return $this->availability[$viewer] ??= $this->canSearch($viewer, $this->fetchTable($this->tableAlias()));
    }

    /**
     * @inheritDoc
     */
    final public function search(string $term, Member $viewer, int $limit): array
    {
        $table = $this->fetchTable($this->tableAlias());
        if (!$this->isAvailableTo($viewer)) {
            return [];
        }

        $query = $this->scope($viewer, $this->matchQuery($table, $term, $viewer))->limit($limit);
        $hits = [];
        foreach ($query->all() as $row) {
            $hits[] = $this->toHit($row, $viewer);
        }

        return $hits;
    }

    /** Table alias to search, such as `Members`. */
    abstract protected function tableAlias(): string;

    /**
     * Build the unscoped query: selected fields, match conditions, and order.
     *
     * Match a private field only inside the scope that lets the viewer read it.
     *
     * @param \Cake\ORM\Table $table Table being searched.
     * @param string $term Search text.
     * @param \App\Model\Entity\Member $viewer Member the results are for.
     * @return \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface>
     */
    abstract protected function matchQuery(Table $table, string $term, Member $viewer): SelectQuery;

    /**
     * Turn a row into a result, showing only fields the viewer may read.
     */
    abstract protected function toHit(EntityInterface $row, Member $viewer): SearchHit;

    /**
     * Whether the viewer may use this table's list page at all. Must not query the database.
     */
    protected function canSearch(Member $viewer, Table $table): bool
    {
        return $viewer->checkCan('index', $table);
    }

    /**
     * Limit rows to those the list page would show the viewer.
     *
     * Override only to mirror a list page that deliberately applies a different rule.
     *
     * @param \App\Model\Entity\Member $viewer Member the results are for.
     * @param \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface> $query Unscoped match query.
     * @return \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface>
     */
    protected function scope(Member $viewer, SelectQuery $query): SelectQuery
    {
        return $viewer->applyScope('index', $query);
    }

    /**
     * Condition that every word of the term appears in at least one of the fields.
     *
     * Words may come in any order and match different fields, so "Stargate practice" finds a
     * practice hosted by the Barony of Stargate. Stop words and punctuation are dropped first
     * ({@see \App\Services\Search\SearchWords}).
     *
     * @param string $term Search text.
     * @param list<string> $fields Trusted plain-text field identifiers.
     * @param list<string> $scaNameFields Trusted SCA name field identifiers (thorn and "th" aware).
     * @return array<string, mixed> One condition for `where()`.
     */
    protected function everyWord(string $term, array $fields, array $scaNameFields = []): array
    {
        $everyWord = [];
        foreach (SearchWords::of($term) as $word) {
            $anyField = [];
            foreach ($fields as $field) {
                $anyField[] = $this->contains($field, $word);
            }
            foreach ($scaNameFields as $field) {
                array_push($anyField, ...$this->scaNameContains($field, $word));
            }
            $everyWord[] = ['OR' => $anyField];
        }

        return ['AND' => $everyWord];
    }

    /**
     * Case-insensitive "contains" condition that treats the term as literal text.
     *
     * @return array<string, string|\Cake\Database\ExpressionInterface>
     */
    protected function contains(string $field, string $term): array
    {
        return CaseInsensitiveQuery::contains($field, self::literal($term));
    }

    /**
     * "Contains" conditions for an SCA name field, covering thorn and "th" spellings.
     *
     * @return list<array<string, string|\Cake\Database\ExpressionInterface>>
     */
    protected function scaNameContains(string $field, string $term): array
    {
        $conditions = [];
        foreach (array_unique(array_filter((new MemberSearchService())->buildThornVariants($term))) as $variant) {
            $conditions[] = $this->contains($field, $variant);
        }

        return $conditions;
    }

    /**
     * Order rows whose field starts with the term ahead of other matches.
     *
     * @param \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface> $query Query to order.
     * @param string $field Trusted field identifier.
     * @param string $term Search text.
     * @return \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface>
     */
    protected function prefixFirst(SelectQuery $query, string $field, string $term): SelectQuery
    {
        $rank = $query->expr()->case()
            ->when(CaseInsensitiveQuery::startsWith($field, self::literal($term)))
            ->then(0)
            ->else(1);

        return $query->orderBy([$rank]);
    }

    /** Escape LIKE wildcards so the term matches as typed. */
    protected static function literal(string $term): string
    {
        return addcslashes($term, '\\%_');
    }
}
