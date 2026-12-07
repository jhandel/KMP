<?php
declare(strict_types=1);

namespace Reports\Model\Entity;

use App\Model\Entity\BaseEntity;

/**
 * A member someone chose to tell about a report. They get the submitted email and can read the report.
 *
 * @property int $id
 * @property int $submission_id
 * @property int $member_id
 * @property int|null $added_by
 * @property \Cake\I18n\DateTime $created
 * @property \App\Model\Entity\Member|null $member
 * @property \App\Model\Entity\Member|null $added_by_member
 */
class SubmissionShare extends BaseEntity
{
    /**
     * Written only by `ReportSharing`.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [];
}
