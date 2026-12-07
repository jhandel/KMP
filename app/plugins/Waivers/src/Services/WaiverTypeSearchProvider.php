<?php
declare(strict_types=1);

namespace Waivers\Services;

use App\Services\Search\NamedListSearchProvider;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Query\SelectQuery;

/** Waiver types, for members who may use the Waiver Types list. */
final class WaiverTypeSearchProvider extends NamedListSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'waiver-types';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Waiver types');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'file-text';
    }

    /**
     * @inheritDoc
     */
    public function module(): ?string
    {
        return 'Waivers';
    }

    /**
     * @inheritDoc
     */
    protected function tableAlias(): string
    {
        return 'Waivers.WaiverTypes';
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
        return ['plugin' => 'Waivers', 'controller' => 'WaiverTypes'];
    }

    /**
     * @inheritDoc
     */
    protected function related(SelectQuery $query): SelectQuery
    {
        return $query->select(['WaiverTypes.is_active']);
    }

    /**
     * @inheritDoc
     */
    protected function subtitle(EntityInterface $row): ?string
    {
        return $row->get('is_active') === false ? __('Inactive') : null;
    }
}
