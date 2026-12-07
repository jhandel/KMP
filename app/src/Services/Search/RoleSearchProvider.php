<?php
declare(strict_types=1);

namespace App\Services\Search;

/** Roles, for members who may use the Roles list. */
final class RoleSearchProvider extends NamedListSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'roles';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Roles');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'user-shield';
    }

    /**
     * @inheritDoc
     */
    protected function tableAlias(): string
    {
        return 'Roles';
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
        return ['plugin' => null, 'controller' => 'Roles'];
    }
}
