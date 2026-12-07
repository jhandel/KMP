<?php
declare(strict_types=1);

namespace Reports\Model\Table;

use App\Model\Entity\GatheringActivity;
use App\Model\Table\BaseTable;
use Cake\ORM\RulesChecker;
use Cake\Validation\Validator;
use Reports\Model\Entity\Trigger;

/**
 * Reports expected after gatherings with chosen activities (`reports_triggers`).
 *
 * @method \Reports\Model\Entity\Trigger get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Reports\Model\Entity\Trigger newEmptyEntity()
 * @method \Reports\Model\Entity\Trigger newEntity(array $data, array $options = [])
 */
class TriggersTable extends BaseTable
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('reports_triggers');
        $this->setPrimaryKey('id');
        $this->setEntityClass(Trigger::class);
        $this->setDisplayField('id');

        $this->addBehavior('Timestamp');
        $this->addBehavior('Muffin/Footprint.Footprint');

        $this->belongsTo('Forms', [
            'className' => 'Reports.Forms',
            'foreignKey' => 'form_id',
            'joinType' => 'INNER',
        ]);
        $this->hasMany('Obligations', [
            'className' => 'Reports.Obligations',
            'foreignKey' => 'trigger_id',
        ]);

        $this->setJsonColumnTypesIfPresent(['config']);
    }

    /**
     * @inheritDoc
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->inList(
                'granularity',
                array_keys(Trigger::GRANULARITIES),
                __('Choose how many reports each gathering needs.'),
            )
            ->integer('due_offset_days')
            ->range('due_offset_days', [0, 90], __('The report must be due 0 to 90 days after the gathering ends.'))
            ->boolean('active')
            ->add('config', 'activities', [
                'rule' => function ($value): bool {
                    $probe = new Trigger(['config' => (array)$value], ['guard' => false]);

                    return $probe->activityIds() !== [] || $probe->activityTypes() !== [];
                },
                'message' => __('Choose at least one activity or activity type.'),
            ])
            ->add('config', 'types', [
                'rule' => function ($value): bool {
                    $probe = new Trigger(['config' => (array)$value], ['guard' => false]);

                    return array_diff($probe->activityTypes(), GatheringActivity::ACTIVITY_TYPES) === [];
                },
                'message' => __('Choose listed activity types.'),
            ])
            ->add('config', 'offices', [
                'rule' => function ($value, array $context): bool {
                    $probe = new Trigger(['config' => (array)$value], ['guard' => false]);
                    if ($probe->defaultOfficeIds() !== []) {
                        return true;
                    }
                    if (($context['data']['granularity'] ?? null) === Trigger::GATHERING) {
                        return false;
                    }
                    if ($probe->activityTypes() !== []) {
                        return false;
                    }
                    foreach ($probe->activityIds() as $activityId) {
                        if (Trigger::ids($probe->config['office_map'][(string)$activityId] ?? []) === []) {
                            return false;
                        }
                    }

                    return true;
                },
                'message' => __(
                    'Choose the offices that receive these reports: offices for every chosen activity, or default '
                        . 'offices. One report per gathering, and activity types, need default offices.',
                ),
            ]);

        return $validator;
    }

    /**
     * @inheritDoc
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add($rules->existsIn(['form_id'], 'Forms'), ['errorField' => 'form_id']);

        return $rules;
    }
}
