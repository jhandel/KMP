<?php
declare(strict_types=1);

namespace App\Services\Search;

use Cake\Datasource\EntityInterface;

/** Gathering activities, for members who may use the Gathering Activities list. */
final class GatheringActivitySearchProvider extends NamedListSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'gathering-activities';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Gathering activities');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'map-pin';
    }

    /**
     * @inheritDoc
     */
    protected function tableAlias(): string
    {
        return 'GatheringActivities';
    }

    /**
     * @inheritDoc
     */
    protected function fields(): array
    {
        return ['name', 'activity_type'];
    }

    /**
     * @inheritDoc
     */
    protected function route(): array
    {
        return ['plugin' => null, 'controller' => 'GatheringActivities'];
    }

    /**
     * @inheritDoc
     */
    protected function subtitle(EntityInterface $row): ?string
    {
        $value = trim((string)$row->get('activity_type'));

        return $value === '' ? null : $value;
    }
}
