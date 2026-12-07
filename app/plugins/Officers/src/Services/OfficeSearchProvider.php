<?php
declare(strict_types=1);

namespace Officers\Services;

use App\Services\Search\NamedListSearchProvider;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Query\SelectQuery;

/** Offices, for members who may use the Offices list. */
final class OfficeSearchProvider extends NamedListSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'offices';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Offices');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'user-cog';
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
        return 'Officers.Offices';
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
        return ['plugin' => 'Officers', 'controller' => 'Offices'];
    }

    /**
     * @inheritDoc
     */
    protected function related(SelectQuery $query): SelectQuery
    {
        return $query->contain(['Departments' => ['fields' => ['Departments.id', 'Departments.name']]]);
    }

    /**
     * @inheritDoc
     */
    protected function subtitle(EntityInterface $row): ?string
    {
        $name = $row->get('department')?->get('name');

        return $name === null ? null : (string)$name;
    }
}
