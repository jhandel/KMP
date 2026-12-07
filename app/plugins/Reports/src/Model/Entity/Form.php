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
 * @property array{report?: int|null, sections?: array<string, int>}|null $retention Months to keep reports;
 *   set only through RetentionService::fromInput().
 * @property bool $catalog_enabled Members who match a filing rule can file it from File a report.
 * @property array<int, array<string, mixed>>|null $filing_rules Set only through CatalogSettings.
 * @property array<string, mixed>|null $anchor What a catalog report is about: its office, a gathering or a branch.
 * @property array<string, mixed>|null $route_to Which office owns a catalog report.
 * @property array<int, array<string, mixed>>|null $extra_recipients Who else receives each report.
 * @property bool $steward_can_view Stewards of the report's gathering can read it.
 * @property string|null $confirmation_message Shown to the filer after submitting and in their email.
 * @property string|null $source_template_id The platform template the form started from.
 * @property int|null $source_template_version That template's version when the form was started.
 * @property int|null $created_by
 * @property int|null $modified_by
 * @property \Officers\Model\Entity\Department|null $department
 * @property \Reports\Model\Entity\FormVersion|null $current_version
 * @property \Reports\Model\Entity\FormVersion[] $form_versions
 * @property-read string $status_label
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

    /**
     * Status shown in lists: Retired, Published (with the current version number) or a draft.
     */
    protected function _getStatusLabel(): string
    {
        if ($this->isRetired()) {
            return __('Retired');
        }
        $current = $this->get('current_version');
        if ($current instanceof FormVersion) {
            return __('Published (version {0})', $current->version);
        }

        return $this->hasPublishedVersion() ? __('Published') : __('Draft, not published');
    }
}
