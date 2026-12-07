<?php
declare(strict_types=1);

namespace App\Model\Entity;

/**
 * One activity or scheduled entry a gathering staff entry is responsible for.
 *
 * @property int $id
 * @property int $gathering_staff_id
 * @property int|null $gatherings_gathering_activity_id
 * @property int|null $gathering_scheduled_activity_id
 * @property \Cake\I18n\DateTime $created
 * @property int|null $created_by
 * @property \App\Model\Entity\GatheringStaff $gathering_staff
 * @property \App\Model\Entity\GatheringsGatheringActivity|null $gatherings_gathering_activity
 * @property \App\Model\Entity\GatheringScheduledActivity|null $gathering_scheduled_activity
 */
class GatheringResponsibility extends BaseEntity
{
    /**
     * Written only by `GatheringStaffService::setResponsibilities()`.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [];
}
