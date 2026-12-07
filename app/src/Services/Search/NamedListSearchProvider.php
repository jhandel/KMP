<?php
declare(strict_types=1);

namespace App\Services\Search;

use App\Model\Entity\Member;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;

/**
 * Searches a setup list (roles, offices, award levels...) by name.
 *
 * These list pages check `index` on the table and show every row to a viewer who passes,
 * with no branch scope, so `scope()` returns the query unchanged. A result links to the
 * record's `view` page only when the viewer may open that record.
 */
abstract class NamedListSearchProvider extends TableSearchProvider
{
    /**
     * Fields to match, the title field first. Use names and short identifiers, not long
     * free text such as descriptions.
     *
     * @return non-empty-list<string>
     */
    abstract protected function fields(): array;

    /**
     * Plugin and controller of the record's view page.
     *
     * @return array{plugin: string|null, controller: string}
     */
    abstract protected function route(): array;

    /**
     * Load associations the subtitle needs. Select only the fields shown.
     *
     * @param \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface> $query Match query.
     * @return \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface>
     */
    protected function related(SelectQuery $query): SelectQuery
    {
        return $query;
    }

    /**
     * Second line of the result, or null for none.
     */
    protected function subtitle(EntityInterface $row): ?string
    {
        return null;
    }

    /**
     * Whether the viewer may open the record's view page. Must not query the database.
     */
    protected function mayOpen(Member $viewer, EntityInterface $row): bool
    {
        return $viewer->checkCan('view', $row);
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
        $alias = $table->getAlias();
        $select = [$alias . '.id'];
        $conditions = [];
        foreach ($this->fields() as $field) {
            $select[] = $alias . '.' . $field;
            $conditions[] = $this->contains($alias . '.' . $field, $term);
        }
        if ($table->hasField('branch_id')) {
            // The view policy decides by branch for these records.
            $select[] = $alias . '.branch_id';
        }

        $query = $this->related($table->find()->select($select))->where(['OR' => $conditions]);
        if ($table->hasField('deleted') && !$table->hasBehavior('Trash')) {
            $query->where([$alias . '.deleted IS' => null]);
        }
        $title = $alias . '.' . $this->fields()[0];

        return $this->prefixFirst($query, $title, $term)->orderBy([$title => 'ASC', $alias . '.id' => 'ASC']);
    }

    /**
     * @inheritDoc
     */
    final protected function toHit(EntityInterface $row, Member $viewer): SearchHit
    {
        $title = '';
        foreach ($this->fields() as $field) {
            $title = trim((string)$row->get($field));
            if ($title !== '') {
                break;
            }
        }

        return new SearchHit(
            $title,
            $this->subtitle($row),
            $this->mayOpen($viewer, $row) ? $this->route() + ['action' => 'view', $row->get('id')] : null,
        );
    }
}
