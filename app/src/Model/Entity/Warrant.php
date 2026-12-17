<?php
declare(strict_types=1);

namespace App\Model\Entity;

use App\KMP\TimezoneHelper;
use Cake\I18n\DateTime;

/**
 * Warrant Entity - Temporal Validation for RBAC Security
 *
 * Time-bounded authorization determining when role permissions are active.
 * Integrates with PermissionsLoader for security validation.
 *
 * Lifecycle: Pending → Current → Expired/Deactivated/Cancelled/Declined/Replaced
 *
 * @see https://github.com/Ansteorra/KMP/blob/main/docs/4.3-warrant-lifecycle.md For complete warrant documentation
 * @property int $id Primary key
 * @property int $member_id Member receiving warrant
 * @property int $warrant_roster_id Batch approval reference
 * @property string|null $entity_type Officers, Activities, or Direct Grant
 * @property int $entity_id Entity instance ID
 * @property int|null $member_role_id MemberRole for permission validation
 * @property \Cake\I18n\DateTime|null $expires_on Expiration date
 * @property \Cake\I18n\DateTime|null $start_on Start date
 * @property \Cake\I18n\DateTime|null $approved_date Approval timestamp
 * @property string $status Pending, Current, Expired, Deactivated, etc.
 * @property-read string $display_status Effective status for display only
 * @property string|null $revoked_reason Termination reason
 * @property int|null $revoker_id Who terminated the warrant
 * @property \App\Model\Entity\Member $member
 * @property \App\Model\Entity\WarrantRoster $warrant_roster_approval_set
 * @property \App\Model\Entity\MemberRole $member_role
 */
class Warrant extends ActiveWindowBaseEntity
{
    // Additional warrant-specific statuses beyond base ActiveWindow statuses
    public const PENDING_STATUS = 'Pending';
    public const DECLINED_STATUS = 'Declined';

    /** Calendar boundary for the warrant register, independent of the viewer's time zone. */
    public static function kingdomToday(): DateTime
    {
        return DateTime::now(TimezoneHelper::getAppTimezone() ?? 'UTC')->startOfDay();
    }

    /** Approval sets Current even when the effective window has not started yet. */
    protected function _getDisplayStatus(): string
    {
        if (
            $this->status === self::CURRENT_STATUS
            && $this->start_on?->toDateString() > self::kingdomToday()->toDateString()
        ) {
            return self::UPCOMING_STATUS;
        }

        return (string)$this->status;
    }

    /** Only the still-requestable days count when approval delayed a past start. */
    public function coversPeriod(DateTime $start, DateTime $end): bool
    {
        $firstDay = max(self::kingdomToday()->toDateString(), $start->toDateString());

        return $this->status === self::CURRENT_STATUS
            && $this->start_on !== null && $this->start_on->toDateString() <= $firstDay
            && $this->expires_on !== null && $this->expires_on->toDateString() >= $end->toDateString();
    }

    /**
     * @var array<string> Type ID field for ActiveWindow behavior
     */
    public array $typeIdField = ['member_role_id'];
    /**
     * @var array<string, bool> Mass assignment fields
     */
    protected array $_accessible = [
        'member_id' => true,
        'warrant_roster_id' => true,
        'entity_type' => true,
        'entity_id' => true,
        'member_role_id' => true,
        'expires_on' => true,
        'start_on' => true,
        'approved_date' => true,
        'status' => true,
        'revoked_reason' => true,
        'revoker_id' => true,
        'created_by' => true,
        'created' => true,
        'member' => true,
        'warrant_roster_approval_set' => true,
        'member_role' => true,
    ];
}
