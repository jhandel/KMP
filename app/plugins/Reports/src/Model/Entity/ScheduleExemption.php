<?php
declare(strict_types=1);

namespace Reports\Model\Entity;

use App\Model\Entity\BaseEntity;
use Cake\I18n\Date;

/**
 * A branch that a schedule doesn't expect reports from, with a reason and an optional end date.
 *
 * @property int $id
 * @property int $schedule_id
 * @property int $branch_id
 * @property string $reason
 * @property \Cake\I18n\Date|null $until
 * @property \Reports\Model\Entity\Schedule $schedule
 * @property \App\Model\Entity\Branch $branch
 */
class ScheduleExemption extends BaseEntity
{
    /**
     * Fields the exemption form sets; `schedule_id` is set by the controller.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [
        'branch_id' => true,
        'reason' => true,
        'until' => true,
    ];

    /**
     * Whether the exemption applies on a kingdom-local date.
     */
    public function appliesOn(Date $day): bool
    {
        return $this->until === null || $this->until >= $day;
    }
}
