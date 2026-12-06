<?php
declare(strict_types=1);

namespace Reports\Model\Table;

use App\Model\Table\BaseTable;
use Reports\Model\Entity\SubmissionReference;

/**
 * Records a data block or record picker included in a submission, by entity type and id (`reports_submission_references`).
 *
 * @method \Reports\Model\Entity\SubmissionReference get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Reports\Model\Entity\SubmissionReference newEmptyEntity()
 */
class SubmissionReferencesTable extends BaseTable
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('reports_submission_references');
        $this->setPrimaryKey('id');
        $this->setEntityClass(SubmissionReference::class);

        $this->setDisplayField('id');

        $this->belongsTo('Submissions', [
            'className' => 'Reports.Submissions',
            'foreignKey' => 'submission_id',
            'joinType' => 'INNER',
        ]);
    }
}
