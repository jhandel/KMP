<?php
declare(strict_types=1);

namespace App\Controller\PlatformAdmin;

use App\Services\Platform\PlatformAuditService;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use InvalidArgumentException;
use Psr\Http\Message\UploadedFileInterface;
use Reports\Services\FormImport;
use Reports\Services\TemplateLibrary;
use Reports\Services\TemplateReviewConflictException;
use Throwable;

/**
 * The shared report form library: templates every kingdom can start a form from, and the forms kingdoms
 * submit for consideration (Reports design section 6). Only platform admins publish, and every change is
 * recorded in the platform audit trail.
 */
class ReportTemplatesController extends PlatformAdminAppController
{
    /**
     * Templates, submissions waiting for review and recent reviews.
     *
     * @return void
     */
    public function index(): void
    {
        $library = $this->library();
        $this->set([
            'templates' => $library->templates(false),
            'pending' => $library->submissions(TemplateLibrary::PENDING),
            'reviewed' => array_slice(array_values(array_filter(
                $library->submissions(),
                fn(array $row): bool => $row['status'] !== TemplateLibrary::PENDING,
            )), 0, 20),
            'missingStarters' => $library->missingStarters(),
        ]);
    }

    /**
     * One template.
     *
     * @param string|null $id Template id.
     * @return void
     */
    public function view(?string $id = null): void
    {
        $template = $this->template($id);
        $this->set([
            'template' => $template,
            'outline' => TemplateLibrary::outline($template['document']),
        ]);
    }

    /**
     * Download a template's file.
     *
     * @param string|null $id Template id.
     */
    public function download(?string $id = null): Response
    {
        $template = $this->template($id);

        return $this->jsonDownload(
            $template['document'] + ['version' => (int)$template['version']],
            (string)$template['slug'] . '-v' . (int)$template['version'] . '.json',
        );
    }

    /**
     * Publish an uploaded form file as a new template, or as the next version of one.
     *
     * @return \Cake\Http\Response|null
     */
    public function publish(): ?Response
    {
        $this->request->allowMethod(['post']);
        $templateId = trim((string)$this->request->getData('template_id', ''));
        $back = $templateId === '' ? ['action' => 'index'] : ['action' => 'view', $templateId];
        try {
            $document = FormImport::read($this->uploadedText());
            $template = $this->library()->publish(
                $document,
                $this->adminEmail(),
                $templateId === '' ? null : $templateId,
                (string)$this->request->getData('change_summary', ''),
            );
        } catch (InvalidArgumentException $e) {
            $this->Flash->error($e->getMessage());

            return $this->redirect($back);
        }
        $this->audit('report_template.published', (string)$template['id'], [
            'name' => $template['name'],
            'version' => (int)$template['version'],
        ]);
        $this->Flash->success(__('Published {0}, version {1}.', $template['name'], (int)$template['version']));

        return $this->redirect(['action' => 'view', $template['id']]);
    }

    /**
     * Withdraw a template from designers' lists, or publish it again.
     *
     * @param string|null $id Template id.
     * @return \Cake\Http\Response|null
     */
    public function status(?string $id = null): ?Response
    {
        $this->request->allowMethod(['post']);
        $template = $this->template($id);
        $status = (string)$this->request->getData('status');
        if (!in_array($status, [TemplateLibrary::PUBLISHED, TemplateLibrary::WITHDRAWN], true)) {
            throw new BadRequestException('Choose published or withdrawn.');
        }
        $this->library()->setStatus((string)$template['id'], $status);
        $this->audit('report_template.' . $status, (string)$template['id'], ['name' => $template['name']]);
        $this->Flash->success($status === TemplateLibrary::WITHDRAWN
            ? __('{0} was withdrawn. Forms started from it are not affected.', $template['name'])
            : __('{0} is published again.', $template['name']));

        return $this->redirect(['action' => 'view', $template['id']]);
    }

    /**
     * Publish the starter forms the library doesn't have yet.
     *
     * @return \Cake\Http\Response|null
     */
    public function publishStarters(): ?Response
    {
        $this->request->allowMethod(['post']);
        try {
            $published = $this->library()->publishStarters($this->adminEmail());
        } catch (Throwable $e) {
            $this->log('Publishing starter report forms failed: ' . $e->getMessage(), 'error');
            $this->Flash->error(__('The starter forms could not be published: {0}', $e->getMessage()));

            return $this->redirect(['action' => 'index']);
        }
        $this->audit('report_template.starters_published', null, ['names' => $published]);
        $this->Flash->success(__n(
            'Published {0} starter form.',
            'Published {0} starter forms.',
            count($published),
            count($published),
        ));

        return $this->redirect(['action' => 'index']);
    }

    /**
     * One submission from a kingdom.
     *
     * @param string|null $id Submission id.
     * @return void
     */
    public function submission(?string $id = null): void
    {
        $submission = $this->submissionRow($id);
        $this->set([
            'submission' => $submission,
            'outline' => TemplateLibrary::outline($submission['document']),
            'problems' => TemplateLibrary::problems($submission['document']),
            'templates' => $this->library()->templates(false),
        ]);
    }

    /**
     * Download a submission's file.
     *
     * @param string|null $id Submission id.
     */
    public function downloadSubmission(?string $id = null): Response
    {
        $submission = $this->submissionRow($id);
        $slug = strtolower(trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', (string)$submission['form_name']), '-'));

        return $this->jsonDownload($submission['document'], ($slug ?: 'report-form') . '-submitted.json');
    }

    /**
     * Publish or decline a submission.
     *
     * @param string|null $id Submission id.
     * @return \Cake\Http\Response|null
     */
    public function review(?string $id = null): ?Response
    {
        $this->request->allowMethod(['post']);
        $submission = $this->submissionRow($id);
        $declining = $this->request->getData('outcome') === 'decline';
        $templateId = trim((string)$this->request->getData('template_id', ''));
        try {
            // One transaction: the claim, the template, the outcome and the audit record.
            $template = $this->library()->reviewSubmission(
                (string)$submission['id'],
                $declining ? TemplateLibrary::DECLINED : TemplateLibrary::PUBLISHED,
                $this->adminEmail(),
                (string)$this->request->getData('review_note', ''),
                $declining || $templateId === '' ? null : $templateId,
                $declining ? null : (string)$this->request->getData('change_summary', ''),
                function (?array $template) use ($submission): void {
                    if ($template === null) {
                        $this->audit('report_template.submission_declined', (string)$submission['id'], [
                            'tenant_slug' => $submission['tenant_slug'],
                            'form_name' => $submission['form_name'],
                        ]);

                        return;
                    }
                    $this->audit('report_template.published', (string)$template['id'], [
                        'name' => $template['name'],
                        'version' => (int)$template['version'],
                        'submission_id' => $submission['id'],
                        'tenant_slug' => $submission['tenant_slug'],
                    ]);
                },
            );
        } catch (TemplateReviewConflictException $e) {
            $this->Flash->error($e->getMessage());

            return $this->redirect(['action' => 'submission', $submission['id']]);
        } catch (InvalidArgumentException $e) {
            $this->Flash->error($e->getMessage());

            return $this->redirect(['action' => 'submission', $submission['id']]);
        }
        if ($template === null) {
            $this->Flash->success(__('The submission was declined.'));

            return $this->redirect(['action' => 'index']);
        }
        $this->Flash->success(__('Published {0}, version {1}.', $template['name'], (int)$template['version']));

        return $this->redirect(['action' => 'view', $template['id']]);
    }

    /**
     * A template of any status, or 404.
     *
     * @return array<string, mixed>
     */
    private function template(?string $id): array
    {
        $template = $this->library()->template((string)$id, false);
        if ($template === null) {
            throw new NotFoundException('Template not found.');
        }

        return $template;
    }

    /**
     * A submission, or 404.
     *
     * @return array<string, mixed>
     */
    private function submissionRow(?string $id): array
    {
        $submission = $this->library()->submission((string)$id);
        if ($submission === null) {
            throw new NotFoundException('Submission not found.');
        }

        return $submission;
    }

    /**
     * Text of the uploaded form file.
     */
    private function uploadedText(): string
    {
        $file = $this->request->getData('document_file');
        if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException(__('Choose a report form file.'));
        }
        if ($file->getSize() > FormImport::MAX_BYTES) {
            throw new InvalidArgumentException(__('The file is too large to be a report form.'));
        }

        return (string)$file->getStream();
    }

    /**
     * @param array<string, mixed> $document
     */
    private function jsonDownload(array $document, string $fileName): Response
    {
        return $this->response
            ->withType('application/json')
            ->withDownload($fileName)
            ->withStringBody((string)json_encode(
                $document,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ));
    }

    /**
     * Record a library change in the platform audit trail.
     *
     * @param array<string, mixed> $metadata
     */
    private function audit(string $action, ?string $subjectId, array $metadata): void
    {
        (new PlatformAuditService($this->platform()))->record(
            $action,
            isset($this->platformAdmin['id']) ? (string)$this->platformAdmin['id'] : null,
            'report_form_template',
            $subjectId,
            null,
            $metadata + ['admin_email' => $this->adminEmail()],
            false,
            [
                'ipAddress' => $this->request->clientIp(),
                'userAgent' => $this->request->getHeaderLine('User-Agent') ?: 'platform-admin',
            ],
        );
    }

    /**
     * The signed-in platform admin's email, recorded as who published or reviewed.
     */
    private function adminEmail(): string
    {
        return (string)($this->platformAdmin['email'] ?? 'platform-admin');
    }

    /**
     * The template library in the platform database.
     */
    private function library(): TemplateLibrary
    {
        return new TemplateLibrary($this->platform());
    }
}
