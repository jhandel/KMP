<?php
declare(strict_types=1);

namespace App\Services\Search;

use App\Model\Entity\WarrantRoster;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Query\SelectQuery;

/**
 * Warrant rosters, for members who may use the Warrant Rosters list.
 *
 * Rosters belong to no branch. The list page applies the default branch scope, which only
 * works for a kingdom-wide grant; the roster page itself opens for any grant, so search
 * applies no row scope and leaves the roster page to authorize itself.
 */
final class WarrantRosterSearchProvider extends NamedListSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'warrant-rosters';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Warrant rosters');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'file-certificate';
    }

    /**
     * @inheritDoc
     */
    protected function tableAlias(): string
    {
        return 'WarrantRosters';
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
        return ['plugin' => null, 'controller' => 'WarrantRosters'];
    }

    /**
     * @inheritDoc
     */
    protected function related(SelectQuery $query): SelectQuery
    {
        return $query->select([
            'WarrantRosters.status',
            'WarrantRosters.approval_count',
            'WarrantRosters.approvals_required',
            'WarrantRosters.created',
        ]);
    }

    /**
     * @inheritDoc
     */
    protected function subtitle(EntityInterface $row): ?string
    {
        $status = (string)$row->get('status');
        if ($status === '') {
            return null;
        }
        if ($status !== WarrantRoster::STATUS_PENDING) {
            return __($status);
        }

        return __(
            '{0} · {1} of {2} approvals',
            __($status),
            (int)$row->get('approval_count'),
            (int)$row->get('approvals_required'),
        );
    }
}
