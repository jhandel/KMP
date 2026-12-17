<?php
declare(strict_types=1);

namespace Reports\Controller;

use App\Controller\DataverseGridTrait;
use App\KMP\KmpIdentityInterface;
use App\Services\CsvExportService;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Response;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Cake\Routing\Router;
use InvalidArgumentException;
use JsonException;
use Reports\KMP\GridColumns\FormsGridColumns;
use Reports\Model\Entity\Form;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Schedule;
use Reports\Model\Entity\Trigger;
use Reports\Policy\FormPolicy;
use Reports\Services\AnswerValidator;
use Reports\Services\CatalogSettings;
use Reports\Services\DataBlocks;
use Reports\Services\FormSchema;
use Reports\Services\FormSchemaValidator;
use Reports\Services\FormVersionConflictException;
use Reports\Services\FormVersionService;
use Reports\Services\PickerOptions;
use Reports\Services\ReportDataSources;
use Reports\Services\ReportPeriods;
use Reports\Services\ReportRecipients;
use Reports\Services\RetentionService;
use Reports\Services\ScheduleCoverage;
use Reports\Services\StateToken;
use Reports\Services\TemplateLibrary;
use Throwable;

/**
 * Report form designer: the forms list, form details and the designer tabs (Fields, Logic,
 * Preview, When it's due, Retention, Versions). Schedules are edited in `SchedulesController`.
 *
 * @property \Reports\Model\Table\FormsTable $Forms
 */
class FormsController extends AppController
{
    use DataverseGridTrait;

    private const GRID_KEY = 'Reports.Forms.index.main';

    private ?FormVersionService $versionService = null;

    /**
     * @inheritDoc
     */
    public function initialize(): void
    {
        parent::initialize();
        $this->Authorization->authorizeModel('index', 'add', 'gridData');
    }

    /**
     * Forms list.
     */
    public function index(): void
    {
        $this->set('user', $this->request->getAttribute('identity'));
    }

    /**
     * Forms grid rows.
     *
     * @param \App\Services\CsvExportService $csvExportService CSV export.
     * @return \Cake\Http\Response|null|void
     */
    public function gridData(CsvExportService $csvExportService)
    {
        $result = $this->processDataverseGrid([
            'gridKey' => self::GRID_KEY,
            'gridColumnsClass' => FormsGridColumns::class,
            'baseQuery' => $this->Forms->find()->contain(['Departments', 'CurrentVersions']),
            'tableName' => 'Forms',
            'defaultSort' => ['Forms.name' => 'asc'],
            'defaultPageSize' => 25,
            'showAllTab' => false,
            'canAddViews' => false,
            'canFilter' => true,
            'canExportCsv' => false,
        ]);
        if (!empty($result['isCsvExport'])) {
            return $this->handleCsvExport($result, $csvExportService, 'report-forms');
        }

        $this->set([
            'data' => $result['data'],
            'gridState' => $result['gridState'],
            'columns' => $result['columnsMetadata'],
            'visibleColumns' => $result['visibleColumns'],
            'searchableColumns' => FormsGridColumns::getSearchableColumns(),
            'dropdownFilterColumns' => $result['dropdownFilterColumns'],
            'filterOptions' => $result['filterOptions'],
            'currentFilters' => $result['currentFilters'],
            'currentSearch' => $result['currentSearch'],
            'currentView' => $result['currentView'],
            'availableViews' => $result['availableViews'],
            'gridKey' => $result['gridKey'],
            'currentSort' => $result['currentSort'],
            'currentMember' => $result['currentMember'],
        ]);

        $this->viewBuilder()->setPlugin(null);
        $this->viewBuilder()->disableAutoLayout();
        $this->viewBuilder()->setTemplatePath('element');
        if ($this->request->getHeaderLine('Turbo-Frame') === 'report-forms-grid-table') {
            $this->set('tableFrameId', 'report-forms-grid-table');
            $this->viewBuilder()->setTemplate('dv_grid_table');
        } else {
            $this->set('frameId', 'report-forms-grid');
            $this->viewBuilder()->setTemplate('dv_grid_content');
        }
    }

    /**
     * Create a form with an empty draft.
     *
     * @return \Cake\Http\Response|null|void
     */
    public function add()
    {
        $versions = $this->versionService();
        $form = $this->Forms->newEmptyEntity();
        $user = $this->identity();
        $departments = $this->departmentOptions($user, 'canAdd');

        if ($this->request->is('post')) {
            $data = $this->detailsData();
            if (!$this->mayUseDepartment($user, $data['department_id'], 'canAdd')) {
                $form = $this->Forms->patchEntity($form, $data);
                $form->setError('department_id', [__('Choose a department whose forms you manage.')]);
            } else {
                $form = $versions->create($data);
                if (!$form->hasErrors() && !$form->isNew()) {
                    $this->Flash->success(__('The form was created. Add its questions on the Fields tab.'));

                    return $this->redirect(['action' => 'view', $form->id]);
                }
            }
            $this->Flash->error(__('The form could not be created. Check the highlighted fields.'));
        }

        $this->set(compact('form', 'departments'));
    }

    /**
     * Designer for one form.
     *
     * @param string|null $id Form id.
     */
    public function view(?string $id = null): void
    {
        $versions = $this->versionService();
        $form = $this->loadForm($id);
        $this->Authorization->authorize($form);

        $draft = $versions->draft($form);
        $current = $form->current_version;
        $schema = $draft?->schema ?? $current?->schema ?? FormVersionService::starterSchema();
        $canEdit = !$form->isRetired() && $this->Authorization->can($form, 'edit');

        $this->set([
            'form' => $form,
            'draft' => $draft,
            'schema' => $schema,
            'lockedKeys' => array_keys($versions->publishedTypes($form)),
            'versionList' => $versions->versions($form),
            'canEdit' => $canEdit,
            'canPublish' => !$form->isRetired() && $this->Authorization->can($form, 'publish'),
            'canRetire' => $form->hasPublishedVersion() && $this->Authorization->can($form, 'retire'),
            'canDelete' => !$form->hasPublishedVersion() && $this->Authorization->can($form, 'delete'),
            'typeLabels' => FormSchema::TYPE_LABELS,
            'designerChoices' => (new PickerOptions())->designerChoices(),
            'schedules' => $this->scheduleRows($form),
            'triggers' => $this->triggerRows($form),
            'dataSources' => $this->dataSourceCatalogue(),
            'sampleBranches' => (new PickerOptions())->branches(),
            'retentionSections' => $this->retentionSections($form),
            'canChangeRetention' => $this->Authorization->can($form, 'changeRetention'),
            'catalogSettings' => CatalogSettings::of($form),
            'catalogChoices' => $this->catalogChoices($this->liveSchema($form) ?? []),
            'designerState' => FormVersionService::tokenForDraft($form, $draft),
            'templateSource' => $this->templateSource($form),
        ]);
    }

    /**
     * The template a form started from and that template's newest version, when the library can be reached.
     *
     * @return array{id: string, from: int|null, newest: int|null}|null
     */
    private function templateSource(Form $form): ?array
    {
        if ($form->source_template_id === null) {
            return null;
        }
        $newest = null;
        try {
            $newest = (new TemplateLibrary())->versions([$form->source_template_id])[$form->source_template_id] ?? null;
        } catch (Throwable $e) {
            $this->log('Report template library unavailable: ' . $e->getMessage(), 'warning');
        }

        return [
            'id' => $form->source_template_id,
            'from' => $form->source_template_version === null ? null : (int)$form->source_template_version,
            'newest' => $newest,
        ];
    }

    /**
     * Save who files the form from File a report and who receives its reports (JSON). The settings take
     * effect straight away for reports filed from now on, and those reports are on the published version, so
     * the questions they name must be in that version. A form never published is checked against its draft,
     * and publishing checks the settings against the version being published.
     *
     * @param string|null $id Form id.
     */
    public function catalogSettings(?string $id = null): Response
    {
        $this->request->allowMethod(['post']);
        $form = $this->loadForm($id);
        $this->Authorization->authorize($form, 'edit');
        if ($form->isRetired()) {
            return $this->json(['errors' => [$this->problem(__('A retired form can\'t be edited.'))]], 422);
        }
        $posted = (array)($this->request->getData('settings') ?? []);
        $checker = new CatalogSettings();
        $versions = $this->versionService();
        try {
            // Checked and saved with the form locked, so the version these settings are checked against is
            // the one published when they are saved.
            $problems = $versions->withForm($form, function () use ($form, $posted, $checker, $versions): array {
                if ($form->isRetired()) {
                    return [$this->problem(__('A retired form can\'t be edited.'))];
                }
                $posted['confirmation_message'] = $form->confirmation_message;
                [$settings, $errors] = $checker->fromInput($posted, $versions->liveSchema($form));
                if ($errors === []) {
                    $form->patch($settings, ['guard' => false]);
                    $this->Forms->saveOrFail($form);

                    return [];
                }
                $problems = $this->catalogProblems($errors);
                $draft = $form->hasPublishedVersion() ? $versions->draft($form) : null;
                if ($draft !== null && $checker->fromInput($posted, (array)$draft->schema)[1] === []) {
                    $problems[] = $this->problem(__(
                        'These settings use a question that is only in the draft. They apply to reports on the '
                        . 'published version as soon as they are saved, so publish the draft first, then save '
                        . 'them.',
                    ));
                }

                return $problems;
            });
        } catch (FormVersionConflictException $e) {
            return $this->json(['errors' => [$this->problem($e->getMessage())]], 409);
        }
        if ($problems !== []) {
            return $this->json(['errors' => $problems], 422);
        }
        $settings = CatalogSettings::of($form);

        return $this->json([
            'saved' => true,
            'message' => $settings['catalog_enabled'] && !$form->hasPublishedVersion()
                ? __('Saved. The form is listed under File a report once a version is published.')
                : __('Saved.'),
            'settings' => $settings,
        ]);
    }

    /**
     * Routing tester: where a report about a branch would go with sample answers, using the settings on the
     * tab (saved or not). Nothing is saved or sent.
     *
     * @param string|null $id Form id.
     */
    public function routingTest(?string $id = null): void
    {
        $this->request->allowMethod(['post']);
        $form = $this->loadForm($id);
        $this->Authorization->authorize($form, 'view');
        $schema = $this->liveSchema($form);
        [$settings, $errors] = (new CatalogSettings())->fromInput(
            (array)($this->request->getData('settings') ?? []),
            $schema,
        );
        $branchId = (string)$this->request->getData('branch_id');
        $officeId = (string)$this->request->getData('office_id');
        $answers = (new AnswerValidator())->check(
            $schema ?? [],
            (array)($this->request->getData('answers') ?? []),
            false,
        )['answers'];

        $probe = new Form([
            'anchor' => $settings['anchor'],
            'route_to' => $settings['route_to'],
            'extra_recipients' => $settings['extra_recipients'],
        ], ['guard' => false]);
        $seat = ctype_digit($branchId) && ctype_digit($officeId) && ($settings['anchor']['type'] ?? null) === 'office'
            ? ['office_id' => (int)$officeId, 'branch_id' => (int)$branchId]
            : null;
        $preview = ctype_digit($branchId)
            ? (new ReportRecipients())->previewAt($probe, (int)$branchId, $answers, $seat)
            : ['owner' => null, 'recipients' => []];

        $this->viewBuilder()->setClassName('Ajax');
        $this->set([
            'owner' => $preview['owner'],
            'recipients' => $preview['recipients'],
            'forDesigner' => true,
            'settingErrors' => $this->catalogProblems($errors),
        ]);
        $this->render('/element/recipient_preview');
    }

    /**
     * Save the message filers see after submitting, which is also put in their email.
     *
     * @param string|null $id Form id.
     */
    public function confirmation(?string $id = null): ?Response
    {
        $this->request->allowMethod(['post']);
        $form = $this->loadForm($id);
        $this->Authorization->authorize($form, 'edit');
        $settings = CatalogSettings::of($form);
        $settings['confirmation_message'] = (string)$this->request->getData('confirmation_message');
        [$clean, $errors] = (new CatalogSettings())->fromInput($settings, null);
        if (isset($errors['confirmation_message']) || $form->isRetired()) {
            $this->Flash->error($form->isRetired()
                ? __('A retired form can\'t be edited.')
                : implode(' ', $errors['confirmation_message']));
        } else {
            $form->patch(['confirmation_message' => $clean['confirmation_message']], ['guard' => false]);
            $this->Forms->saveOrFail($form);
            $this->Flash->success(__('The confirmation message was saved.'));
        }

        return $this->redirect($this->viewUrl($form, 'confirmation'));
    }

    /**
     * Change how long reports of the form are kept. When the change would remove data from reports already
     * filed, the counts are shown first and the change is saved only once confirmed.
     *
     * @param string|null $id Form id.
     * @return \Cake\Http\Response|null|void
     */
    public function retention(?string $id = null)
    {
        $this->request->allowMethod(['post', 'put']);
        $form = $this->loadForm($id);
        $this->Authorization->authorize($form, 'changeRetention');
        try {
            return $this->versionService()->withForm($form, fn() => $this->saveRetention($form));
        } catch (FormVersionConflictException $e) {
            $this->Flash->error($e->getMessage());

            return $this->redirect(['action' => 'index']);
        }
    }

    /**
     * Recheck the current policy and its impact under the same form lock as the save.
     */
    private function saveRetention(Form $form): ?Response
    {
        $sections = $this->retentionSections($form);
        $data = (array)$this->request->getData();
        [$policy, $errors] = RetentionService::fromInput($data, $sections);
        $affected = null;
        $confirmationToken = null;
        if ($errors === []) {
            $affected = (new RetentionService())->affected($form, $policy);
            $confirmationToken = StateToken::of(
                'retention',
                $this->identity()->getIdentifier(),
                $form->id,
                $form->retention,
                $policy,
                $affected,
            );
            $confirmed = $this->request->getData('confirmed');
            if ($affected['total'] === 0 || (is_string($confirmed) && hash_equals($confirmationToken, $confirmed))) {
                $form->patch(['retention' => $policy], ['guard' => false]);
                $this->Forms->saveOrFail($form);
                $this->Flash->success($affected['total'] === 0
                    ? __('The retention policy was saved.')
                    : __n(
                        'The retention policy was saved. Data is removed from {0} report within the hour.',
                        'The retention policy was saved. Data is removed from {0} reports within the hour.',
                        $affected['total'],
                        $affected['total'],
                    ));

                return $this->redirect(['action' => 'view', $form->id, '#' => 'nav-retention']);
            }
        }

        $this->set([
            'form' => $form,
            'retentionSections' => $sections,
            'values' => ['report' => (string)($data['report'] ?? ''), 'sections' => (array)($data['sections'] ?? [])],
            'errors' => $errors,
            'affected' => $affected,
            'confirmationToken' => $confirmationToken,
        ]);

        return null;
    }

    /**
     * Data blocks of the posted schema filled in for a chosen branch, as a sample. Nothing is saved.
     *
     * Uses the office of the form's first schedule and the period that schedule has open now, or last
     * calendar month when the form has no schedule yet.
     *
     * @param string|null $id Form id.
     */
    public function blockSample(?string $id = null): void
    {
        $this->request->allowMethod(['post']);
        $form = $this->loadForm($id);
        $this->Authorization->authorize($form, 'view');
        $schema = $this->schemaFromRequest();
        $branchId = (int)$this->request->getData('branch_id');
        $problems = (new FormSchemaValidator())->validate($schema);
        $blocks = [];
        $fields = DataBlocks::fieldsOf($schema);
        if ($problems === [] && $branchId > 0 && $fields !== []) {
            $schedule = $this->fetchTable('Reports.Schedules')->find()
                ->where(['Schedules.form_id' => $form->id])
                ->orderBy(['Schedules.id' => 'ASC'])
                ->first();
            $periods = new ReportPeriods();
            $period = $schedule !== null ? $periods->latestOpened($schedule) : null;
            $lastMonth = new Date('first day of last month');
            $obligation = new Obligation([
                'office_id' => $schedule?->office_id ?? 0,
                'branch_id' => $branchId,
                'period_start' => $period['period_start'] ?? $lastMonth,
                'period_end' => $period['period_end'] ?? $lastMonth->addMonths(1)->subDays(1),
                'due_at' => $period['due_at'] ?? DateTime::now(),
            ], ['guard' => false]);
            $user = $this->identity();
            $resolver = new DataBlocks();
            $context = $resolver->context($obligation, (int)$user->getIdentifier());
            foreach ($fields as $key => $field) {
                $blocks[$key] = $resolver->live($field, $context, $user);
            }
        }

        $this->viewBuilder()->disableAutoLayout();
        $this->set(compact('form', 'problems', 'fields', 'blocks', 'branchId'));
    }

    /**
     * Change the form's name, description, category or department.
     *
     * @param string|null $id Form id.
     * @return \Cake\Http\Response|null|void
     */
    public function edit(?string $id = null)
    {
        $form = $this->loadForm($id);
        $this->Authorization->authorize($form);
        $user = $this->identity();
        $departments = $this->departmentOptions($user, 'canEdit');
        if ($form->department_id !== null && !isset($departments[$form->department_id])) {
            $departments[$form->department_id] = (string)$form->department?->name;
        }

        if ($this->request->is(['post', 'put', 'patch'])) {
            $data = $this->detailsData();
            $form = $this->Forms->patchEntity($form, $data);
            $departmentChanged = $form->isDirty('department_id');
            if ($departmentChanged && !$this->mayUseDepartment($user, $data['department_id'], 'canEdit')) {
                $form->setError('department_id', [__('Choose a department whose forms you manage.')]);
            } elseif ($this->Forms->save($form)) {
                $this->Flash->success(__('The form details were saved.'));

                return $this->redirect(['action' => 'view', $form->id]);
            }
            $this->Flash->error(__('The form details could not be saved. Check the highlighted fields.'));
        }

        $this->set(compact('form', 'departments'));
    }

    /**
     * Save the draft schema (JSON).
     *
     * @param string|null $id Form id.
     */
    public function saveDraft(?string $id = null): Response
    {
        $versions = $this->versionService();
        $this->request->allowMethod(['post']);
        $form = $this->loadForm($id);
        $this->Authorization->authorize($form, 'edit');
        if ($form->isRetired()) {
            return $this->json(['errors' => [$this->problem(__('A retired form can\'t be edited.'))]], 422);
        }

        try {
            $saved = $versions->saveDraftWithState($form, $this->schemaFromRequest(), $this->postedState());
        } catch (FormVersionConflictException $e) {
            return $this->conflict($versions, $form, $e);
        }
        if ($saved['errors'] !== []) {
            return $this->json(['errors' => $saved['errors']], 422);
        }

        return $this->json([
            'saved' => true,
            'message' => __('Draft saved.'),
            'state' => $saved['state'],
        ]);
    }

    /**
     * Save the draft when a schema is sent, then publish it (JSON).
     *
     * @param string|null $id Form id.
     */
    public function publish(?string $id = null): Response
    {
        $versions = $this->versionService();
        $this->request->allowMethod(['post']);
        $form = $this->loadForm($id);
        $this->Authorization->authorize($form, 'publish');
        $this->Authorization->authorize($form, 'edit');

        $state = $this->postedState();
        $summary = $this->request->getData('change_summary');
        try {
            if ($this->request->getData('schema') !== null) {
                if ($form->isRetired()) {
                    return $this->json(
                        ['errors' => [$this->problem(__('A retired form can\'t be published.'))]],
                        422,
                    );
                }
                $saved = $versions->saveDraftWithState($form, $this->schemaFromRequest(), $state);
                if ($saved['errors'] !== []) {
                    return $this->json(['errors' => $saved['errors']], 422);
                }
                // What was just saved is what gets published, or nothing is.
                $state = $saved['state'];
            }
            $errors = $versions->publish(
                $form,
                is_string($summary) ? mb_substr($summary, 0, 2000) : null,
                (int)$this->identity()->getIdentifier(),
                $state,
            );
        } catch (FormVersionConflictException $e) {
            return $this->conflict($versions, $form, $e);
        }
        if ($errors !== []) {
            // The draft may have been saved even though it can't be published yet.
            return $this->json(['errors' => $errors, 'state' => $state], 422);
        }
        $this->Flash->success(__('The form was published.'));

        return $this->json([
            'published' => true,
            'redirect' => $this->viewUrl($form, 'versions'),
        ]);
    }

    /**
     * Throw away the draft of a published form.
     *
     * @param string|null $id Form id.
     */
    public function discardDraft(?string $id = null): ?Response
    {
        $versions = $this->versionService();
        $this->request->allowMethod(['post']);
        $form = $this->loadForm($id);
        $this->Authorization->authorize($form, 'edit');
        try {
            $discarded = $versions->discardDraft($form, $this->postedState());
        } catch (FormVersionConflictException $e) {
            $this->Flash->error($e->getMessage());

            return $this->redirect($this->Forms->exists(['id' => $form->id])
                ? $this->viewUrl($form, 'versions') : ['action' => 'index']);
        }
        if ($discarded) {
            $this->Flash->success(__('The draft was discarded.'));
        } else {
            $this->Flash->error(__('There is no draft to discard, or the form has never been published.'));
        }

        return $this->redirect($this->viewUrl($form, 'versions'));
    }

    /**
     * Stop new reports on this form. Its versions and history are kept.
     *
     * @param string|null $id Form id.
     */
    public function retire(?string $id = null): ?Response
    {
        $versions = $this->versionService();

        return $this->changeRetirement($versions, $id, true);
    }

    /**
     * Allow new reports on a retired form again.
     *
     * @param string|null $id Form id.
     */
    public function restore(?string $id = null): ?Response
    {
        $versions = $this->versionService();

        return $this->changeRetirement($versions, $id, false);
    }

    /**
     * Delete a form that has never been published.
     *
     * @param string|null $id Form id.
     */
    public function delete(?string $id = null): ?Response
    {
        $versions = $this->versionService();
        $this->request->allowMethod(['post', 'delete']);
        $form = $this->loadForm($id);
        $this->Authorization->authorize($form);
        try {
            $deleted = $versions->deleteUnpublished($form, $this->postedState());
        } catch (FormVersionConflictException $e) {
            $this->Flash->error($e->getMessage());

            return $this->redirect($this->Forms->exists(['id' => $form->id])
                ? $this->viewUrl($form, 'versions') : ['action' => 'index']);
        }
        if ($deleted) {
            $this->Flash->success(__('The form was deleted.'));

            return $this->redirect(['action' => 'index']);
        }
        $this->Flash->error(__('A published form can\'t be deleted. Retire it instead.'));

        return $this->redirect($this->viewUrl($form, 'versions'));
    }

    /**
     * Render the posted schema as a filer would see it. Nothing is saved.
     *
     * @param string|null $id Form id.
     */
    public function preview(?string $id = null): void
    {
        $pickers = new PickerOptions();
        $this->request->allowMethod(['post']);
        $form = $this->loadForm($id);
        $this->Authorization->authorize($form, 'view');
        $schema = $this->schemaFromRequest();
        $errors = (new FormSchemaValidator())->validate($schema);

        $this->viewBuilder()->disableAutoLayout();
        $this->set([
            'form' => $form,
            'schema' => $schema,
            'problems' => $errors,
            'pickerChoices' => $errors === [] ? $pickers->forSchema($schema) : [],
        ]);
    }

    /**
     * Field-by-field changes between two versions.
     *
     * @param string|null $id Form id.
     */
    public function compare(?string $id = null): void
    {
        $versions = $this->versionService();
        $form = $this->loadForm($id);
        $this->Authorization->authorize($form, 'view');
        $byNumber = [];
        foreach ($versions->versions($form) as $version) {
            $byNumber[$version->version] = $version;
        }
        $to = (int)$this->request->getQuery('to', (string)max(array_keys($byNumber) ?: [0]));
        $from = (int)$this->request->getQuery('from', (string)($to - 1));
        $older = $byNumber[$from] ?? null;
        $newer = $byNumber[$to] ?? null;
        $changes = $newer === null
            ? []
            : FormVersionService::compare((array)($older?->schema ?? ['sections' => []]), (array)$newer->schema);

        $this->set(compact('form', 'older', 'newer', 'changes', 'byNumber'));
    }

    /**
     * Gathering search for gathering pickers in the preview.
     *
     * @param string|null $id Form id.
     */
    public function gatherings(?string $id = null): void
    {
        $pickers = new PickerOptions();
        $this->request->allowMethod(['get']);
        $form = $this->loadForm($id);
        $this->Authorization->authorize($form, 'view');
        $this->viewBuilder()->setClassName('Ajax');
        $this->set('gatherings', $pickers->searchGatherings((string)$this->request->getQuery('q', '')));
    }

    /**
     * Retire or restore.
     */
    private function changeRetirement(FormVersionService $versions, ?string $id, bool $retire): ?Response
    {
        $this->request->allowMethod(['post']);
        $form = $this->loadForm($id);
        $this->Authorization->authorize($form, 'retire');
        if (!$form->hasPublishedVersion()) {
            $this->Flash->error(__('Only a published form can be retired. Delete an unpublished form instead.'));
        } else {
            $versions->setRetired($form, $retire);
            $this->Flash->success($retire
                ? __('The form was retired. Its reports and versions are kept.')
                : __('The form was restored.'));
        }

        return $this->redirect($this->viewUrl($form, 'versions'));
    }

    /**
     * Data block sources for the designer: what each shows and the settings it takes.
     *
     * @return array<string, mixed>
     */
    private function dataSourceCatalogue(): array
    {
        $catalogue = new ReportDataSources();
        $pairs = fn(array $list): array => array_map(fn($k, $v) => [$k, __($v)], array_keys($list), $list);
        $sources = [];
        foreach (ReportDataSources::SOURCES as $key => $source) {
            $sources[$key] = [
                'label' => __($source['label']),
                'available' => $catalogue->available($key),
                'scoped' => $source['scoped'],
                'scopes' => $pairs(ReportDataSources::scopesFor($key)),
                'periodic' => $source['periodic'],
                'columns' => $pairs($source['columns']),
                'summary' => $pairs($source['summary']),
                'with' => array_map(fn($w) => [$w, __(ucfirst($w))], $source['with']),
                'filters' => $source['filters'],
            ];
        }
        $options = new PickerOptions();
        $list = fn(string $table): array => $this->fetchTable($table)->find()
            ->select(['id', 'name'])
            ->orderBy(['name' => 'ASC'])
            ->enableHydration(false)
            ->all()
            ->map(fn($row) => [(int)$row['id'], (string)$row['name']])
            ->toList();

        return [
            'sources' => $sources,
            'scopes' => $pairs(ReportDataSources::SCOPES),
            'periods' => $pairs(ReportDataSources::PERIODS),
            'choices' => [
                'gathering_types' => $list('GatheringTypes'),
                'activities' => $list('Activities.Activities'),
                'award_domains' => $list('Awards.Domains'),
                'offices' => array_map(fn($k, $v) => [$k, $v], array_keys($options->offices()), $options->offices()),
                'departments' => $list('Officers.Departments'),
                'forms' => $list('Reports.Forms'),
            ],
        ];
    }

    /**
     * The form's gathering triggers with the names the "After gatherings" tab shows.
     *
     * @return list<array{trigger: \Reports\Model\Entity\Trigger, activities: list<string>, types: list<string>, excluded: list<string>, defaults: list<string>, map: array<string, list<string>>, counts: array<string, int>}>
     */
    private function triggerRows(Form $form): array
    {
        $triggers = $this->fetchTable('Reports.Triggers')->find()
            ->where(['Triggers.form_id' => $form->id])
            ->orderBy(['Triggers.id' => 'ASC'])
            ->all()
            ->toList();
        if ($triggers === []) {
            return [];
        }
        $names = fn(string $table): array => $this->fetchTable($table)->find('list', keyField: 'id', valueField: 'name')
            ->toArray();
        $activities = $names('GatheringActivities');
        $offices = $names('Officers.Offices');
        $types = $names('GatheringTypes');
        $pick = fn(array $ids, array $from): array => array_values(array_filter(array_map(
            fn(int $id): ?string => $from[$id] ?? null,
            $ids,
        )));
        $counts = [];
        $rows = $this->fetchTable('Reports.Obligations')->find()
            ->select(['trigger_id', 'status', 'n' => 'COUNT(*)'])
            ->where(['Obligations.trigger_id IN' => array_map(fn($t) => (int)$t->id, $triggers)])
            ->groupBy(['trigger_id', 'status'])
            ->enableHydration(false)
            ->all();
        foreach ($rows as $row) {
            $counts[(int)$row['trigger_id']][(string)$row['status']] = (int)$row['n'];
        }
        $result = [];
        foreach ($triggers as $trigger) {
            $map = [];
            foreach ((array)($trigger->config['office_map'] ?? []) as $activityId => $officeIds) {
                $name = (string)($activities[(int)$activityId] ?? $activityId);
                $map[$name] = $pick(Trigger::ids($officeIds), $offices);
            }
            $result[] = [
                'trigger' => $trigger,
                'activities' => $pick($trigger->activityIds(), $activities),
                'types' => $trigger->activityTypes(),
                'excluded' => $pick($trigger->excludedGatheringTypeIds(), $types),
                'defaults' => $pick($trigger->defaultOfficeIds(), $offices),
                'map' => $map,
                'counts' => $counts[(int)$trigger->id] ?? [],
            ];
        }

        return $result;
    }

    /**
     * The form's schedules, each with the report it would open now.
     *
     * @return list<array{schedule: \Reports\Model\Entity\Schedule, current: array<string, mixed>|null}>
     */
    private function scheduleRows(Form $form): array
    {
        $periods = new ReportPeriods();
        $coverage = new ScheduleCoverage();
        $today = $periods->localDate(DateTime::now());
        $rows = [];
        $schedules = $this->fetchTable('Reports.Schedules')->find()
            ->contain(['Offices', 'Exemptions' => ['Branches', 'sort' => ['Branches.name' => 'ASC']]])
            ->where(['Schedules.form_id' => $form->id])
            ->orderBy(['Offices.name' => 'ASC'])
            ->all();
        foreach ($schedules as $schedule) {
            $upcoming = $periods->upcoming($schedule, 6);
            $branchIds = $coverage->branches($schedule, $today);
            $branchNames = $branchIds === [] ? [] : $this->fetchTable('Branches')->find('list')
                ->where(['id IN' => $branchIds])
                ->orderBy(['name' => 'ASC'])
                ->toArray();
            $lastEnd = $upcoming === [] ? null : end($upcoming)['period_end'];
            $rows[] = [
                'schedule' => $schedule,
                'current' => $periods->latestOpened($schedule),
                'upcoming' => $upcoming,
                'branches' => array_values($branchNames),
                // Warrant periods are entered by hand; warn when none reaches about a year ahead.
                'warrantGap' => $schedule->cadence === Schedule::PER_WARRANT_PERIOD
                    && ($lastEnd === null || $lastEnd < $today->addMonths(12)),
            ];
        }

        return $rows;
    }

    /**
     * Sections that can have their own retention period: every section key in any version of the form,
     * titled from the newest version that has it.
     *
     * @return array<string, string>
     */
    private function retentionSections(Form $form): array
    {
        $versions = $this->fetchTable('Reports.FormVersions')->find()
            ->select(['id', 'schema'])
            ->where(['FormVersions.form_id' => $form->id])
            ->orderBy(['FormVersions.id' => 'DESC'])
            ->all();
        $sections = [];
        foreach ($versions as $version) {
            foreach ((array)($version->schema['sections'] ?? []) as $section) {
                $key = is_array($section) ? ($section['key'] ?? null) : null;
                if (is_string($key) && !isset($sections[$key])) {
                    $sections[$key] = trim((string)($section['title'] ?? '')) ?: $key;
                }
            }
        }

        return $sections;
    }

    /**
     * Load a form with its department and current version.
     */
    private function loadForm(?string $id): Form
    {
        if ($id === null || !ctype_digit($id)) {
            throw new BadRequestException();
        }

        return $this->Forms->get((int)$id, contain: ['Departments', 'CurrentVersions']);
    }

    /**
     * The decoded schema in the request body.
     *
     * @return array<string, mixed>
     */
    private function schemaFromRequest(): array
    {
        $schema = $this->request->getData('schema');
        if (is_string($schema)) {
            try {
                $schema = json_decode($schema, true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new BadRequestException(__('The form could not be read.'));
            }
        }
        if (!is_array($schema)) {
            throw new BadRequestException(__('The form could not be read.'));
        }

        return $schema;
    }

    /**
     * Details fields from the request, with the department as an id or null.
     *
     * @return array{name: mixed, description: mixed, category: mixed, department_id: int|null}
     */
    private function detailsData(): array
    {
        $department = $this->request->getData('department_id');

        return [
            'name' => $this->request->getData('name'),
            'description' => $this->request->getData('description'),
            'category' => $this->request->getData('category'),
            'department_id' => is_numeric($department) ? (int)$department : null,
        ];
    }

    /**
     * Departments the member may give a form, by id.
     *
     * @return array<int, string>
     */
    private function departmentOptions(KmpIdentityInterface $user, string $method): array
    {
        $policy = new FormPolicy();
        $options = [];
        $departments = $this->fetchTable('Officers.Departments')->find()
            ->select(['id', 'name'])
            ->orderBy(['name' => 'ASC'])
            ->all();
        foreach ($departments as $department) {
            if ($policy->canUseDepartment($user, (int)$department->id, $method)) {
                $options[(int)$department->id] = (string)$department->name;
            }
        }

        return $options;
    }

    /**
     * Whether the member may give a form this department.
     */
    private function mayUseDepartment(KmpIdentityInterface $user, ?int $departmentId, string $method): bool
    {
        return (new FormPolicy())->canUseDepartment($user, $departmentId, $method);
    }

    /**
     * The signed-in member.
     */
    private function identity(): KmpIdentityInterface
    {
        $identity = $this->request->getAttribute('identity');
        if (!$identity instanceof KmpIdentityInterface) {
            throw new InvalidArgumentException('A signed-in member is required.');
        }

        return $identity;
    }

    /**
     * The schema who-files-and-who-receives settings are checked against. The settings apply to reports
     * filed from the moment they are saved, and those reports are on the published version, so that is the
     * one; a form never published has only its draft.
     *
     * @return array<string, mixed>|null
     */
    private function liveSchema(Form $form): ?array
    {
        return $this->versionService()->liveSchema($form);
    }

    /**
     * Tell the designer their change was refused because the form's versions changed, with the state to send
     * if they decide to save over it (HTTP 409).
     */
    private function conflict(FormVersionService $versions, Form $form, FormVersionConflictException $e): Response
    {
        return $this->json([
            'conflict' => true,
            'message' => $e->getMessage(),
            'published' => (int)$form->current_version_id,
            'state' => $versions->stateToken($form),
        ], 409);
    }

    /**
     * Catalog setting problems in the designer's error shape.
     *
     * @param array<string, list<string>> $errors Problems by setting.
     * @return list<array{path: string, key: string|null, message: string}>
     */
    private function catalogProblems(array $errors): array
    {
        $problems = [];
        foreach ($errors as $setting => $messages) {
            foreach ($messages as $message) {
                $problems[] = ['path' => 'catalog.' . $setting, 'key' => null, 'message' => $message];
            }
        }

        return $problems;
    }

    /**
     * Choices the Who files and who receives tab offers, and the questions it can follow.
     *
     * @param array<string, mixed> $schema The newest schema.
     * @return array<string, mixed>
     */
    private function catalogChoices(array $schema): array
    {
        $pairs = fn(array $labels): array => array_map(fn($k, $v) => [$k, __($v)], array_keys($labels), $labels);
        $list = fn(string $table): array => $this->fetchTable($table)->find()
            ->select(['id', 'name'])
            ->orderBy(['name' => 'ASC'])
            ->enableHydration(false)
            ->all()
            ->map(fn($row) => [(int)$row['id'], (string)$row['name']])
            ->toList();
        $questions = [];
        foreach (FormSchema::fields($schema) as $entry) {
            $field = $entry['field'];
            $type = (string)($field['type'] ?? '');
            if (!is_string($field['key'] ?? null) || !FormSchema::isInput($type) || $type === 'data_block') {
                continue;
            }
            $questions[] = [
                'key' => $field['key'],
                'label' => trim((string)($field['label'] ?? $field['statement'] ?? '')) ?: $field['key'],
                'type' => $type,
                'options' => $type === 'yes_no'
                    ? [['yes', __('Yes')], ['no', __('No')]]
                    : array_map(
                        fn($option) => [(string)$option, (string)$option],
                        array_values(array_filter((array)($field['options'] ?? []), 'is_string')),
                    ),
            ];
        }

        return [
            'offices' => $list('Officers.Offices'),
            'departments' => $list('Officers.Departments'),
            'activities' => $list('Activities.Activities'),
            'activity_groups' => $list('Activities.ActivityGroups'),
            'gathering_activities' => $list('GatheringActivities'),
            'branches' => $list('Branches'),
            'branch_types' => CatalogSettings::branchTypes(),
            'rules' => $pairs(CatalogSettings::RULES),
            'anchors' => $pairs(CatalogSettings::ANCHORS),
            'routes' => $pairs(CatalogSettings::ROUTES),
            'branch_resolutions' => $pairs(CatalogSettings::BRANCH_RESOLUTIONS),
            'questions' => $questions,
        ];
    }

    /**
     * Designer URL, optionally opening a tab.
     */
    private function viewUrl(Form $form, ?string $tab = null): string
    {
        $url = ['action' => 'view', $form->id];
        if ($tab !== null) {
            $url['?'] = ['tab' => $tab];
        }

        return Router::url($url);
    }

    /**
     * One problem in the validator's shape.
     *
     * @return array{path: string, key: null, message: string}
     */
    private function problem(string $message): array
    {
        return ['path' => 'sections', 'key' => null, 'message' => $message];
    }

    /**
     * Version workflow for this request.
     */
    private function versionService(): FormVersionService
    {
        return $this->versionService ??= new FormVersionService();
    }

    /**
     * JSON response.
     *
     * @param array<string, mixed> $body Response body.
     */
    private function json(array $body, int $status = 200): Response
    {
        return $this->response
            ->withStatus($status)
            ->withType('application/json')
            ->withStringBody((string)json_encode($body));
    }
}
