<?php
declare(strict_types=1);

namespace Reports\Model\Entity;

use App\Model\Entity\BaseEntity;

/**
 * Values a data block computed, saved as they were at submission (statuses, dates, counts).
 *
 * @property int $id
 * @property int $submission_id
 * @property string $field_key
 * @property string|null $entity_type
 * @property int|null $entity_id
 * @property int|null $position Position of the saved reference the value belongs to; null for block totals
 *   and for values saved before positions were kept.
 * @property string $name
 * @property mixed $value
 */
class SubmissionValue extends BaseEntity
{
    /**
     * Written only by the Reports services.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [];
}
