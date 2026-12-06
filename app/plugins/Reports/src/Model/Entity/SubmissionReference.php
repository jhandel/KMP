<?php
declare(strict_types=1);

namespace Reports\Model\Entity;

use App\Model\Entity\BaseEntity;

/**
 * Records a data block or record picker included in a submission, by entity type and id.
 *
 * @property int $id
 * @property int $submission_id
 * @property string $field_key
 * @property string $entity_type
 * @property int $entity_id
 * @property int $position
 */
class SubmissionReference extends BaseEntity
{
    /**
     * Written only by the Reports services.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [];
}
