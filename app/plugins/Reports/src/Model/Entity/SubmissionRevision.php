<?php
declare(strict_types=1);

namespace Reports\Model\Entity;

use App\Model\Entity\BaseEntity;

/**
 * History of a submission: each submit, return, resubmit, correction and review.
 *
 * @property int $id
 * @property int $submission_id
 * @property int $revision
 * @property string $action
 * @property array<string, mixed>|null $answers
 * @property string|null $comment
 * @property int|null $actor_member_id
 * @property \Cake\I18n\DateTime $created
 * @property \App\Model\Entity\Member|null $actor
 */
class SubmissionRevision extends BaseEntity
{
    /**
     * Written only by the Reports services.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [];
}
