<?php
declare(strict_types=1);

namespace Reports\Model\Table;

use App\Model\Table\BaseTable;
use Reports\Model\Entity\SubmissionRemoval;

/**
 * Report data removed under a retention policy or by hand (`reports_submission_removals`).
 *
 * @method \Reports\Model\Entity\SubmissionRemoval get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Reports\Model\Entity\SubmissionRemoval newEmptyEntity()
 */
class SubmissionRemovalsTable extends BaseTable
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('reports_submission_removals');
        $this->setPrimaryKey('id');
        $this->setEntityClass(SubmissionRemoval::class);
        $this->setDisplayField('id');
        $this->addBehavior('Timestamp', ['events' => ['Model.beforeSave' => ['created' => 'new']]]);

        $this->belongsTo('Submissions', [
            'className' => 'Reports.Submissions',
            'foreignKey' => 'submission_id',
            'joinType' => 'INNER',
        ]);
        $this->belongsTo('Actors', [
            'className' => 'Members',
            'foreignKey' => 'actor_member_id',
        ]);
    }
}
