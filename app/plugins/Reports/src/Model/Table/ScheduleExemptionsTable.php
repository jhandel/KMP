<?php
declare(strict_types=1);

namespace Reports\Model\Table;

use App\Model\Table\BaseTable;
use Cake\I18n\Date;
use Cake\ORM\RulesChecker;
use Cake\Validation\Validator;
use Reports\Model\Entity\ScheduleExemption;

/**
 * Branches excused from a schedule (`reports_schedule_exemptions`).
 *
 * @method \Reports\Model\Entity\ScheduleExemption get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Reports\Model\Entity\ScheduleExemption newEmptyEntity()
 */
class ScheduleExemptionsTable extends BaseTable
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('reports_schedule_exemptions');
        $this->setPrimaryKey('id');
        $this->setEntityClass(ScheduleExemption::class);

        $this->addBehavior('Timestamp');
        $this->addBehavior('Muffin/Footprint.Footprint');

        $this->setDisplayField('id');

        $this->belongsTo('Schedules', [
            'className' => 'Reports.Schedules',
            'foreignKey' => 'schedule_id',
            'joinType' => 'INNER',
        ]);
        $this->belongsTo('Branches', [
            'className' => 'Branches',
            'foreignKey' => 'branch_id',
            'joinType' => 'INNER',
        ]);
    }

    /**
     * @inheritDoc
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->integer('branch_id')
            ->requirePresence('branch_id', 'create')
            ->notEmptyString('branch_id', __('Choose a branch.'))
            ->scalar('reason')
            ->maxLength('reason', 2000)
            ->requirePresence('reason', 'create')
            ->notEmptyString('reason', __('Say why this branch doesn\'t file the report.'))
            ->date('until', ['ymd'], __('Enter a date.'))
            ->allowEmptyDate('until');

        return $validator;
    }

    /**
     * @inheritDoc
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add($rules->existsIn(['schedule_id'], 'Schedules'), ['errorField' => 'schedule_id']);
        $rules->add($rules->existsIn(['branch_id'], 'Branches'), ['errorField' => 'branch_id']);

        return $rules;
    }

    /**
     * Branch ids exempt from each schedule on a kingdom-local date.
     *
     * @param list<int> $scheduleIds Schedules to look up.
     * @return array<int, array<int, true>> Schedule id => branch id => true.
     */
    public function exemptBranches(array $scheduleIds, Date $day): array
    {
        if ($scheduleIds === []) {
            return [];
        }
        $rows = $this->find()
            ->select(['schedule_id', 'branch_id'])
            ->where([
                'schedule_id IN' => $scheduleIds,
                'OR' => ['until IS' => null, 'until >=' => $day],
            ])
            ->enableHydration(false)
            ->all();
        $exempt = [];
        foreach ($rows as $row) {
            $exempt[(int)$row['schedule_id']][(int)$row['branch_id']] = true;
        }

        return $exempt;
    }
}
