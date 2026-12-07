<?php
declare(strict_types=1);

namespace Reports\Model\Table;

use App\Model\Table\BaseTable;
use Reports\Model\Entity\Obligation;

/**
 * Expected reports (`reports_obligations`): one per schedule, branch and period, owned by an office at a branch.
 *
 * @method \Reports\Model\Entity\Obligation get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Reports\Model\Entity\Obligation newEmptyEntity()
 */
class ObligationsTable extends BaseTable
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('reports_obligations');
        $this->setPrimaryKey('id');
        $this->setEntityClass(Obligation::class);

        $this->addBehavior('Timestamp');
        $this->addBehavior('Muffin/Footprint.Footprint');

        $this->setDisplayField('id');

        $this->belongsTo('Forms', [
            'className' => 'Reports.Forms',
            'foreignKey' => 'form_id',
            'joinType' => 'INNER',
        ]);
        $this->belongsTo('Schedules', [
            'className' => 'Reports.Schedules',
            'foreignKey' => 'schedule_id',
        ]);
        $this->belongsTo('Offices', [
            'className' => 'Officers.Offices',
            'foreignKey' => 'office_id',
            'joinType' => 'INNER',
        ]);
        $this->belongsTo('Branches', [
            'className' => 'Branches',
            'foreignKey' => 'branch_id',
            'joinType' => 'INNER',
        ]);
        $this->belongsTo('Submissions', [
            'className' => 'Reports.Submissions',
            'foreignKey' => 'submission_id',
        ]);
        $this->belongsTo('Triggers', [
            'className' => 'Reports.Triggers',
            'foreignKey' => 'trigger_id',
        ]);
        $this->belongsTo('Gatherings', [
            'className' => 'Gatherings',
            'foreignKey' => 'gathering_id',
        ]);
        $this->belongsTo('AnchorBranches', [
            'className' => 'Branches',
            'foreignKey' => 'anchor_branch_id',
        ]);

        $this->setJsonColumnTypesIfPresent(['reminders_sent']);
    }

    /**
     * Read an expected report again and hold its row until the transaction ends, so filing, excusing and
     * gathering changes take turns. Call inside a transaction, before locking its report.
     */
    public function lock(int $id): ?Obligation
    {
        /** @var \Reports\Model\Entity\Obligation|null $obligation */
        $obligation = $this->find()->where(['Obligations.id' => $id])->epilog('FOR UPDATE')->first();

        return $obligation;
    }
}
