<?php
declare(strict_types=1);

namespace Reports\Model\Entity;

use App\Model\Entity\BaseEntity;

/**
 * Reads of a submission that showed sensitive answers.
 *
 * @property int $id
 * @property int $submission_id
 * @property int|null $member_id
 * @property \Cake\I18n\DateTime $viewed_at
 * @property bool $showed_sensitive
 */
class ViewLogEntry extends BaseEntity
{
    /**
     * Written only by the Reports services.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [];
}
