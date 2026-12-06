<?php
declare(strict_types=1);

namespace Reports\Model\Entity;

use App\Model\Entity\BaseEntity;

/**
 * One version of a report form. A version is a draft until `published_at` is set, and frozen after.
 *
 * @property int $id
 * @property int $form_id
 * @property int $version
 * @property array<string, mixed> $schema
 * @property string|null $change_summary
 * @property \Cake\I18n\DateTime|null $published_at
 * @property int|null $published_by
 * @property int|null $created_by
 * @property int|null $modified_by
 * @property \Reports\Model\Entity\Form $form
 * @property \App\Model\Entity\Member|null $published_by_member
 */
class FormVersion extends BaseEntity
{
    /**
     * Versions are written only by FormVersionService.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [];

    /**
     * Whether this version is still an editable draft.
     */
    public function isDraft(): bool
    {
        return $this->published_at === null;
    }
}
