<?php
declare(strict_types=1);

namespace Reports\Model\Entity;

use App\Model\Entity\BaseEntity;

/**
 * Who was told about a submission: an office at a branch, a member, or a fixed mailbox.
 *
 * @property int $id
 * @property int $submission_id
 * @property string $event submitted|returned
 * @property string $reason submitter|owning|upline
 * @property int|null $office_id
 * @property int|null $branch_id
 * @property int|null $member_id
 * @property string|null $fixed_address
 * @property \Cake\I18n\DateTime $created
 */
class SubmissionRecipient extends BaseEntity
{
    /**
     * Written only by the Reports services.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [];
}
