<?php
declare(strict_types=1);

namespace Awards\Services;

use App\Services\Search\NamedListSearchProvider;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Query\SelectQuery;

/** Award approval processes, for members who may use the Approval Processes list. */
final class ApprovalProcessSearchProvider extends NamedListSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'award-approval-processes';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Award approval processes');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'route';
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
        return 'Awards.ApprovalProcesses';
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
        return ['plugin' => 'Awards', 'controller' => 'ApprovalProcesses'];
    }

    /**
     * @inheritDoc
     */
    protected function related(SelectQuery $query): SelectQuery
    {
        return $query->select(['ApprovalProcesses.is_active']);
    }

    /**
     * @inheritDoc
     */
    protected function subtitle(EntityInterface $row): ?string
    {
        return $row->get('is_active') === false ? __('Inactive') : null;
    }
}
