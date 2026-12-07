<?php
declare(strict_types=1);

namespace Reports\Services;

use Cake\ORM\Locator\LocatorAwareTrait;
use RuntimeException;

/**
 * Starter report forms shipped with the module, converted from the forms kingdoms used in FormCraft.
 *
 * Each `config/StarterForms/*.json` file holds a form's name, owning department (by name), category,
 * description and draft schema, and for catalog forms a `catalog` section of settings. Loading creates every
 * missing form as an unpublished draft, so its department reviews it before publishing. Existing forms are
 * never changed.
 *
 * A starter file is a shared form document (`FormImport`) without the export's `format` marker: it names
 * offices, departments, activities and activity groups instead of numbering them, since ids differ between
 * kingdoms. A name the kingdom doesn't have is left out and reported, and so is an email recipient whose
 * address is null (the kingdom must add it). Settings that still don't pass `CatalogSettings` are left unset
 * and reported. A form that limits something to records the kingdom doesn't have is skipped instead of being
 * created without the limit; start it from the template library, where each name can be matched. The same
 * files seed the platform template library.
 */
class StarterForms
{
    use LocatorAwareTrait;

    /**
     * @param \Reports\Services\FormVersionService|null $versions Creates forms and saves their drafts; made when
     *     first needed, so reading the definitions needs no kingdom database.
     * @param string|null $directory Folder of starter form files; the module's own by default.
     */
    public function __construct(
        private ?FormVersionService $versions = null,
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

            $import = new FormImport($this->versions ??= new FormVersionService());
            try {
                $imported = $import->import($definition, [
                    'department_id' => (int)$departmentId,
                    'mapping' => $import->matches($definition),
                ]);
            } catch (LostLimitsException $e) {
                // Nobody is here to choose the wider scope, so the form is not created without its limits.
                $result['skipped'][$name] = sprintf(
                    'it is limited to records this kingdom doesn\'t have (%s); start it from the template '
                    . 'library, or import its file, to match them',
                    implode('; ', array_map(
                        fn(array $limit): string => $limit['where'] . ': ' . implode(', ', $limit['names']),
                        $e->limits(),
                    )),
                );
                continue;
            }
            if ($imported['form']->hasErrors()) {
                throw new RuntimeException(sprintf(
                    'Starter form "%s" could not be created: %s',
                    $name,
                    json_encode($imported['form']->getErrors()),
                ));
            }
            $notes = $imported['notes'];
            $result['created'][] = $name;
            if ($notes !== []) {
                $result['notes'][$name] = $notes;
            }
        }

        return $result;
    }
}
