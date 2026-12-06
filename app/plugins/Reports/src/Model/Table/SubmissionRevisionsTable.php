<?php
declare(strict_types=1);

namespace Reports\Model\Table;

use App\Model\Table\BaseTable;
use Reports\Model\Entity\SubmissionRevision;

/**
 * History of a submission: each submit, return, resubmit, correction and review (`reports_submission_revisions`).
 *
 * @method \Reports\Model\Entity\SubmissionRevision get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Reports\Model\Entity\SubmissionRevision newEmptyEntity()
 */
class SubmissionRevisionsTable extends BaseTable
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('reports_submission_revisions');
        $this->setPrimaryKey('id');
        $this->setEntityClass(SubmissionRevision::class);

        $this->addBehavior('Timestamp', ['events' => ['Model.beforeSave' => ['created' => 'new']]]);

        $this->setDisplayField('id');

        $this->belongsTo('Submissions', [
            'className' => 'Reports.Submissions',
            'foreignKey' => 'submission_id',
            'joinType' => 'INNER',
        ]);
        $this->belongsTo('Actors', [
            'className' => 'Members',
            'foreignKey' => 'actor_member_id',
            'propertyName' => 'actor',
        ]);

        $this->setJsonColumnTypesIfPresent(['answers']);
    }
}
