<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\RulesChecker;

/**
 * What a gathering staff entry is responsible for (`gathering_responsibilities`): one activity at the
 * gathering or one scheduled entry per row. Reports use it to find who files a report after a gathering.
 *
 * @property \App\Model\Table\GatheringStaffTable&\Cake\ORM\Association\BelongsTo $GatheringStaff
 * @property \App\Model\Table\GatheringsGatheringActivitiesTable&\Cake\ORM\Association\BelongsTo $GatheringsGatheringActivities
 * @property \App\Model\Table\GatheringScheduledActivitiesTable&\Cake\ORM\Association\BelongsTo $GatheringScheduledActivities
 * @method \App\Model\Entity\GatheringResponsibility newEmptyEntity()
 * @method \App\Model\Entity\GatheringResponsibility newEntity(array $data, array $options = [])
 */
class GatheringResponsibilitiesTable extends BaseTable
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('gathering_responsibilities');
        $this->setPrimaryKey('id');
        $this->setDisplayField('id');

        $this->addBehavior('Timestamp', ['events' => ['Model.beforeSave' => ['created' => 'new']]]);
        $this->addBehavior('Muffin/Footprint.Footprint', [
            'events' => ['Model.beforeSave' => ['created_by' => 'new']],
        ]);

        $this->belongsTo('GatheringStaff', [
            'foreignKey' => 'gathering_staff_id',
            'joinType' => 'INNER',
        ]);
        $this->belongsTo('GatheringsGatheringActivities', [
            'foreignKey' => 'gatherings_gathering_activity_id',
            'joinType' => 'LEFT',
        ]);
        $this->belongsTo('GatheringScheduledActivities', [
            'foreignKey' => 'gathering_scheduled_activity_id',
            'joinType' => 'LEFT',
        ]);
    }

    /**
     * @inheritDoc
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add($rules->existsIn(['gathering_staff_id'], 'GatheringStaff'));
        $rules->add($rules->existsIn(['gatherings_gathering_activity_id'], 'GatheringsGatheringActivities', [
            'allowNullableNulls' => true,
        ]));
        $rules->add($rules->existsIn(['gathering_scheduled_activity_id'], 'GatheringScheduledActivities', [
            'allowNullableNulls' => true,
        ]));

        return $rules;
    }
}
