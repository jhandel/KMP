<?php
declare(strict_types=1);

namespace Officers\Services;

use App\Services\Search\NamedListSearchProvider;

/** Officer departments, for members who may use the Departments list. */
final class DepartmentSearchProvider extends NamedListSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'departments';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Departments');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'building';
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
        return 'Officers.Departments';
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
        return ['plugin' => 'Officers', 'controller' => 'Departments'];
    }
}
