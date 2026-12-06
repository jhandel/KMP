<?php
declare(strict_types=1);

namespace Reports\Model\Table;

use App\Model\Table\BaseTable;
use Cake\ORM\RulesChecker;
use Cake\Validation\Validator;
use Reports\Model\Entity\Schedule;

/**
 * When a report form is due for an office (`reports_schedules`). Applies at every branch where the office is expected.
 *
 * @method \Reports\Model\Entity\Schedule get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Reports\Model\Entity\Schedule newEmptyEntity()
 */
class SchedulesTable extends BaseTable
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('reports_schedules');
        $this->setPrimaryKey('id');
        $this->setEntityClass(Schedule::class);

        $this->addBehavior('Timestamp');
        $this->addBehavior('Muffin/Footprint.Footprint');

        $this->setDisplayField('id');

        $this->belongsTo('Forms', [
            'className' => 'Reports.Forms',
            'foreignKey' => 'form_id',
            'joinType' => 'INNER',
        ]);
        $this->belongsTo('Offices', [
            'className' => 'Officers.Offices',
            'foreignKey' => 'office_id',
            'joinType' => 'INNER',
        ]);
        $this->hasMany('Obligations', [
            'className' => 'Reports.Obligations',
            'foreignKey' => 'schedule_id',
        ]);
        $this->hasMany('Exemptions', [
            'className' => 'Reports.ScheduleExemptions',
            'foreignKey' => 'schedule_id',
            'dependent' => true,
        ]);

        $this->setJsonColumnTypesIfPresent(['reminder_days', 'stand_in_config', 'extra_recipients']);
    }

    /**
     * @inheritDoc
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->integer('office_id')
            ->requirePresence('office_id', 'create')
            ->notEmptyString('office_id', __('Choose an office.'))
            ->inList('cadence', array_keys(Schedule::CADENCES), __('Choose how often the report is due.'))
            ->integer('period_anchor_month')
            ->range('period_anchor_month', [1, 12], __('Choose a month.'))
            ->integer('due_offset_days')
            ->range('due_offset_days', [0, 90], __('Due date must be 0 to 90 days after the period ends.'))
            ->integer('todo_lead_days')
            ->range('todo_lead_days', [0, 120], __('The report can open 0 to 120 days before it is due.'))
            ->boolean('allow_deputies')
            ->inList(
                'stand_in_policy',
                array_keys(Schedule::STAND_IN_POLICIES),
                __('Choose who else may file when the office can\'t.'),
            )
            ->integer('vacancy_grace_months')
            ->range('vacancy_grace_months', [0, 60], __('Use 0 to 60 months.'))
            ->inList(
                'upline_notice',
                array_keys(Schedule::UPLINE_NOTICES),
                __('Choose how higher offices hear about it.'),
            )
            ->date('starts_on', ['ymd'], __('Enter a date.'))
            ->allowEmptyDate('starts_on')
            ->date('ends_on', ['ymd'], __('Enter a date.'))
            ->allowEmptyDate('ends_on')
            ->add('ends_on', 'afterStart', [
                'rule' => fn($value, $context) => empty($value) || empty($context['data']['starts_on'])
                    || (string)$value >= (string)$context['data']['starts_on'],
                'message' => __('The end date must be on or after the start date.'),
            ])
            ->allowEmptyArray('reminder_days')
            ->add('reminder_days', 'days', [
                'rule' => function ($value): bool {
                    if ($value === null) {
                        return true;
                    }
                    if (!is_array($value) || !array_is_list($value) || count($value) > 10) {
                        return false;
                    }
                    foreach ($value as $day) {
                        if (!is_int($day) || $day < -60 || $day > 120) {
                            return false;
                        }
                    }

                    return true;
                },
                'message' => __('List up to 10 whole numbers of days from -60 to 120, separated by commas.'),
            ])
            ->boolean('active');

        return $validator;
    }

    /**
     * @inheritDoc
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add($rules->existsIn(['form_id'], 'Forms'), ['errorField' => 'form_id']);
        $rules->add($rules->existsIn(['office_id'], 'Offices'), ['errorField' => 'office_id']);
        $rules->add(
            $rules->isUnique(['form_id', 'office_id'], __('This form already has a schedule for that office.')),
            ['errorField' => 'office_id'],
        );

        return $rules;
    }
}
