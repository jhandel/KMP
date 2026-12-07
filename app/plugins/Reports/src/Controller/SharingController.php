<?php
declare(strict_types=1);

namespace Reports\Controller;

use App\KMP\KmpIdentityInterface;
use App\KMP\StaticHelpers;
use App\KMP\TenantContext;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use InvalidArgumentException;
use Psr\Http\Message\UploadedFileInterface;
use Reports\Model\Entity\Form;
use Reports\Policy\FormPolicy;
use Reports\Services\FormExport;
use Reports\Services\FormImport;
use Reports\Services\FormReferences;
use Reports\Services\TemplateLibrary;
use RuntimeException;
use Throwable;

/**
 * Sharing forms between kingdoms (design section 6): exporting a form version, importing a file through a
 * mapping step, starting a form from a platform template, and submitting a form to the template library.
 *
 * Importing and starting from a template need the right to add forms, and the new form's department must
 * be one the designer may use. Exporting needs the right to open the form's designer, and submitting it to
 * the library needs the right to publish it.
 */
class SharingController extends AppController
{
    /** Notes shown after an import before the rest are summarised. */
    private const MAX_NOTES = 8;

    private ?TemplateLibrary $library = null;

    /**
     * Choose what to export, then download the file.
     *
     * @param string|null $id Form id.
     * @return \Cake\Http\Response|null|void
     */
    public function export(?string $id = null)
    {
        $form = $this->loadForm($id);
        $this->Authorization->authorize($form, 'view');
        $versions = $this->fetchTable('Reports.FormVersions')->find()
            ->select(['version', 'published_at', 'change_summary'])
            ->where(['form_id' => $form->id, 'published_at IS NOT' => null])
            ->orderBy(['version' => 'DESC'])
            ->all()
            ->toList();

        if ($this->request->getQuery('download') !== null) {
            $version = $this->request->getQuery('version');
            $number = is_string($version) && ctype_digit($version) ? (int)$version : null;
            try {
                $document = (new FormExport())->export($form, $number, (bool)$this->request->getQuery('settings'));
            } catch (InvalidArgumentException $e) {
                throw new NotFoundException($e->getMessage());
            }

            return $this->response
                ->withType('application/json')
                ->withDownload(FormExport::fileName($form, $document['version']))
                ->withStringBody((string)json_encode(
                    $document,
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
                ));
        }

        $this->set(compact('form', 'versions'));
    }

    /**
     * Import a form file: upload it, map what isn't found, then create the draft.
     *
     * @return \Cake\Http\Response|null|void
     */
    public function import()
    {
        $this->authorizeAdd();
        if (!$this->request->is('post')) {
            return null;
        }

        $import = new FormImport();
        if ($this->request->getData('step') !== 'confirm') {
            try {
                $document = FormImport::read($this->uploadedText());
            } catch (InvalidArgumentException $e) {
                $this->Flash->error($e->getMessage());

                return null;
            }

            return $this->renderMapping($document, null);
        }

        $templateId = (string)$this->request->getData('template_id', '');
        $template = null;
        if ($templateId !== '') {
            $template = $this->libraryTemplate($templateId);
            $document = $template['document'];
        } else {
            try {
                $document = FormImport::read((string)$this->request->getData('document', ''));
            } catch (InvalidArgumentException $e) {
                $this->Flash->error($e->getMessage());

                return $this->redirect(['action' => 'import']);
            }
        }

        $user = $this->identity();
        $departmentId = $this->request->getData('department_id');
        $departmentId = is_numeric($departmentId) ? (int)$departmentId : null;
        if ($departmentId === null || !(new FormPolicy())->canUseDepartment($user, $departmentId, 'canAdd')) {
            $this->Flash->error(__('Choose a department whose forms you manage.'));

            return $this->renderMapping($document, $template);
        }

        $withSettings = FormImport::hasSettings($document) && (bool)$this->request->getData('with_settings');
        // The page numbers its rows over every name in the document, with or without settings.
        $mapping = $this->postedMapping($import->matches($document));
        try {
            $result = $import->import($document, [
                'name' => (string)$this->request->getData('name', ''),
                'department_id' => $departmentId,
                'mapping' => $mapping,
                'with_settings' => $withSettings,
                'allow_broader' => $this->allowsBroader($import->lostLimits($document, $mapping, $withSettings)),
                'source_template_id' => $template['id'] ?? null,
                'source_template_version' => isset($template['version']) ? (int)$template['version'] : null,
            ]);
        } catch (RuntimeException $e) {
            // Nothing was created. For limits that would be lost (`LostLimitsException`), the mapping page
            // lists them and asks for the choice.
            $this->Flash->error($e->getMessage());

            return $this->renderMapping($document, $template);
        }
        if ($result['form']->hasErrors()) {
            $this->Flash->error(__('The form could not be created. Check the highlighted fields.'));

            return $this->renderMapping($document, $template, $result['form']);
        }

        $this->Flash->success(__('The form was imported as a draft. Review it, then publish it.'));
        $this->flashNotes($result['notes']);

        return $this->redirect(['controller' => 'Forms', 'action' => 'view', $result['form']->id]);
    }

    /**
     * The platform template library.
     */
    public function templates(): void
    {
        $this->authorizeAdd();
        $templates = null;
        try {
            $templates = $this->library()->templates();
        } catch (Throwable $e) {
            $this->log('Report template library unavailable: ' . $e->getMessage(), 'warning');
        }
        $this->set(compact('templates'));
    }

    /**
     * One template: what it asks, its version, and how to use it.
     *
     * @param string|null $id Template id.
     */
    public function template(?string $id = null): void
    {
        $this->authorizeAdd();
        $template = $this->libraryTemplate((string)$id);
        $this->set([
            'template' => $template,
            'outline' => TemplateLibrary::outline($template['document']),
            'hasSettings' => FormImport::hasSettings($template['document']),
        ]);
    }

    /**
     * Start a form from a template: the mapping step for its document.
     *
     * @param string|null $id Template id.
     * @return \Cake\Http\Response|null|void
     */
    public function useTemplate(?string $id = null)
    {
        $this->authorizeAdd();
        $template = $this->libraryTemplate((string)$id);

        return $this->renderMapping($template['document'], $template);
    }

    /**
     * Download a template's file.
     *
     * @param string|null $id Template id.
     */
    public function downloadTemplate(?string $id = null): Response
    {
        $this->authorizeAdd();
        $template = $this->libraryTemplate((string)$id);
        $document = $template['document'] + ['version' => (int)$template['version']];

        return $this->response
            ->withType('application/json')
            ->withDownload((string)$template['slug'] . '-v' . (int)$template['version'] . '.json')
            ->withStringBody((string)json_encode(
                $document,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ));
    }

    /**
     * Submit a published version of a form to the template library for consideration.
     *
     * @param string|null $id Form id.
     * @return \Cake\Http\Response|null|void
     */
    public function share(?string $id = null)
    {
        $form = $this->loadForm($id);
        $this->Authorization->authorize($form, 'publish');
        if (!$form->hasPublishedVersion()) {
            $this->Flash->error(__('Publish the form before sharing it with other kingdoms.'));

            return $this->redirect(['controller' => 'Forms', 'action' => 'view', $form->id]);
        }

        if ($this->request->is('post')) {
            $member = $this->identity()->getAsMember();
            $tenant = TenantContext::tryCurrent();
            try {
                $document = (new FormExport())->export($form, null, (bool)$this->request->getData('with_settings'));
                $this->library()->submit(
                    $document,
                    [
                        'id' => $tenant?->id,
                        'slug' => $tenant?->slug ?? 'standalone',
                        'name' => $tenant?->displayName ?? (string)StaticHelpers::getAppSetting('KMP.ShortSiteTitle'),
                    ],
                    ['name' => $member->sca_name, 'email' => $member->email_address],
                    (string)$this->request->getData('note', ''),
                );
            } catch (Throwable $e) {
                $this->log('Report template submission failed: ' . $e->getMessage(), 'warning');
                $this->Flash->error(__('The form could not be sent to the template library. Try again later.'));

                return null;
            }
            $this->Flash->success(__(
                'Version {0} was sent to the platform admins. They will consider it for the template library.',
                (int)$form->current_version?->version,
            ));

            return $this->redirect(['controller' => 'Forms', 'action' => 'view', $form->id]);
        }

        $this->set(compact('form'));
    }

    /**
     * Show the mapping step for a document.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed>|null $template The library template it came from.
     * @param \Reports\Model\Entity\Form|null $form A form that failed to save, for its errors.
     */
    private function renderMapping(array $document, ?array $template, ?Form $form = null): ?Response
    {
        $references = new FormReferences();
        $import = new FormImport(references: $references);
        $rows = [];
        foreach ($import->matches($document) as $kind => $names) {
            $i = 0;
            foreach ($names as $name => $id) {
                $posted = $this->request->getData("map.$kind.$i");
                $rows[$kind][] = [
                    'index' => $i,
                    'name' => $name,
                    'matched' => $id,
                    'selected' => is_string($posted) ? $posted : (string)$id,
                ];
                $i++;
            }
        }
        $choices = [];
        foreach (array_keys($rows) as $kind) {
            $choices[$kind] = $references->choices($kind);
        }

        $departments = $this->departmentOptions($this->identity());
        $departmentId = $this->request->getData('department_id');
        if ($departmentId === null) {
            $matched = array_search(
                mb_strtolower(trim((string)($document['department'] ?? ''))),
                array_map(fn($n) => mb_strtolower($n), $departments),
                true,
            );
            $departmentId = $matched === false ? null : $matched;
        }

        $form ??= $this->fetchTable('Reports.Forms')->newEntity(
            ['name' => $this->request->getData('name') ?? (string)$document['name']],
            ['validate' => false],
        );
        $confirming = $this->request->getData('step') === 'confirm';
        $withSettings = $confirming ? (bool)$this->request->getData('with_settings') : true;
        // Limits that rest on names with no record chosen: the page asks before they are dropped.
        $lostLimits = $import->lostLimits(
            $document,
            $this->postedMapping($import->matches($document)),
            $withSettings && FormImport::hasSettings($document),
        );

        $this->set([
            'document' => $document,
            'documentJson' => $template === null ? (string)json_encode($document, JSON_UNESCAPED_UNICODE) : null,
            'template' => $template,
            'rows' => $rows,
            'choices' => $choices,
            'kinds' => FormReferences::KINDS,
            'departments' => $departments,
            'departmentId' => $departmentId,
            'form' => $form,
            'hasSettings' => FormImport::hasSettings($document),
            'withSettings' => $withSettings,
            'lostLimits' => $lostLimits,
            'limitsToken' => FormImport::limitsToken($lostLimits),
            'allowBroader' => $confirming && $this->allowsBroader($lostLimits),
            'outline' => TemplateLibrary::outline($document),
        ]);
        $this->viewBuilder()->setTemplate('map');

        return null;
    }

    /**
     * Whether the designer chose to import without exactly these limits: the tick, and the token of the list
     * the page showed when it was ticked. Choosing "Leave it out" for another name afterwards changes the
     * list, so the page asks again.
     *
     * @param list<array{where: string, kind: string, limit: string, names: list<string>, message: string}> $lost
     */
    private function allowsBroader(array $lost): bool
    {
        $shown = $this->request->getData('limits_shown');

        return (bool)$this->request->getData('allow_broader')
            && is_string($shown)
            && hash_equals(FormImport::limitsToken($lost), $shown);
    }

    /**
     * The record chosen for each name: the posted choice where one is valid, nothing for "leave out".
     *
     * @param array<string, array<string, int|null>> $matches Automatic matches by kind and name.
     * @return array<string, array<string, int|null>>
     */
    private function postedMapping(array $matches): array
    {
        $references = new FormReferences();
        $mapping = [];
        foreach ($matches as $kind => $names) {
            $i = 0;
            foreach ($names as $name => $matched) {
                $posted = $this->request->getData("map.$kind.$i");
                $i++;
                if (!is_string($posted) && !is_int($posted)) {
                    $mapping[$kind][$name] = $matched;
                    continue;
                }
                $id = ctype_digit((string)$posted) ? (int)$posted : null;
                $mapping[$kind][$name] = $id !== null && $references->exists($kind, $id) ? $id : null;
            }
        }

        return $mapping;
    }

    /**
     * Text of the uploaded or pasted file.
     */
    private function uploadedText(): string
    {
        $file = $this->request->getData('document_file');
        if ($file instanceof UploadedFileInterface && $file->getError() === UPLOAD_ERR_OK) {
            if ($file->getSize() > FormImport::MAX_BYTES) {
                throw new InvalidArgumentException(__('The file is too large to be a report form.'));
            }

            return (string)$file->getStream();
        }
        $text = trim((string)$this->request->getData('document_text', ''));
        if ($text === '') {
            throw new InvalidArgumentException(__('Choose a report form file, or paste its contents.'));
        }

        return $text;
    }

    /**
     * Show what the designer must finish by hand.
     *
     * @param list<string> $notes
     */
    private function flashNotes(array $notes): void
    {
        foreach (array_slice($notes, 0, self::MAX_NOTES) as $note) {
            $this->Flash->warning($note);
        }
        if (count($notes) > self::MAX_NOTES) {
            $this->Flash->warning(__('There are {0} more things to check.', count($notes) - self::MAX_NOTES));
        }
    }

    /**
     * A published template from the library, or 404.
     *
     * @return array<string, mixed>
     */
    private function libraryTemplate(string $id): array
    {
        try {
            $template = $this->library()->template($id);
        } catch (Throwable $e) {
            $this->log('Report template library unavailable: ' . $e->getMessage(), 'warning');
            $template = null;
        }
        if ($template === null) {
            throw new NotFoundException(__('That template is not in the library.'));
        }

        return $template;
    }

    /**
     * Departments the member may give a new form, by id.
     *
     * @return array<int, string>
     */
    private function departmentOptions(KmpIdentityInterface $user): array
    {
        $policy = new FormPolicy();
        $options = [];
        foreach ((new FormReferences())->choices('department') as $id => $name) {
            if ($policy->canUseDepartment($user, $id, 'canAdd')) {
                $options[$id] = $name;
            }
        }

        return $options;
    }

    /**
     * Require the right to add report forms.
     */
    private function authorizeAdd(): void
    {
        $this->Authorization->authorize($this->fetchTable('Reports.Forms'), 'add');
    }

    /**
     * Load a form with its current version.
     */
    private function loadForm(?string $id): Form
    {
        if ($id === null || !ctype_digit($id)) {
            throw new BadRequestException();
        }

        /** @var \Reports\Model\Entity\Form */
        return $this->fetchTable('Reports.Forms')->get((int)$id, contain: ['CurrentVersions']);
    }

    /**
     * The signed-in member.
     */
    private function identity(): KmpIdentityInterface
    {
        $identity = $this->request->getAttribute('identity');
        if (!$identity instanceof KmpIdentityInterface) {
            throw new BadRequestException();
        }

        return $identity;
    }

    /**
     * The platform template library.
     */
    private function library(): TemplateLibrary
    {
        return $this->library ??= new TemplateLibrary();
    }
}
