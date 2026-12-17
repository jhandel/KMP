<?php
declare(strict_types=1);

namespace Reports\Services;

use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use InvalidArgumentException;
use Reports\Model\Entity\Form;
use Reports\Model\Entity\FormVersion;
use Reports\Model\Table\FormsTable;
use Reports\Model\Table\FormVersionsTable;

/**
 * Creates forms and moves their versions through draft, publish and retire.
 *
 * A form has at most one draft. Published versions never change; editing a published form
 * starts a new draft from the latest published schema.
 *
 * Saving, publishing and discarding a draft, and deleting an unpublished form, each lock the form's row and
 * read its versions again before changing anything, so two requests take turns and none of them writes to a
 * version another one just published. A designer's page also sends the `stateToken()` it was opened with; when
 * the versions have changed since, the request is refused with `FormVersionConflictException` and saves
 * nothing.
 *
 * Settings that are checked against the published questions (who files, who receives) are saved through
 * `withForm()`, under the same lock: publishing checks the settings saved now, and saving settings checks the
 * version published now.
 */
class FormVersionService
{
    use LocatorAwareTrait;

    private FormsTable $forms;

    private FormVersionsTable $versions;

    /**
     * @param \Reports\Services\FormSchemaValidator $validator Schema checks for drafts and publishing.
     */
    public function __construct(private FormSchemaValidator $validator = new FormSchemaValidator())
    {
        $forms = $this->fetchTable('Reports.Forms');
        $versions = $this->fetchTable('Reports.FormVersions');
        assert($forms instanceof FormsTable && $versions instanceof FormVersionsTable);
        $this->forms = $forms;
        $this->versions = $versions;
    }

    /**
     * Schema of a new form: one empty section.
     *
     * @return array<string, mixed>
     */
    public static function starterSchema(): array
    {
        return ['sections' => [['key' => 'section_1', 'title' => 'Section 1', 'fields' => []]]];
    }

    /**
     * Create a form with an empty draft (version 1). Returns the entity with errors when it is invalid.
     *
     * @param array<string, mixed> $data Name, description, category and department.
     */
    public function create(array $data): Form
    {
        $form = $this->forms->newEntity($data);
        if ($form->hasErrors()) {
            return $form;
        }

        $this->forms->getConnection()->transactional(function () use ($form): bool {
            if (!$this->forms->save($form)) {
                return false;
            }
            $draft = $this->versions->newEmptyEntity();
            $draft->patch(
                ['form_id' => $form->id, 'version' => 1, 'schema' => self::starterSchema()],
                ['guard' => false],
            );
            $this->versions->saveOrFail($draft);

            return true;
        });

        return $form;
    }

    /**
     * The form's draft, or null when it has none.
     */
    public function draft(Form $form): ?FormVersion
    {
        /** @var \Reports\Model\Entity\FormVersion|null */
        return $this->versions->find()
            ->where(['form_id' => $form->id, 'published_at IS' => null])
            ->first();
    }

    /**
     * The form's draft, starting one from the latest published version when there is none.
     */
    public function draftOrStart(Form $form): FormVersion
    {
        $draft = $this->draft($form);
        if ($draft !== null) {
            return $draft;
        }
        if ($form->isRetired()) {
            throw new InvalidArgumentException('A retired form can\'t be edited.');
        }

        $latest = $this->latestPublished($form);
        $draft = $this->versions->newEmptyEntity();
        $draft->patch([
            'form_id' => $form->id,
            'version' => $this->nextVersionNumber($form),
            'schema' => $latest?->schema ?? self::starterSchema(),
        ], ['guard' => false]);
        $this->versions->saveOrFail($draft);

        return $draft;
    }

    /**
     * The questions people file against now: the published version's, or the draft's for a form that has
     * never been published.
     *
     * @return array<string, mixed>|null
     */
    public function liveSchema(Form $form): ?array
    {
        if ($form->current_version_id === null) {
            $version = $this->draft($form);
        } else {
            $version = $form->current_version
                ?? $this->versions->find()->where(['id' => $form->current_version_id])->first();
        }
        $schema = $version?->schema;

        return is_array($schema) ? $schema : null;
    }

    /**
     * Change the form's own settings with its row locked and read again. The form passed in is brought up to
     * date first, so the work checks what it saves against the version published now.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     * @throws \Reports\Services\FormVersionConflictException When the form no longer exists.
     */
    public function withForm(Form $form, callable $work): mixed
    {
        return $this->locked($form, null, $work);
    }

    /**
     * What a designer's page was opened with: which draft the form has and what it holds, and which version
     * is published. It changes when anyone saves, publishes or discards the draft.
     */
    public function stateToken(Form $form): string
    {
        return self::tokenForDraft($form, $this->draft($form));
    }

    /**
     * Bind a page or save response to the exact draft it displayed or wrote.
     */
    public static function tokenForDraft(Form $form, ?FormVersion $draft): string
    {
        return StateToken::of(
            $draft === null ? 0 : (int)$draft->id,
            (int)$form->current_version_id,
            $draft === null ? null : (array)$draft->schema,
        );
    }

    /**
     * Save the draft's schema. Returns the structural problems; nothing is saved when there are any.
     *
     * @param array<string, mixed> $schema Decoded schema.
     * @param string|null $token The `stateToken()` the designer's page holds, when a person is saving.
     * @return list<array{path: string, key: string|null, message: string}>
     * @throws \Reports\Services\FormVersionConflictException When the form's versions changed since the token.
     */
    public function saveDraft(Form $form, array $schema, ?string $token = null): array
    {
        return $this->saveDraftWithState($form, $schema, $token)['errors'];
    }

    /**
     * Capture the saved token under the lock. A later lookup could pick up another designer's edit.
     *
     * @param array<string, mixed> $schema Decoded schema.
     * @return array{errors: list<array{path: string, key: string|null, message: string}>, state: string|null}
     */
    public function saveDraftWithState(Form $form, array $schema, ?string $token = null): array
    {
        $errors = $this->validator->validate($schema);
        if ($errors !== []) {
            return ['errors' => $errors, 'state' => null];
        }

        return $this->locked($form, $token, function () use ($form, $schema): array {
            if ($form->isRetired()) {
                return [
                    'errors' => [[
                        'path' => 'sections',
                        'key' => null,
                        'message' => 'A retired form can\'t be edited.',
                    ]],
                    'state' => null,
                ];
            }
            // Read under the lock, so this is a draft now: a version published a moment ago is never written.
            $draft = $this->draftOrStart($form);
            $draft->set('schema', $schema);
            $this->versions->saveOrFail($draft);

            return ['errors' => [], 'state' => self::tokenForDraft($form, $draft)];
        });
    }

    /**
     * Publish the draft. Returns the problems that block publishing; nothing changes when there are any.
     *
     * @param string|null $token The `stateToken()` the designer's page holds, when a person is publishing.
     * @return list<array{path: string, key: string|null, message: string}>
     * @throws \Reports\Services\FormVersionConflictException When the form's versions changed since the token.
     */
    public function publish(Form $form, ?string $changeSummary, int $memberId, ?string $token = null): array
    {
        return $this->locked($form, $token, function () use ($form, $changeSummary, $memberId): array {
            $draft = $this->draft($form);
            if ($draft === null) {
                return [['path' => 'sections', 'key' => null, 'message' => 'There is no draft to publish.']];
            }
            if ($form->isRetired()) {
                return [['path' => 'sections', 'key' => null, 'message' => 'A retired form can\'t be published.']];
            }
            $errors = $this->validator->validateForPublish($draft->schema, $this->publishedTypes($form));
            foreach ((new CatalogSettings())->publishProblems($form, (array)$draft->schema) as $problem) {
                $errors[] = [
                    'path' => 'catalog',
                    'key' => null,
                    'message' => sprintf('Who files and who receives: %s', $problem),
                ];
            }
            if ($errors !== []) {
                return $errors;
            }

            $summary = trim((string)$changeSummary);
            $draft->patch([
                'published_at' => DateTime::now(),
                'published_by' => $memberId,
                'change_summary' => $summary !== '' ? $summary : null,
            ], ['guard' => false]);
            $this->versions->saveOrFail($draft);
            $form->set('current_version_id', $draft->id);
            $form->unset('current_version');
            $this->forms->saveOrFail($form);

            return [];
        });
    }

    /**
     * Throw away the draft of a form that has a published version.
     */
    public function discardDraft(Form $form, string $token): bool
    {
        return $this->locked($form, $token, function () use ($form): bool {
            $draft = $this->draft($form);
            if ($draft === null || !$form->hasPublishedVersion()) {
                return false;
            }

            return $this->versions->delete($draft);
        });
    }

    /**
     * Stop or restart new reports for the form. Its history is kept either way.
     */
    public function setRetired(Form $form, bool $retired): void
    {
        $form->set('retired_at', $retired ? DateTime::now() : null);
        $this->forms->saveOrFail($form);
    }

    /**
     * Delete a form that has never been published.
     */
    public function deleteUnpublished(Form $form, string $token): bool
    {
        return $this->locked($form, $token, function () use ($form): bool {
            if ($form->hasPublishedVersion()) {
                return false;
            }

            return $this->forms->delete($form);
        });
    }

    /**
     * Run a change to a form's versions with the form's row locked and read again, so the work sees the
     * versions as they are now. The form passed in is brought up to date first.
     *
     * @template T
     * @param string|null $token Refuse the change unless the versions still match this `stateToken()`.
     * @param callable(): T $work
     * @return T
     * @throws \Reports\Services\FormVersionConflictException
     */
    private function locked(Form $form, ?string $token, callable $work): mixed
    {
        $result = null;
        $this->forms->getConnection()->transactional(function () use ($form, $token, $work, &$result): bool {
            $saved = $this->forms->find()
                ->where(['Forms.id' => $form->id])
                ->epilog('FOR UPDATE')
                ->first();
            if ($saved === null) {
                throw new FormVersionConflictException(__('This form no longer exists.'));
            }
            if ((int)$saved->current_version_id !== (int)$form->current_version_id) {
                $form->unset('current_version');
            }
            // Every column, so the work also sees the settings someone else saved a moment ago.
            foreach ($this->forms->getSchema()->columns() as $field) {
                $form->set($field, $saved->get($field), ['guard' => false]);
                $form->setDirty($field, false);
            }
            if ($token !== null && !hash_equals($this->stateToken($form), $token)) {
                throw new FormVersionConflictException(__(
                    'Someone else saved or published this form after you opened it. Nothing of yours was saved.',
                ));
            }
            $result = $work();

            return true;
        });

        return $result;
    }

    /**
     * Field types by key across every published version.
     *
     * @return array<string, string>
     */
    public function publishedTypes(Form $form): array
    {
        $types = [];
        $published = $this->versions->find()
            ->select(['schema'])
            ->where(['form_id' => $form->id, 'published_at IS NOT' => null])
            ->orderBy(['version' => 'ASC'])
            ->all();
        foreach ($published as $version) {
            $types = FormSchema::typesByKey((array)$version->schema) + $types;
        }

        return $types;
    }

    /**
     * Every version of the form, newest first.
     *
     * @return list<\Reports\Model\Entity\FormVersion>
     */
    public function versions(Form $form): array
    {
        return $this->versions->find()
            ->contain(['PublishedByMembers' => fn($q) => $q->select(['id', 'sca_name'])])
            ->where(['FormVersions.form_id' => $form->id])
            ->orderBy(['FormVersions.version' => 'DESC'])
            ->all()
            ->toList();
    }

    /**
     * Field-by-field differences between two schemas, in the newer schema's order.
     *
     * @param array<string, mixed> $older Older schema.
     * @param array<string, mixed> $newer Newer schema.
     * @return list<array{key: string, label: string, change: string, details: list<string>}>
     */
    public static function compare(array $older, array $newer): array
    {
        $before = self::fieldsByKey($older);
        $after = self::fieldsByKey($newer);
        $changes = [];
        foreach ($after as $key => $field) {
            if (!isset($before[$key])) {
                $changes[] = ['key' => $key, 'label' => self::fieldLabel($field), 'change' => 'added', 'details' => []];
                continue;
            }
            $details = self::fieldDifferences($before[$key], $field);
            if ($details !== []) {
                $changes[] = [
                    'key' => $key,
                    'label' => self::fieldLabel($field),
                    'change' => 'changed',
                    'details' => $details,
                ];
            }
        }
        foreach ($before as $key => $field) {
            if (!isset($after[$key])) {
                $changes[] = [
                    'key' => $key,
                    'label' => self::fieldLabel($field),
                    'change' => 'removed',
                    'details' => [],
                ];
            }
        }

        return $changes;
    }

    /**
     * The newest published version, if any.
     */
    private function latestPublished(Form $form): ?FormVersion
    {
        /** @var \Reports\Model\Entity\FormVersion|null */
        return $this->versions->find()
            ->where(['form_id' => $form->id, 'published_at IS NOT' => null])
            ->orderBy(['version' => 'DESC'])
            ->first();
    }

    /**
     * One more than the highest version number the form has used.
     */
    private function nextVersionNumber(Form $form): int
    {
        $max = $this->versions->find()
            ->select(['max' => $this->versions->find()->func()->max('version')])
            ->where(['form_id' => $form->id])
            ->first();

        return (int)($max?->get('max') ?? 0) + 1;
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, array<string, mixed>>
     */
    private static function fieldsByKey(array $schema): array
    {
        $fields = [];
        foreach (FormSchema::fields($schema) as $entry) {
            $key = $entry['field']['key'] ?? null;
            if (is_string($key)) {
                $fields[$key] = $entry['field'] + ['_section' => $entry['section_key'], '_position' => count($fields)];
            }
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $field
     */
    private static function fieldLabel(array $field): string
    {
        return (string)($field['label'] ?? $field['text'] ?? $field['statement'] ?? $field['key'] ?? '');
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return list<string>
     */
    private static function fieldDifferences(array $before, array $after): array
    {
        $names = [
            'type' => 'Type',
            'label' => 'Label',
            'text' => 'Text',
            'statement' => 'Statement',
            'help' => 'Help text',
            'required' => 'Required',
            'sensitive' => 'Sensitive',
            'options' => 'Options',
            'columns' => 'Table columns',
            'min' => 'Minimum',
            'max' => 'Maximum',
            'max_length' => 'Maximum length',
            'filter' => 'Picker limits',
            'show_if' => 'Show rule',
            '_section' => 'Section',
        ];
        $details = [];
        foreach ($names as $property => $name) {
            if (($before[$property] ?? null) != ($after[$property] ?? null)) {
                $details[] = $name;
            }
        }

        return $details;
    }
}
