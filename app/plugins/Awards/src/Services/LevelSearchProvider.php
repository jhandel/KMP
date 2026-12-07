<?php
declare(strict_types=1);

namespace Awards\Services;

use App\Services\Search\NamedListSearchProvider;

/** Award levels, for members who may use the Award Levels list. */
final class LevelSearchProvider extends NamedListSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'award-levels';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Award levels');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'ladder';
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
        return 'Awards.Levels';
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
        return ['plugin' => 'Awards', 'controller' => 'Levels'];
    }
}
