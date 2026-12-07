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
 * @property int|null $gathering_id Gathering a triggered report is about.
 * @property int|null $anchor_branch_id Branch a triggered report is about: the activity's sponsor or the host.
 * @property int $office_id
 * @property int $branch_id
 * @property int|null $warrant_period_id
 * @property \Cake\I18n\Date|null $period_start
 * @property \Cake\I18n\Date|null $period_end
 * @property \Cake\I18n\DateTime $opens_at
 * @property \Cake\I18n\DateTime $due_at
 * @property string $status One of the `STATUS_` constants.
 * @property int|null $submission_id
 * @property int|null $excused_by
 * @property string|null $excused_reason
 * @property \Cake\I18n\DateTime|null $excused_at
 * @property \Cake\I18n\DateTime|null $opened_notice_at
 * @property list<int>|null $reminders_sent
 * @property \Cake\I18n\DateTime|null $overdue_notice_at
 * @property \Reports\Model\Entity\Form $form
 * @property \Reports\Model\Entity\Schedule|null $schedule
 * @property \Reports\Model\Entity\Trigger|null $trigger
 * @property \App\Model\Entity\Gathering|null $gathering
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
     * The exception: the report was filed, returned for changes, and then removed whole before it was sent
     * again. Nothing more can be filed, so it is neither filed nor overdue. Set only by `RetentionService`
     * and by the two places that expect an obligation again (`ObligationService::reinstate`, `TriggerSync`).
     */
    public const STATUS_REPORT_REMOVED = 'report_removed';

    /**
     * Whether a report can still be filed or changed for this obligation.
     */
    public function acceptsFiling(): bool
    {
        return in_array($this->status, [self::STATUS_UPCOMING, self::STATUS_OPEN], true);
    }

    /**
     * Whether the report's opening time has come. Nobody files or drafts a report before it; excusing and
     * other oversight don't depend on it.
     */
    public function hasOpened(?DateTime $now = null): bool
    {
        return $this->opens_at !== null && $this->opens_at <= ($now ?? DateTime::now());
    }

    /**
     * Whether a gathering trigger created this obligation, rather than a schedule.
     */
    public function isTriggered(): bool
    {
        return $this->schedule_id === null && $this->gathering_id !== null;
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
