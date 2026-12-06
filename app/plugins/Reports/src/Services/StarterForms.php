<?php
declare(strict_types=1);

namespace Reports\Services;

use Cake\ORM\Locator\LocatorAwareTrait;
use Reports\Model\Entity\Form;
use RuntimeException;

/**
 * Starter report forms shipped with the module, converted from the forms kingdoms used in FormCraft.
 *
 * Each `config/StarterForms/*.json` file holds a form's name, owning department (by name), category,
 * description and draft schema, and for catalog forms a `catalog` section of settings. Loading creates every
 * missing form as an unpublished draft, so its department reviews it before publishing. Existing forms are
 * never changed.
 *
 * Catalog settings name offices, departments, activities and activity groups by name, since ids differ
 * between kingdoms. A name the kingdom doesn't have is left out and reported, and so is an email recipient
 * whose address is null (the kingdom must add it). Settings that still don't pass `CatalogSettings` are left
 * unset and reported.
 */
class StarterForms
{
    use LocatorAwareTrait;

    /** Catalog setting keys holding lists of names, and the table each names rows of. */
    private const NAMED_LISTS = [
        'office_ids' => 'Officers.Offices',
        'fallback_office_ids' => 'Officers.Offices',
        'department_ids' => 'Officers.Departments',
        'activity_ids' => 'Activities.Activities',
    ];

    /**
     * Ids by lower-case name, per table, loaded on first use.
     *
     * @var array<string, array<string, int>>
     */
    private array $idsByName = [];

    /**
     * @param \Reports\Services\FormVersionService $versions Creates forms and saves their drafts.
     * @param string|null $directory Folder of starter form files; the module's own by default.
     */
    public function __construct(
        private FormVersionService $versions = new FormVersionService(),
        private ?string $directory = null,
    ) {
        $this->directory ??= dirname(__DIR__, 2) . DS . 'config' . DS . 'StarterForms';
    }

    /**
     * Every starter form definition, keyed by slug.
     *
     * @return array<string, array{slug: string, name: string, department: string, category: string,
     *     description: string, replaces: list<string>, schema: array<string, mixed>, catalog?: array<string, mixed>}>
     */
    public function definitions(): array
    {
        $definitions = [];
        foreach (glob($this->directory . DS . '*.json') ?: [] as $path) {
            $definition = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($definition) || !is_array($definition['schema'] ?? null)) {
                throw new RuntimeException(sprintf('Starter form %s has no schema.', basename($path)));
            }
            $definitions[(string)$definition['slug']] = $definition;
        }
        ksort($definitions);

        return $definitions;
    }

    /**
     * Create each missing starter form as a draft.
     *
     * @param list<string> $slugs Only these forms; every form when empty.
     * @return array{created: list<string>, skipped: array<string, string>, notes: array<string, list<string>>}
     *     Names created, why others were not, and what to finish by hand on the forms created.
     */
    public function load(array $slugs = []): array
    {
        $definitions = $this->definitions();
        $unknown = array_diff($slugs, array_keys($definitions));
        if ($unknown !== []) {
            throw new RuntimeException(sprintf('No starter form named %s.', implode(', ', $unknown)));
        }
        if ($slugs !== []) {
            $definitions = array_intersect_key($definitions, array_flip($slugs));
        }

        $forms = $this->fetchTable('Reports.Forms');
        $departments = $this->fetchTable('Officers.Departments')->find('list', valueField: 'id', keyField: 'name')
            ->toArray();
        $departments = array_change_key_case($departments, CASE_LOWER);
        $result = ['created' => [], 'skipped' => [], 'notes' => []];

        foreach ($definitions as $definition) {
            $name = (string)$definition['name'];
            if ($forms->exists(['LOWER(Forms.name)' => mb_strtolower($name)])) {
                $result['skipped'][$name] = 'a form with this name already exists';
                continue;
            }
            $departmentId = $departments[mb_strtolower((string)$definition['department'])] ?? null;
            if ($departmentId === null) {
                $result['skipped'][$name] = sprintf('there is no "%s" department', $definition['department']);
                continue;
            }

            $notes = [];
            $forms->getConnection()->transactional(function () use ($definition, $departmentId, $name, &$notes): void {
                $form = $this->versions->create([
                    'name' => $name,
                    'description' => $definition['description'] ?? null,
                    'category' => $definition['category'] ?? null,
                    'department_id' => $departmentId,
                ]);
                if ($form->hasErrors()) {
                    throw new RuntimeException(sprintf(
                        'Starter form "%s" could not be created: %s',
                        $name,
                        json_encode($form->getErrors()),
                    ));
                }
                $problems = $this->versions->saveDraft($form, $definition['schema']);
                if ($problems !== []) {
                    throw new RuntimeException(sprintf(
                        'Starter form "%s" has an invalid schema: %s',
                        $name,
                        $problems[0]['path'] . ': ' . $problems[0]['message'],
                    ));
                }
                if (is_array($definition['catalog'] ?? null)) {
                    $notes = $this->applyCatalog($form, $definition['catalog'], $definition['schema']);
                }
            });
            $result['created'][] = $name;
            if ($notes !== []) {
                $result['notes'][$name] = $notes;
            }
        }

        return $result;
    }

    /**
     * Resolve a starter form's catalog settings by name and save them on the new form.
     *
     * @param array<string, mixed> $catalog Settings naming records by name.
     * @param array<string, mixed> $schema The form's draft schema.
     * @return list<string> What the kingdom must finish by hand.
     */
    private function applyCatalog(Form $form, array $catalog, array $schema): array
    {
        $notes = [];
        $resolved = $catalog;
        foreach ((array)($catalog['filing_rules'] ?? []) as $i => $rule) {
            $resolved['filing_rules'][$i] = $this->resolveNames((array)$rule, $notes);
        }
        if (is_array($catalog['route_to'] ?? null)) {
            $route = $this->resolveNames($catalog['route_to'], $notes);
            if (is_array($catalog['route_to']['group_map'] ?? null)) {
                $route['group_map'] = [];
                foreach ($catalog['route_to']['group_map'] as $group => $offices) {
                    $groupId = $this->idFor('Activities.ActivityGroups', (string)$group, $notes);
                    $officeIds = $this->namesToIds('Officers.Offices', (array)$offices, $notes);
                    if ($groupId !== null && $officeIds !== []) {
                        $route['group_map'][(string)$groupId] = $officeIds;
                    }
                }
            }
            $resolved['route_to'] = $route;
        }
        $recipients = [];
        foreach ((array)($catalog['extra_recipients'] ?? []) as $recipient) {
            $recipient = (array)$recipient;
            if (array_key_exists('address', $recipient) && $recipient['address'] === null) {
                $notes[] = __(
                    'Add the email address for "{0}" under Who files and who receives.',
                    $recipient['label'] ?? '',
                );
                continue;
            }
            if (isset($recipient['office_id']) && is_string($recipient['office_id'])) {
                $officeId = $this->idFor('Officers.Offices', $recipient['office_id'], $notes);
                if ($officeId === null) {
                    continue;
                }
                $recipient['office_id'] = $officeId;
            }
            $recipients[] = $recipient;
        }
        $resolved['extra_recipients'] = $recipients;

        [$settings, $errors] = (new CatalogSettings())->fromInput($resolved, $schema);
        if ($errors !== []) {
            foreach ($errors as $messages) {
                foreach ($messages as $message) {
                    $notes[] = $message;
                }
            }
            $notes[] = __('Its catalog settings were not saved; set them under Who files and who receives.');

            return array_values(array_unique($notes));
        }
        $form->patch($settings, ['guard' => false]);
        $this->fetchTable('Reports.Forms')->saveOrFail($form);

        return array_values(array_unique($notes));
    }

    /**
     * Replace name lists (`office_ids` and the like) in one settings entry with ids.
     *
     * @param array<string, mixed> $entry
     * @param list<string> $notes
     * @return array<string, mixed>
     */
    private function resolveNames(array $entry, array &$notes): array
    {
        foreach (self::NAMED_LISTS as $key => $table) {
            if (isset($entry[$key])) {
                $entry[$key] = $this->namesToIds($table, (array)$entry[$key], $notes);
            }
        }

        return $entry;
    }

    /**
     * Ids for names, in order, leaving out names the kingdom doesn't have.
     *
     * @param list<mixed> $names
     * @param list<string> $notes
     * @return list<int>
     */
    private function namesToIds(string $table, array $names, array &$notes): array
    {
        $ids = [];
        foreach ($names as $name) {
            $id = $this->idFor($table, (string)$name, $notes);
            if ($id !== null) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * One record's id by name, noting a name the kingdom doesn't have.
     *
     * @param list<string> $notes
     */
    private function idFor(string $table, string $name, array &$notes): ?int
    {
        if (!isset($this->idsByName[$table])) {
            $rows = $this->fetchTable($table)->find()->select(['id', 'name'])->enableHydration(false)->all();
            $this->idsByName[$table] = [];
            foreach ($rows as $row) {
                $this->idsByName[$table][mb_strtolower(trim((string)$row['name']))] ??= (int)$row['id'];
            }
        }
        $id = $this->idsByName[$table][mb_strtolower(trim($name))] ?? null;
        if ($id === null) {
            $notes[] = __('This kingdom has no "{0}"; it was left out.', $name);
        }

        return $id;
    }
}
