<?php
declare(strict_types=1);

namespace App\Services\Search;

/** Permissions, for members who may use the Permissions list. */
final class PermissionSearchProvider extends NamedListSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'permissions';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Permissions');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'key';
    }

    /**
     * @inheritDoc
     */
    protected function tableAlias(): string
    {
        return 'Permissions';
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
        return ['plugin' => null, 'controller' => 'Permissions'];
    }
}
