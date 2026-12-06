<?php
declare(strict_types=1);

namespace Reports\Services;

use Cake\ORM\Locator\LocatorAwareTrait;
use RuntimeException;

/**
 * Starter report forms shipped with the module, converted from the forms kingdoms used in FormCraft.
 *
 * Each `config/StarterForms/*.json` file holds a form's name, owning department (by name), category,
 * description and draft schema. Loading creates every missing form as an unpublished draft, so its
 * department reviews it before publishing. Existing forms are never changed.
 */
class StarterForms
{
    use LocatorAwareTrait;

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
     *     description: string, replaces: list<string>, schema: array<string, mixed>}>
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
     * @return array{created: list<string>, skipped: array<string, string>} Names created, and why others were not.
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
        $result = ['created' => [], 'skipped' => []];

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

            $forms->getConnection()->transactional(function () use ($definition, $departmentId, $name): void {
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
            });
            $result['created'][] = $name;
        }

        return $result;
    }
}
