<?php
declare(strict_types=1);

namespace Reports\Model\Entity;

use App\Model\Entity\BaseEntity;

/**
 * A report form due for an office on a cadence. The hourly generator creates its obligations at the branches where
 * the office is expected; My Reports also creates the current one on demand.
 *
 * @property int $id
 * @property int $form_id
 * @property int $office_id
 * @property string $cadence
 * @property int $period_anchor_month
 * @property int $due_offset_days
 * @property int $todo_lead_days
 * @property array<int>|null $reminder_days
 * @property bool $allow_deputies
 * @property string $stand_in_policy
 * @property array<string, mixed>|null $stand_in_config
 * @property int $vacancy_grace_months
 * @property string $upline_notice
 * @property array<int, mixed>|null $extra_recipients
 * @property \Cake\I18n\Date|null $starts_on
 * @property \Cake\I18n\Date|null $ends_on
 * @property bool $active
 * @property \Reports\Model\Entity\Form $form
 * @property \Officers\Model\Entity\Office $office
 */
class Schedule extends BaseEntity
{
    /** Periods follow the kingdom's warrant periods instead of the calendar. */
    public const PER_WARRANT_PERIOD = 'per_warrant_period';

    public const CADENCES = [
        'monthly' => 'Monthly',
        'quarterly' => 'Quarterly',
        'half_yearly' => 'Half-yearly',
        'annual' => 'Annual',
        self::PER_WARRANT_PERIOD => 'Per warrant period',
    ];

    public const UPLINE_NOTICES = [
        'digest' => 'In a daily summary',
        'immediate' => 'Straight away',
        'none' => 'No email',
    ];

    /** Months in one period of each cadence. */
    public const CADENCE_MONTHS = ['monthly' => 1, 'quarterly' => 3, 'half_yearly' => 6, 'annual' => 12];

    public const STAND_IN_POLICIES = [
        'no_one' => 'No one else',
        'upline_only' => 'Officers above the office',
        'other_officer' => 'Any warranted officer of the branch, and officers above',
        'authorized_for_activity' => 'Members of the branch authorized in chosen activities, and officers above',
        'any_member' => 'Any member of the branch, and officers above',
    ];

    /**
     * Designer-editable settings; `form_id` is set by the controller.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [
        'office_id' => true,
        'cadence' => true,
        'period_anchor_month' => true,
        'due_offset_days' => true,
        'todo_lead_days' => true,
        'allow_deputies' => true,
        'stand_in_policy' => true,
        'stand_in_config' => true,
        'reminder_days' => true,
        'vacancy_grace_months' => true,
        'upline_notice' => true,
        'starts_on' => true,
        'ends_on' => true,
        'active' => true,
    ];
}
