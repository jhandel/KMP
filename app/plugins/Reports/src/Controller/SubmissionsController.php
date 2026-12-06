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
use Cake\Utility\Text;
use InvalidArgumentException;
use Reports\KMP\GridColumns\SubmissionsGridColumns;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Submission;
use Reports\Services\DataBlocks;
use Reports\Services\DataBlockSnapshot;
use Reports\Services\PickerOptions;
use Reports\Services\ReportEligibilityService;
use Reports\Services\ReportNotifier;
use Reports\Services\ReportPeriods;
use Reports\Services\ReportTodos;
use Reports\Services\RetentionService;
use Reports\Services\SubmissionAnswerExport;
use Reports\Services\SubmissionAnswers;
use Reports\Services\SubmissionService;

/**
 * Filing and reading reports: "My reports", the filing page (draft and submit), the report page
 * (with return and mark reviewed), and the list of reports a member can read.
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
                'Submissions.status !=' => Submission::STATUS_DRAFT,
            ])
            ->orderBy(['Submissions.submitted_at' => 'DESC'])
            ->limit(20)
            ->all()
            ->filter(fn(Submission $s) => !in_array($s->obligation_id, $obligationIds, true))
            ->toList();

        $this->set([
            'fileable' => $fileable,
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
        if ($this->request->is(['post', 'put'])) {
            $posted = (array)($this->request->getData('answers') ?? []);
            if ($this->request->getData('intent') === 'submit') {
                $errors = $service->submit($submission, $posted, $user, $capacity);
                if ($errors === []) {
                    $this->Flash->success(__('Your report was submitted.'));

                    return $this->redirect(['action' => 'view', $submission->id]);
                }
                $this->Flash->error(__('The report was not submitted. Check the questions marked below.'));
            } else {
                $errors = $service->saveDraft($submission, $posted);
                if ($errors === []) {
                    $this->Flash->success(__('Draft saved. You can come back to it before it is due.'));

                    return $this->redirect(['action' => 'file', $obligation->id]);
                }
                $this->Flash->warning(__('Draft saved, except the answers marked below.'));
            }
        }

        $schema = $service->schemaOf($submission);
        $returned = null;
        if ($submission->status === Submission::STATUS_RETURNED) {
            $returned = $this->fetchTable('Reports.SubmissionRevisions')->find()
                ->contain(['Actors' => ['fields' => ['id', 'sca_name']]])
                ->where(['submission_id' => $submission->id, 'action' => 'returned'])
                ->orderBy(['revision' => 'DESC'])
                ->first();
        }

        $this->set([
            'obligation' => $obligation,
            'submission' => $submission,
            'schema' => $schema,
            'answers' => (array)$submission->answers,
            'errors' => $errors,
            'capacity' => $capacity,
            'returned' => $returned,
            'pickerChoices' => (new PickerOptions())->forSchema($schema),
            'blocks' => (new DataBlocks())->resolveAll($schema, $obligation, $user),
            'dueOn' => (new ReportPeriods())->localDate($obligation->due_at),
        ]);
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
