<?php
declare(strict_types=1);

namespace Activities\Services;

use App\Services\Search\NamedListSearchProvider;

/** Activity groups, for members who may use the Activity Groups list. */
final class ActivityGroupSearchProvider extends NamedListSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'activity-groups';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Activity groups');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'archive';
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
        return 'Activities.ActivityGroups';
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
        return ['plugin' => 'Activities', 'controller' => 'ActivityGroups'];
    }
}
