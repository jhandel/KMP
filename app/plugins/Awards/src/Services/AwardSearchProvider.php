<?php
declare(strict_types=1);

namespace Awards\Services;

use App\Services\Search\NamedListSearchProvider;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Query\SelectQuery;

/**
 * Awards, for members who may use the Awards list.
 *
 * The list applies no row scope (the table policy's branch and level scope is not used
 * there), so neither does search.
 */
final class AwardSearchProvider extends NamedListSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'awards';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Awards');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'trophy';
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
        return 'Awards.Awards';
    }

    /**
     * @inheritDoc
     */
    protected function fields(): array
    {
        return ['name', 'abbreviation'];
    }

    /**
     * @inheritDoc
     */
    protected function route(): array
    {
        return ['plugin' => 'Awards', 'controller' => 'Awards'];
    }

    /**
     * @inheritDoc
     */
    protected function related(SelectQuery $query): SelectQuery
    {
        return $query
            ->select(['Awards.is_active'])
            ->contain([
                'Levels' => ['fields' => ['Levels.id', 'Levels.name']],
                'Domains' => ['fields' => ['Domains.id', 'Domains.name']],
                'Branches' => ['fields' => ['Branches.id', 'Branches.name']],
            ]);
    }

    /**
     * @inheritDoc
     */
    protected function subtitle(EntityInterface $row): ?string
    {
        $details = array_filter([
            $row->get('abbreviation'),
            $row->get('level')?->get('name'),
            $row->get('domain')?->get('name'),
            $row->get('branch')?->get('name'),
            $row->get('is_active') === false ? __('Inactive') : null,
        ]);

        return $details === [] ? null : implode(' · ', $details);
    }
}
