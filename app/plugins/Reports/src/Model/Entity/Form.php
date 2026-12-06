<?php
declare(strict_types=1);

namespace Reports\Model\Entity;

use App\Model\Entity\BaseEntity;

/**
 * A report form. Its questions live in versions; `current_version_id` is the latest published one.
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property string|null $category
 * @property int|null $department_id
 * @property int|null $current_version_id
 * @property \Cake\I18n\DateTime|null $retired_at
 * @property int|null $created_by
 * @property int|null $modified_by
 * @property \Officers\Model\Entity\Department|null $department
 * @property \Reports\Model\Entity\FormVersion|null $current_version
 * @property \Reports\Model\Entity\FormVersion[] $form_versions
 */
class Form extends BaseEntity
{
    /**
     * Only descriptive fields are mass-assignable; versions change through FormVersionService.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [
        'name' => true,
        'description' => true,
        'category' => true,
        'department_id' => true,
    ];

    /**
     * Whether new obligations and edits are stopped for this form.
     */
    public function isRetired(): bool
    {
        return $this->retired_at !== null;
    }

    /**
     * Whether any version has been published.
     */
    public function hasPublishedVersion(): bool
    {
        return $this->current_version_id !== null;
    }
}
