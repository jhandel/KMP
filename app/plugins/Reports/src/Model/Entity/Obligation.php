<?php
declare(strict_types=1);

namespace Reports\Model\Entity;

use App\Model\Entity\BaseEntity;
use Cake\I18n\DateTime;

/**
 * One expected report: owning office and branch, period, due date. Not tied to one person.
 *
 * @property int $id
 * @property int $form_id
 * @property int|null $schedule_id
 * @property int|null $trigger_id
 * @property string|null $source_type
 * @property int|null $source_id
 * @property int $office_id
 * @property int $branch_id
 * @property int|null $warrant_period_id
 * @property \Cake\I18n\Date|null $period_start
 * @property \Cake\I18n\Date|null $period_end
 * @property \Cake\I18n\DateTime $opens_at
 * @property \Cake\I18n\DateTime $due_at
 * @property string $status
 * @property int|null $submission_id
 * @property int|null $excused_by
 * @property string|null $excused_reason
 * @property \Cake\I18n\DateTime|null $excused_at
 * @property \Cake\I18n\DateTime|null $opened_notice_at
 * @property list<int>|null $reminders_sent
 * @property \Cake\I18n\DateTime|null $overdue_notice_at
 * @property \Reports\Model\Entity\Form $form
 * @property \Reports\Model\Entity\Schedule|null $schedule
 * @property \Officers\Model\Entity\Office $office
 * @property \App\Model\Entity\Branch $branch
 * @property \Reports\Model\Entity\Submission|null $submission
 */
class Obligation extends BaseEntity
{
    public const STATUS_UPCOMING = 'upcoming';
    public const STATUS_OPEN = 'open';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_EXCUSED = 'excused';
    public const STATUS_CANCELLED = 'cancelled';

    /**
     * Whether a report can still be filed or changed for this obligation.
     */
    public function acceptsFiling(): bool
    {
        return in_array($this->status, [self::STATUS_UPCOMING, self::STATUS_OPEN], true);
    }

    /**
     * Overdue is derived: open past its due date.
     */
    public function isOverdue(?DateTime $now = null): bool
    {
        return $this->acceptsFiling() && ($now ?? DateTime::now()) > $this->due_at;
    }

    /**
     * Written only by the Reports services.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [];
}
