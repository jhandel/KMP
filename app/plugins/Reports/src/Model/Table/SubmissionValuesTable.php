<?php
declare(strict_types=1);

namespace Reports\Model\Table;

use App\Model\Table\BaseTable;
use Reports\Model\Entity\SubmissionValue;

/**
 * Statuses, dates and counts a data block computed, saved as they were at submission (`reports_submission_values`).
 *
 * @method \Reports\Model\Entity\SubmissionValue get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Reports\Model\Entity\SubmissionValue newEmptyEntity()
 */
class SubmissionValuesTable extends BaseTable
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('reports_submission_values');
        $this->setPrimaryKey('id');
        $this->setEntityClass(SubmissionValue::class);

        $this->setDisplayField('id');

        $this->belongsTo('Submissions', [
            'className' => 'Reports.Submissions',
            'foreignKey' => 'submission_id',
            'joinType' => 'INNER',
        ]);

        $this->setJsonColumnTypesIfPresent(['value']);
    }
}
