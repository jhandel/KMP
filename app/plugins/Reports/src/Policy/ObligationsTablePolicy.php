<?php
declare(strict_types=1);

namespace Reports\Policy;

use App\KMP\KmpIdentityInterface;
use App\Model\Entity\BaseEntity;
use App\Policy\BasePolicy;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use Reports\Services\OversightScope;

/**
 * The compliance view: expected reports of the offices a member oversees, the same offices whose submitted
 * reports they can read.
 */
class ObligationsTablePolicy extends BasePolicy
{
    /**
     * @param \Cake\ORM\Query\SelectQuery $query Obligations query.
     */
    public function scopeIndex(KmpIdentityInterface $user, $query): SelectQuery
    {
        $visible = (new OversightScope())->conditions($user, 'Obligations');
        if ($visible === null) {
            return $query;
        }
        if ($visible === []) {
            return $query->where(['1 = 0']);
        }

        return $query->where(['OR' => $visible]);
    }

    /**
     * Compliance CSV: the grid's rows, which the scope already limits.
     *
     * @param \Cake\ORM\Table|\App\Model\Entity\BaseEntity $entity Obligations table.
     */
    public function canExport(KmpIdentityInterface $user, BaseEntity|Table $entity, ...$optionalArgs): bool
    {
        return (new OversightScope())->oversees($user);
    }

    /**
     * @param \Cake\ORM\Query\SelectQuery $query Obligations query.
     */
    public function scopeGridData(KmpIdentityInterface $user, $query): SelectQuery
    {
        return $this->scopeIndex($user, $query);
    }
}
