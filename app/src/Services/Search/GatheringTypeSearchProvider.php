<?php
declare(strict_types=1);

namespace App\Services\Search;

/** Gathering types, for members who may use the Gathering Types list. */
final class GatheringTypeSearchProvider extends NamedListSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'gathering-types';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Gathering types');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'calendar-week';
    }

    /**
     * @inheritDoc
     */
    protected function tableAlias(): string
    {
        return 'GatheringTypes';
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
        return ['plugin' => null, 'controller' => 'GatheringTypes'];
    }
}
