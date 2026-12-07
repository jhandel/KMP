<?php
declare(strict_types=1);

namespace Activities\Services;

use App\Services\Search\NamedListSearchProvider;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Query\SelectQuery;

/** Activities, for members who may use the Activities list. */
final class ActivitySearchProvider extends NamedListSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'activities';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Activities');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'layers-linked';
    }

    /**
     * @inheritDoc
     */
    public function module(): ?string
    {
        return 'Activities';
    }

    /**
     * @inheritDoc
     */
    protected function tableAlias(): string
    {
        return 'Activities.Activities';
    }

    /**
     * @inheritDoc
     */
    protected function fields(): array
    {
        return ['name'];
    }

    /**
     * @inheritDoc
     */
    protected function route(): array
    {
        return ['plugin' => 'Activities', 'controller' => 'Activities'];
    }

    /**
     * @inheritDoc
     */
    protected function related(SelectQuery $query): SelectQuery
    {
        return $query->contain(['ActivityGroups' => ['fields' => ['ActivityGroups.id', 'ActivityGroups.name']]]);
    }

    /**
     * @inheritDoc
     */
    protected function subtitle(EntityInterface $row): ?string
    {
        $name = $row->get('activity_group')?->get('name');

        return $name === null ? null : (string)$name;
    }
}
