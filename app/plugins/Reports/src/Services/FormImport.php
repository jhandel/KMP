<?php
declare(strict_types=1);

namespace Reports\Services;

use Cake\ORM\Locator\LocatorAwareTrait;
use InvalidArgumentException;
use JsonException;
use Reports\Model\Entity\Form;
use Reports\Model\Entity\Trigger;
use RuntimeException;

/**
 * Imports a shared form document (an export, a template or a starter form file) as a new draft form.
 *
 * Names in the document become the kingdom's own record ids through a mapping, which the import page builds
 * from automatic name matches and the designer's choices; a name mapped to nothing is left out and reported.
 * Leaving a name out must never widen the form without anyone deciding so: when it would remove a limit
 * (`FormReferences::lostLimits`), the import stops with `LostLimitsException` unless the caller passes
 * `allow_broader`, and then says in its notes which limits went.
 * The form lands as an unpublished draft. Catalog settings apply as they are (a null fixed address is left
 * for the kingdom to add), and schedules and triggers arrive switched off, so nothing is expected of anyone
 * until the department reviews them.
 */
class FormImport
{
    use LocatorAwareTrait;

    /** Largest document accepted, in bytes. */
    public const MAX_BYTES = 1048576;

    /**
     * @param \Reports\Services\FormVersionService $versions Creates the form and saves its draft.
     * @param \Reports\Services\FormReferences $references Swaps names for ids.
     */
    public function __construct(
        private FormVersionService $versions = new FormVersionService(),
        private FormReferences $references = new FormReferences(),
    ) {
    }

    /**
     * Decode and check an uploaded or pasted document.
     *
     * @return array<string, mixed>
     * @throws \InvalidArgumentException With a message for the designer when the document can't be used.
     */
    public static function read(string $json): array
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw new InvalidArgumentException(__('The file is too large to be a report form.'));
        }
        try {
            $document = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException(__('The file is not a report form export.'));
        }
        if (!is_array($document)) {
            throw new InvalidArgumentException(__('The file is not a report form export.'));
        }
        $problem = self::problem($document);
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }

        return $document;
    }

    /**
     * What makes a decoded document unusable, or null when it has what an import needs.
     *
     * @param array<mixed> $document
     */
    public static function problem(array $document): ?string
    {
        if (isset($document['format']) && $document['format'] !== FormExport::FORMAT) {
            return __('The file is not a report form export.');
        }
        if ((int)($document['format_version'] ?? FormExport::FORMAT_VERSION) > FormExport::FORMAT_VERSION) {
            return __('The file was exported by a newer version of KMP. Ask for it again once this one is updated.');
        }
        if (trim((string)($document['name'] ?? '')) === '') {
            return __('The file has no form name.');
        }
        if (!is_array($document['schema'] ?? null) || !is_array($document['schema']['sections'] ?? null)) {
            return __('The file has no questions.');
        }
        foreach (['catalog'] as $key) {
            if (isset($document[$key]) && !is_array($document[$key])) {
                return __('The file\'s settings are not readable.');
            }
        }
        foreach (['schedules', 'triggers'] as $key) {
            if (isset($document[$key]) && (!is_array($document[$key]) || !array_is_list($document[$key]))) {
                return __('The file\'s settings are not readable.');
            }
        }

        return null;
    }

    /**
     * Whether the document carries catalog settings, schedules or triggers.
     *
     * @param array<string, mixed> $document
     */
    public static function hasSettings(array $document): bool
    {
        return isset($document['catalog']) || !empty($document['schedules']) || !empty($document['triggers']);
    }

    /**
     * Every name the document refers to, matched to the kingdom's records where the name is the same.
     *
     * @param array<string, mixed> $document
     * @return array<string, array<string, int|null>> Record id (or null) by kind and name.
     */
    public function matches(array $document, bool $withSettings = true): array
    {
        return $this->references->match($this->references->names($this->scope($document, $withSettings)));
    }

    /**
     * Create the form as a draft.
     *
     * @param array<string, mixed> $document A document `read()` accepted.
     * @param array{name?: string, department_id: int, mapping: array<string, array<string, int|null>>,
     *     with_settings?: bool, allow_broader?: bool, source_template_id?: string|null,
     *     source_template_version?: int|null} $options
     *     The form's name (the document's when empty), its department, the record for each name, whether to
     *     bring settings, whether limits may be dropped with the names they rest on, and the template it
     *     came from.
     * @return array{form: \Reports\Model\Entity\Form, notes: list<string>} The new form (with errors when it
     *     could not be created), and what the designer must finish by hand.
     * @throws \Reports\Services\LostLimitsException When the mapping would drop a limit and `allow_broader`
     *     is not set. Nothing is created.
     * @throws \RuntimeException When the document's questions are not valid.
     */
    public function import(array $document, array $options): array
    {
        $withSettings = $options['with_settings'] ?? true;
        $scoped = $this->scope($document, $withSettings);
        $lost = $this->references->lostLimits($scoped, $options['mapping']);
        if ($lost !== [] && empty($options['allow_broader'])) {
            throw new LostLimitsException($lost);
        }
        [$converted, $notes] = $this->references->toIds($scoped, $options['mapping']);
        foreach ($lost as $limit) {
            $names = implode(', ', $limit['names']);
            $notes[] = $limit['limit'] === FormReferences::LIMIT_EXCEPT
                ? __('{0} no longer leaves out {1}. Check it before you publish.', $limit['where'], $names)
                : __(
                    '{0} is no longer limited ({1} had no match). Check it before you publish.',
                    $limit['where'],
                    $names,
                );
        }
        $forms = $this->fetchTable('Reports.Forms');
        $name = trim((string)($options['name'] ?? ''));
        $data = [
            'name' => $name === '' ? trim((string)$document['name']) : $name,
            'description' => $document['description'] ?? null,
            'category' => $document['category'] ?? null,
            'department_id' => $options['department_id'],
        ];

        $form = null;
        $forms->getConnection()->transactional(
            function () use ($converted, $data, $options, &$form, &$notes): bool {
                $form = $this->versions->create($data);
                if ($form->hasErrors() || $form->isNew()) {
                    return false;
                }
                $problems = $this->versions->saveDraft($form, (array)$converted['schema']);
                if ($problems !== []) {
                    throw new RuntimeException(__(
                        'The form\'s questions are not valid here: {0}',
                        $problems[0]['path'] . ': ' . $problems[0]['message'],
                    ));
                }
                if (!empty($options['source_template_id'])) {
                    $form->patch([
                        'source_template_id' => (string)$options['source_template_id'],
                        'source_template_version' => $options['source_template_version'] ?? null,
                    ], ['guard' => false]);
                    $this->fetchTable('Reports.Forms')->saveOrFail($form);
                }
                if (is_array($converted['catalog'] ?? null)) {
                    $notes = array_merge($notes, $this->catalog($form, $converted['catalog'], $converted['schema']));
                }
                foreach ((array)($converted['schedules'] ?? []) as $schedule) {
                    $notes = array_merge($notes, $this->schedule($form, (array)$schedule));
                }
                foreach ((array)($converted['triggers'] ?? []) as $trigger) {
                    $notes = array_merge($notes, $this->trigger($form, (array)$trigger));
                }

                return true;
            },
        );
        assert($form instanceof Form);

        return ['form' => $form, 'notes' => array_values(array_unique($notes))];
    }

    /**
     * A token for a list of lost limits. The import page sends back the token of the list it showed with the
     * designer's choice to go without them, so the choice never covers a limit it did not show.
     *
     * @param list<array{where: string, kind: string, limit: string, names: list<string>, message: string}> $lost
     */
    public static function limitsToken(array $lost): string
    {
        return StateToken::of(array_map(
            fn(array $limit): array => [$limit['where'], $limit['kind'], $limit['limit'], $limit['names']],
            $lost,
        ));
    }

    /**
     * The limits a mapping would drop from the document (see `FormReferences::lostLimits`), so the import page
     * can show them before anything is created.
     *
     * @param array<string, mixed> $document
     * @param array<string, array<string, int|null>> $mapping Record id by kind and name.
     * @return list<array{where: string, kind: string, limit: string, names: list<string>, message: string}>
     */
    public function lostLimits(array $document, array $mapping, bool $withSettings = true): array
    {
        return $this->references->lostLimits($this->scope($document, $withSettings), $mapping);
    }

    /**
     * The document without its settings, when they are not wanted.
     *
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    private function scope(array $document, bool $withSettings): array
    {
        return $withSettings ? $document : array_diff_key($document, array_flip(['catalog', 'schedules', 'triggers']));
    }

    /**
     * Save catalog settings that name ids, reporting what the kingdom must finish.
     *
     * @param array<string, mixed> $catalog
     * @param array<string, mixed> $schema
     * @return list<string>
     */
    private function catalog(Form $form, array $catalog, array $schema): array
    {
        $notes = [];
        $catalog['extra_recipients'] = $this->recipients(
            (array)($catalog['extra_recipients'] ?? []),
            $notes,
            'Add the email address for "{0}" under Who files and who receives.',
        );
        [$settings, $errors] = (new CatalogSettings())->fromInput($catalog, $schema);
        if ($errors !== []) {
            foreach ($errors as $messages) {
                foreach ($messages as $message) {
                    $notes[] = $message;
                }
            }
            $notes[] = __('Its catalog settings were not saved; set them under Who files and who receives.');

            return $notes;
        }
        $form->patch($settings, ['guard' => false]);
        $this->fetchTable('Reports.Forms')->saveOrFail($form);

        return $notes;
    }

    /**
     * Add one schedule, switched off.
     *
     * @param array<string, mixed> $settings
     * @return list<string>
     */
    private function schedule(Form $form, array $settings): array
    {
        $notes = [];
        if (!isset($settings['office_id'])) {
            return [__('A schedule was left out because its office isn\'t here; add it on the Schedules tab.')];
        }
        $settings['extra_recipients'] = $this->recipients(
            (array)($settings['extra_recipients'] ?? []),
            $notes,
            'A schedule sent copies to "{0}" at a fixed address; it was left out.',
        );
        $schedules = $this->fetchTable('Reports.Schedules');
        $schedule = $schedules->newEntity(
            array_diff_key($settings, array_flip(['starts_on', 'ends_on', 'active'])),
            ['accessibleFields' => ['extra_recipients' => true]],
        );
        $schedule->form_id = $form->id;
        $schedule->active = false;
        if (!$schedules->save($schedule)) {
            $notes[] = __('A schedule could not be added: {0}', $this->firstError($schedule->getErrors()));

            return $notes;
        }
        $notes[] = __('Its schedules were added switched off. Turn each on when it is ready.');

        return $notes;
    }

    /**
     * Add one trigger, switched off.
     *
     * @param array<string, mixed> $settings
     * @return list<string>
     */
    private function trigger(Form $form, array $settings): array
    {
        $triggers = $this->fetchTable('Reports.Triggers');
        $trigger = $triggers->newEntity([
            'granularity' => $settings['granularity'] ?? Trigger::GATHERING_ACTIVITY,
            'due_offset_days' => $settings['due_offset_days'] ?? 14,
            'config' => (array)($settings['config'] ?? []),
            'active' => false,
        ]);
        $trigger->form_id = $form->id;
        if (!$triggers->save($trigger)) {
            return [__('A trigger could not be added: {0}', $this->firstError($trigger->getErrors()))];
        }

        return [__('Its triggers were added switched off. Turn each on when it is ready.')];
    }

    /**
     * Extra recipients without the fixed addresses the kingdom must add itself.
     *
     * @param array<mixed> $recipients
     * @param list<string> $notes
     * @param string $note What to tell the designer about each one left out, naming its label as {0}.
     * @return list<mixed>
     */
    private function recipients(array $recipients, array &$notes, string $note): array
    {
        $kept = [];
        foreach ($recipients as $recipient) {
            if (is_array($recipient) && array_key_exists('address', $recipient) && $recipient['address'] === null) {
                $notes[] = __($note, $recipient['label'] ?? '');
                continue;
            }
            $kept[] = $recipient;
        }

        return $kept;
    }

    /**
     * The first validation message.
     *
     * @param array<string, mixed> $errors
     */
    private function firstError(array $errors): string
    {
        foreach ($errors as $messages) {
            foreach ((array)$messages as $message) {
                return is_array($message) ? $this->firstError($message) : (string)$message;
            }
        }

        return __('check its settings');
    }
}
