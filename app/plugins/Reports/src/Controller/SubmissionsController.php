<?php
declare(strict_types=1);

namespace Reports\Controller;

use App\Controller\DataverseGridTrait;
use App\KMP\KmpIdentityInterface;
use App\Services\CsvExportService;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Response;
use Cake\I18n\DateTime;
use Cake\ORM\Query\SelectQuery;
use Cake\Routing\Router;
use Cake\Utility\Text;
use InvalidArgumentException;
use Reports\KMP\GridColumns\SubmissionsGridColumns;
use Reports\Model\Entity\Form;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Submission;
use Reports\Services\AnswerValidator;
use Reports\Services\DataBlocks;
use Reports\Services\DataBlockSnapshot;
use Reports\Services\FilingRules;
use Reports\Services\PickerOptions;
use Reports\Services\ReportEligibilityService;
use Reports\Services\ReportNotifier;
use Reports\Services\ReportPeriods;
use Reports\Services\ReportRecipients;
use Reports\Services\ReportRouting;
use Reports\Services\ReportTodos;
use Reports\Services\RetentionService;
use Reports\Services\SubmissionAnswerExport;
use Reports\Services\SubmissionAnswers;
use Reports\Services\SubmissionService;

/**
 * Filing and reading reports: "My reports", File a report (the catalog), the filing pages (draft and submit),
 * the report page (with return and mark reviewed), and the list of reports a member can read.
 *
 * @property \Reports\Model\Table\SubmissionsTable $Submissions
 */
class SubmissionsController extends AppController
{
    use DataverseGridTrait;

    /**
     * Reports the member can file now, and the ones they filed recently.
     */
    public function mine(): void
    {
        $this->Authorization->skipAuthorization();
        $user = $this->identity();
        $fileable = (new ReportEligibilityService())->fileable($user);
        $obligationIds = array_map(fn(array $row) => $row['obligation']->id, $fileable);
        $recent = $this->Submissions->find()
            ->contain(['Forms', 'Offices', 'Branches'])
            ->where([
                'Submissions.submitted_by_member_id' => $user->getIdentifier(),
                'Submissions.status' => Submission::STATUS_SUBMITTED,
            ])
            ->orderBy(['Submissions.submitted_at' => 'DESC'])
            ->limit(20)
            ->all()
            ->filter(fn(Submission $s) => !in_array($s->obligation_id, $obligationIds, true))
            ->toList();

        $this->set([
            'fileable' => $fileable,
            'started' => $this->startedCatalogReports($user),
            'hasCatalog' => (new FilingRules())->catalogFor($user) !== [],
            'recent' => $recent,
            'periods' => new ReportPeriods(),
            'now' => DateTime::now(),
        ]);
    }

    /**
     * Submitted reports the member can read, as a grid.
     */
    public function index(): void
    {
        $this->authorizeCurrentUrl();
        $forms = $this->fetchTable('Reports.Forms')->find('list')
            ->where(['Forms.id IN' => $this->readableQuery()->select(['Submissions.form_id'])->distinct()])
            ->orderBy(['Forms.name' => 'ASC'])
            ->toArray();
        $this->set('exportForms', $forms);
    }

    /**
     * Grid rows for the reports list.
     *
     * @param \App\Services\CsvExportService $csvExportService CSV export.
     * @return \Cake\Http\Response|null|void
     */
    public function gridData(CsvExportService $csvExportService)
    {
        $this->authorizeCurrentUrl();
        $query = $this->readableQuery('gridData')->contain([
            'Forms',
            'Offices',
            'Branches',
            'SubmittedBy' => ['fields' => ['id', 'sca_name']],
            'Obligations' => ['fields' => ['id', 'due_at']],
        ]);
        $result = $this->processDataverseGrid([
            'gridKey' => 'Reports.Submissions.index.main',
            'gridColumnsClass' => SubmissionsGridColumns::class,
            'baseQuery' => $query,
            'tableName' => 'Submissions',
            'defaultSort' => ['Submissions.submitted_at' => 'desc'],
            'defaultPageSize' => 25,
            'showAllTab' => true,
            'canAddViews' => true,
            'canFilter' => true,
            'canExportCsv' => true,
        ]);
        if (!empty($result['isCsvExport'])) {
            return $this->handleCsvExport(
                $result,
                $csvExportService,
                'reports',
                'Reports.Submissions',
                $result['query']->all(),
            );
        }
        $this->renderDataverseGridResponse($result, 'reports-grid');
    }

    /**
     * Answers of one form's submitted reports as CSV, without sensitive answers.
     *
     * @param \App\Services\CsvExportService $csvExportService CSV export.
     */
    public function exportAnswers(CsvExportService $csvExportService): Response
    {
        $this->authorizeCurrentUrl();
        $formId = (string)$this->request->getQuery('form_id');
        if (!ctype_digit($formId)) {
            throw new BadRequestException();
        }
        $form = $this->fetchTable('Reports.Forms')->get((int)$formId);
        $submissions = $this->readableQuery('exportAnswers')
            ->contain([
                'Offices',
                'Branches',
                'SubmittedBy' => ['fields' => ['id', 'sca_name']],
                'Obligations' => ['fields' => ['id', 'due_at']],
            ])
            ->where(['Submissions.form_id' => $form->id])
            ->orderBy(['Submissions.submitted_at' => 'ASC', 'Submissions.id' => 'ASC'])
            ->all()
            ->toList();
        $rows = (new SubmissionAnswerExport())->rows($submissions);

        return $csvExportService->outputCsv(
            $rows,
            Text::slug(strtolower((string)$form->name)) . '-answers-' . date('Y-m-d') . '.csv',
        );
    }

    /**
     * Fill in, save and submit the report for one obligation.
     *
     * @param string|null $obligationId Obligation id.
     * @return \Cake\Http\Response|null|void
     */
    public function file(?string $obligationId = null)
    {
        $obligation = $this->loadObligation($obligationId);
        $this->Authorization->authorize($obligation, 'file');
        $user = $this->identity();
        $capacity = (new ReportEligibilityService())->capacityFor($user, $obligation);
        if ($capacity === null) {
            throw new ForbiddenException(__('You can\'t file this report.'));
        }
        $service = new SubmissionService(null, new DataBlockSnapshot(), new ReportTodos(), new ReportNotifier());
        $submission = $service->forObligation($obligation);
        if (!$submission->isEditable()) {
            return $this->redirect(['action' => 'view', $submission->id]);
        }

        $errors = [];
        $done = $this->processFiling($service, $submission, $capacity, ['action' => 'file', $obligation->id], $errors);
        if ($done !== null) {
            return $done;
        }

        $schema = $service->schemaOf($submission);
        $this->set($this->fillingVars($submission, $schema, $errors) + [
            'obligation' => $obligation,
            'capacity' => $capacity,
            'blocks' => (new DataBlocks())->resolveAll($schema, $obligation, $user),
            'dueOn' => (new ReportPeriods())->localDate($obligation->due_at),
        ]);
    }

    /**
     * File a report: catalog forms the member may file now, and catalog reports they have started.
     */
    public function catalog(): void
    {
        $this->authorizeCurrentUrl();
        $user = $this->identity();
        $catalog = (new FilingRules())->catalogFor($user);
        $choices = [];
        foreach ($catalog as $row) {
            $choices[(int)$row['form']->id] = $this->startChoice($row['form']);
        }

        $this->set([
            'catalog' => $catalog,
            'choices' => $choices,
            'started' => $this->startedCatalogReports($user),
        ]);
    }

    /**
     * Start a catalog report. When the form asks, the filer first chooses the office they file as, the gathering
     * or the branch the report is about; then a draft is created and opened.
     *
     * @param string|null $formId Form id.
     * @return \Cake\Http\Response|null|void
     */
    public function start(?string $formId = null)
    {
        $this->authorizeCurrentUrl();
        if ($formId === null || !ctype_digit($formId)) {
            throw new BadRequestException();
        }
        $form = $this->fetchTable('Reports.Forms')->get((int)$formId);
        $user = $this->identity();
        $rules = new FilingRules();
        $capacity = $rules->capacityFor($user, $form);
        if ($capacity === null) {
            throw new ForbiddenException(__('You can\'t file this report.'));
        }
        $choice = $this->startChoice($form);
        $seats = $choice === 'office' ? $this->seatOptions($rules->officeSeats($user, $form)) : [];
        $branches = $choice === 'branch' ? (new PickerOptions())->branches() : [];
        $homeBranch = $user->getAsMember()->branch_id;
        $error = null;

        if ($this->request->is('post')) {
            $anchor = [];
            if ($choice === 'office') {
                $picked = (string)$this->request->getData('seat');
                if (isset($seats[$picked])) {
                    [$officeId, $branchId] = array_map('intval', explode(':', $picked));
                    $anchor['seat'] = ['office_id' => $officeId, 'branch_id' => $branchId];
                } else {
                    $error = __('Choose the office you are filing as.');
                }
            } elseif ($choice === 'gathering') {
                $picked = (string)$this->request->getData('gathering_id');
                if (ctype_digit($picked) && $this->fetchTable('Gatherings')->exists(['id' => (int)$picked])) {
                    $anchor['gathering_id'] = (int)$picked;
                } else {
                    $error = __('Choose the gathering the report is about.');
                }
            } elseif ($choice === 'branch') {
                $picked = (string)$this->request->getData('branch_id');
                if (ctype_digit($picked) && isset($branches[(int)$picked])) {
                    $anchor['anchor_branch_id'] = (int)$picked;
                } else {
                    $error = __('Choose the branch the report is about.');
                }
            }
            if ($error === null) {
                $submission = (new SubmissionService())->startCatalog($form, $user, $anchor);

                return $this->redirect(['action' => 'fill', $submission->id]);
            }
            $this->Flash->error($error);
        }

        $this->set([
            'form' => $form,
            'choice' => $choice,
            'seats' => $seats,
            'branches' => $branches,
            'homeBranch' => $homeBranch !== null && isset($branches[(int)$homeBranch]) ? (int)$homeBranch : null,
            'capacity' => $capacity,
            'error' => $error,
            'gatheringSearchUrl' => $this->gatheringSearchUrl(),
        ]);
    }

    /**
     * Fill in, save and submit a catalog report. Only its filer can change it.
     *
     * @param string|null $id Submission id.
     * @return \Cake\Http\Response|null|void
     */
    public function fill(?string $id = null)
    {
        $submission = $this->loadSubmission($id);
        if (!$submission->isCatalog()) {
            return $this->redirect(['action' => 'file', $submission->obligation_id]);
        }
        if (!$submission->isEditable()) {
            return $this->redirect(['action' => 'view', $submission->id]);
        }
        $this->Authorization->authorize($submission, 'file');
        $user = $this->identity();
        // A returned report can be resubmitted in the capacity it was filed in; a draft needs a rule to match now.
        $capacity = $submission->status === Submission::STATUS_RETURNED && $submission->submitted_capacity
            ? (string)$submission->submitted_capacity
            : (new FilingRules())->capacityFor($user, $submission->form);
        if ($capacity === null) {
            throw new ForbiddenException(__('You can\'t file this report any more.'));
        }
        $service = new SubmissionService(null, new DataBlockSnapshot(), null, new ReportNotifier());
        $service->refreshCatalogDraft($submission);

        $errors = [];
        $done = $this->processFiling($service, $submission, $capacity, ['action' => 'fill', $submission->id], $errors);
        if ($done !== null) {
            return $done;
        }

        $schema = $service->schemaOf($submission);
        $this->set($this->fillingVars($submission, $schema, $errors) + [
            'form' => $submission->form,
            'capacity' => $capacity,
            'blocks' => (new DataBlocks())->forSubmission($schema, $submission, $user),
            'anchorLabel' => $this->anchorLabel($submission),
        ]);
    }

    /**
     * Gathering suggestions for a filer's gathering pickers: gatherings they are on the staff of first.
     */
    public function gatherings(): void
    {
        $this->request->allowMethod(['get']);
        $this->authorizeCurrentUrl();
        $this->viewBuilder()->setClassName('Ajax');
        $this->viewBuilder()->setTemplatePath('Forms');
        $this->set('gatherings', (new PickerOptions())->searchGatherings(
            (string)$this->request->getQuery('q', ''),
            25,
            (int)$this->identity()->getIdentifier(),
        ));
    }

    /**
     * Who the report will be sent to, worked out from the answers on the filing page.
     *
     * @param string|null $id Submission id.
     */
    public function recipients(?string $id = null): void
    {
        $this->request->allowMethod(['post']);
        $submission = $this->loadSubmission($id);
        $this->Authorization->authorize($submission, 'file');
        $schema = (new SubmissionService())->schemaOf($submission);
        $posted = (array)($this->request->getData('answers') ?? []);
        $answers = (new AnswerValidator())->check($schema, $posted, false)['answers'];
        $recipients = new ReportRecipients();
        $owner = null;
        $list = [];
        if ($submission->isCatalog()) {
            $preview = $recipients->previewCatalog($submission->form, $submission, $answers);
            $owner = $preview['owner'];
            $list = $preview['recipients'];
        } else {
            $schedule = $submission->obligation?->schedule;
            $owner = ['office_id' => (int)$submission->office_id, 'branch_id' => (int)$submission->branch_id];
            $list = $recipients->forReport(
                $owner,
                $schedule->upline_notice ?? 'digest',
                array_values(array_filter(array_merge(
                    (array)($schedule?->extra_recipients ?? []),
                    (array)($submission->form->extra_recipients ?? []),
                ), 'is_array')),
                $answers,
            );
        }

        $this->viewBuilder()->setClassName('Ajax');
        $this->set(['owner' => $owner, 'recipients' => $list]);
        $this->render('/element/recipient_preview');
    }

    /**
     * Read one report.
     *
     * @param string|null $id Submission id.
     */
    public function view(?string $id = null): void
    {
        $submission = $this->loadSubmission($id);
        $this->Authorization->authorize($submission, 'view');
        $user = $this->identity();
        $schema = (new SubmissionService())->schemaOf($submission);
        $showSensitive = $this->Authorization->can($submission, 'viewSensitive');
        $answers = new SubmissionAnswers();
        if ($showSensitive && $answers->hasSensitiveAnswers($schema, (array)$submission->answers)) {
            $log = $this->fetchTable('Reports.ViewLog');
            $entry = $log->newEmptyEntity();
            $entry->patch([
                'submission_id' => $submission->id,
                'member_id' => $user->getIdentifier(),
                'viewed_at' => DateTime::now(),
                'showed_sensitive' => true,
            ], ['guard' => false]);
            $log->saveOrFail($entry);
        }

        $this->set([
            'submission' => $submission,
            'schema' => $schema,
            'showSensitive' => $showSensitive,
            'blocks' => (new DataBlocks())->forSubmission($schema, $submission, $user),
            'canReturn' => $this->Authorization->can($submission, 'return'),
            'canMarkReviewed' => $this->Authorization->can($submission, 'markReviewed'),
            'canFile' => $submission->isEditable() && $this->Authorization->can($submission, 'file'),
            'confirmation' => $this->takeConfirmation($submission),
            'dueOn' => $submission->obligation
                ? (new ReportPeriods())->localDate($submission->obligation->due_at) : null,
            'removals' => (new RetentionService())->removals((int)$submission->id),
            'canRemoveData' => $this->Authorization->can($submission, 'removeData'),
        ]);
    }

    /**
     * Remove a section or the whole report early, with a reason. Recorded like a retention removal.
     *
     * @param string|null $id Submission id.
     */
    public function removeData(?string $id = null): Response
    {
        $this->request->allowMethod(['post']);
        $submission = $this->loadSubmission($id);
        $this->Authorization->authorize($submission, 'removeData');
        $reason = trim((string)$this->request->getData('reason'));
        $part = (string)$this->request->getData('part');
        if ($reason === '') {
            $this->Flash->error(__('Say why the data is being removed.'));

            return $this->redirect(['action' => 'view', $submission->id]);
        }
        $retention = new RetentionService();
        $actorId = (int)$this->identity()->getIdentifier();
        $removed = $part === ''
            ? $retention->removeWhole($submission, RetentionService::REASON_MANUAL, $actorId, $reason)
            : $retention->removeSection($submission, $part, RetentionService::REASON_MANUAL, $actorId, $reason);
        if ($removed) {
            $this->Flash->success($part === ''
                ? __('The report\'s contents were removed. Its bare record stays.')
                : __('The section was removed from the report and its history.'));
        } else {
            $this->Flash->error(__('Nothing was removed: that data is already gone.'));
        }

        return $this->redirect(['action' => 'view', $submission->id]);
    }

    /**
     * Return a submitted report to its filer with a comment.
     *
     * @param string|null $id Submission id.
     */
    public function returnReport(?string $id = null): ?Response
    {
        $this->request->allowMethod(['post']);
        $submission = $this->loadSubmission($id);
        $this->Authorization->authorize($submission, 'return');
        try {
            (new SubmissionService(null, null, new ReportTodos(), new ReportNotifier()))->returnToFiler(
                $submission,
                $this->identity(),
                (string)$this->request->getData('comment'),
            );
            $this->Flash->success(__('The report was returned. The filer can change it and submit it again.'));
        } catch (InvalidArgumentException) {
            $this->Flash->error(__('Say what needs changing before returning the report.'));
        }

        return $this->redirect(['action' => 'view', $submission->id]);
    }

    /**
     * Acknowledge a submitted report.
     *
     * @param string|null $id Submission id.
     */
    public function markReviewed(?string $id = null): ?Response
    {
        $this->request->allowMethod(['post']);
        $submission = $this->loadSubmission($id);
        $this->Authorization->authorize($submission, 'markReviewed');
        (new SubmissionService())->markReviewed($submission, $this->identity());
        $this->Flash->success(__('The report is marked reviewed.'));

        return $this->redirect(['action' => 'view', $submission->id]);
    }

    /**
     * Save or submit posted answers. Returns where to go next, or null to show the form again with `$errors`.
     *
     * @param array<int|string, mixed> $self This filing page.
     * @param array<string, list<string>> $errors Problems by field key.
     */
    private function processFiling(
        SubmissionService $service,
        Submission $submission,
        string $capacity,
        array $self,
        array &$errors,
    ): ?Response {
        if (!$this->request->is(['post', 'put'])) {
            return null;
        }
        $posted = (array)($this->request->getData('answers') ?? []);
        if ($this->request->getData('intent') === 'submit') {
            $errors = $service->submit($submission, $posted, $this->identity(), $capacity);
            if ($errors === []) {
                $this->Flash->success(__('Your report was submitted.'));
                $this->request->getSession()->write('Reports.submitted', (int)$submission->id);

                return $this->redirect(['action' => 'view', $submission->id]);
            }
            $this->Flash->error(__('The report was not submitted. Check the questions marked below.'));

            return null;
        }
        $errors = $service->saveDraft($submission, $posted);
        if ($errors === []) {
            $this->Flash->success($submission->isCatalog()
                ? __('Draft saved. You can come back to it from File a report.')
                : __('Draft saved. You can come back to it before it is due.'));

            return $this->redirect($self);
        }
        $this->Flash->warning(__('Draft saved, except the answers marked below.'));

        return null;
    }

    /**
     * View variables shared by both filing pages.
     *
     * @param array<string, mixed> $schema Version schema.
     * @param array<string, list<string>> $errors Problems by field key.
     * @return array<string, mixed>
     */
    private function fillingVars(Submission $submission, array $schema, array $errors): array
    {
        $returned = null;
        if ($submission->status === Submission::STATUS_RETURNED) {
            $returned = $this->fetchTable('Reports.SubmissionRevisions')->find()
                ->contain(['Actors' => ['fields' => ['id', 'sca_name']]])
                ->where(['submission_id' => $submission->id, 'action' => 'returned'])
                ->orderBy(['revision' => 'DESC'])
                ->first();
        }
        $answers = (array)$submission->answers;
        $pickers = new PickerOptions();

        return [
            'submission' => $submission,
            'schema' => $schema,
            'answers' => $answers,
            'errors' => $errors,
            'returned' => $returned,
            'pickerChoices' => $pickers->forSchema($schema),
            'selectedLabels' => $pickers->selectedLabels($schema, $answers),
            'gatheringSearchUrl' => $this->gatheringSearchUrl(),
        ];
    }

    /**
     * What a catalog form asks before its report starts: `office`, `gathering`, `branch`, or null when the
     * report starts straight away (its anchor comes from a question in the form).
     */
    private function startChoice(Form $form): ?string
    {
        $anchor = (array)($form->anchor ?? []);
        $type = $anchor['type'] ?? 'branch';
        if ($type === 'office') {
            return 'office';
        }

        return in_array($type, ['gathering', 'branch'], true) && empty($anchor['field']) ? $type : null;
    }

    /**
     * Office seats as radio choices, keyed "office:branch".
     *
     * @param list<array{office_id: int, branch_id: int}> $seats
     * @return array<string, string>
     */
    private function seatOptions(array $seats): array
    {
        $routing = new ReportRouting();
        $offices = $seats === [] ? [] : $this->fetchTable('Officers.Offices')->find('list')
            ->where(['id IN' => array_map(fn(array $seat) => $seat['office_id'], $seats)])
            ->toArray();
        $options = [];
        foreach ($seats as $seat) {
            $options[$seat['office_id'] . ':' . $seat['branch_id']] = sprintf(
                '%s, %s',
                $offices[$seat['office_id']] ?? '',
                $routing->branch($seat['branch_id'])['name'] ?? '',
            );
        }
        asort($options);

        return $options;
    }

    /**
     * Catalog reports the member started and hasn't submitted, or that were returned to them.
     *
     * @return list<\Reports\Model\Entity\Submission>
     */
    private function startedCatalogReports(KmpIdentityInterface $user): array
    {
        return $this->Submissions->find()
            ->contain([
                'Forms',
                'Offices',
                'Branches',
                'AnchorBranches' => ['fields' => ['AnchorBranches.id', 'AnchorBranches.name']],
                'Gatherings' => ['fields' => ['Gatherings.id', 'Gatherings.name']],
            ])
            ->where([
                'Submissions.submitted_by_member_id' => (int)$user->getIdentifier(),
                'Submissions.obligation_id IS' => null,
                'Submissions.status IN' => [Submission::STATUS_DRAFT, Submission::STATUS_RETURNED],
            ])
            ->orderBy(['Submissions.modified' => 'DESC', 'Submissions.id' => 'DESC'])
            ->all()
            ->toList();
    }

    /**
     * What a catalog report is about, in words: its gathering or branch.
     */
    private function anchorLabel(Submission $submission): ?string
    {
        if ($submission->gathering_id !== null) {
            $gathering = $this->fetchTable('Gatherings')->find()
                ->select(['name'])
                ->where(['id' => $submission->gathering_id])
                ->first();

            return $gathering?->name;
        }
        if ($submission->anchor_branch_id !== null) {
            return (new ReportRouting())->branch((int)$submission->anchor_branch_id)['name'] ?? null;
        }

        return null;
    }

    /**
     * The form's confirmation message, shown once on the report page right after it was submitted.
     */
    private function takeConfirmation(Submission $submission): ?string
    {
        $session = $this->request->getSession();
        if ((int)$session->read('Reports.submitted') !== (int)$submission->id) {
            return null;
        }
        $session->delete('Reports.submitted');
        $message = trim((string)($submission->form->confirmation_message ?? ''));

        return $message === '' ? null : $message;
    }

    /**
     * Search endpoint for gathering pickers on filing pages.
     */
    private function gatheringSearchUrl(): string
    {
        return Router::url(['plugin' => 'Reports', 'controller' => 'Submissions', 'action' => 'gatherings']);
    }

    /**
     * Submitted (not draft) reports the member can read, scoped for an action.
     */
    private function readableQuery(string $action = 'index'): SelectQuery
    {
        return $this->Authorization->applyScope(
            $this->Submissions->find()->where(['Submissions.status !=' => Submission::STATUS_DRAFT]),
            $action,
        );
    }

    /**
     * Load an obligation for filing.
     */
    private function loadObligation(?string $id): Obligation
    {
        if ($id === null || !ctype_digit($id)) {
            throw new BadRequestException();
        }

        return $this->fetchTable('Reports.Obligations')->get(
            (int)$id,
            contain: ['Forms', 'Offices', 'Branches', 'Schedules'],
        );
    }

    /**
     * Load a submission with everything the report page shows.
     */
    private function loadSubmission(?string $id): Submission
    {
        if ($id === null || !ctype_digit($id)) {
            throw new BadRequestException();
        }

        return $this->Submissions->get((int)$id, contain: [
            'Forms',
            'FormVersions',
            'Offices',
            'Branches',
            'Gatherings' => ['fields' => ['Gatherings.id', 'Gatherings.name']],
            'Obligations' => ['Schedules'],
            'SubmittedBy' => ['fields' => ['id', 'sca_name']],
            'ReviewedBy' => ['fields' => ['id', 'sca_name']],
            'SubmissionRevisions' => ['Actors' => ['fields' => ['id', 'sca_name']]],
            'SubmissionReferences',
            'SubmissionValues',
        ]);
    }

    /**
     * The signed-in member.
     */
    private function identity(): KmpIdentityInterface
    {
        $identity = $this->request->getAttribute('identity');
        if (!$identity instanceof KmpIdentityInterface) {
            throw new ForbiddenException();
        }

        return $identity;
    }
}
