<?php
declare(strict_types=1);

namespace Reports\Model\Table;

use App\Model\Table\BaseTable;
use Reports\Model\Entity\ViewLogEntry;

/**
 * Reads of a submission that showed sensitive answers (`reports_view_log`).
 *
 * @method \Reports\Model\Entity\ViewLogEntry get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Reports\Model\Entity\ViewLogEntry newEmptyEntity()
 */
class ViewLogTable extends BaseTable
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('reports_view_log');
        $this->setPrimaryKey('id');
        $this->setEntityClass(ViewLogEntry::class);

        $this->setDisplayField('id');

        $this->belongsTo('Submissions', [
            'className' => 'Reports.Submissions',
            'foreignKey' => 'submission_id',
            'joinType' => 'INNER',
        ]);
        $this->belongsTo('Members', [
            'className' => 'Members',
            'foreignKey' => 'member_id',
        ]);
    }
}
