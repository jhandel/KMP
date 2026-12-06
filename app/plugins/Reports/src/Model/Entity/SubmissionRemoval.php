<?php
declare(strict_types=1);

namespace Reports\Model\Entity;

use App\Model\Entity\BaseEntity;

/**
 * One removal of report data: a section (`section_key`) or the whole report (null).
 *
 * @property int $id
 * @property int $submission_id
 * @property string|null $section_key
 * @property string $reason retention or manual
 * @property string|null $note
 * @property int|null $actor_member_id Null for the retention job.
 * @property \Cake\I18n\DateTime $removed_at
 * @property \Cake\I18n\DateTime $created
 */
class SubmissionRemoval extends BaseEntity
{
    /**
     * Written only by RetentionService.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [];
}
