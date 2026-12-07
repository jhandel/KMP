<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\PlatformAdmin;

use App\Test\TestCase\Support\HttpIntegrationTestCase;
use Cake\Core\Configure;
use Cake\Database\Connection;
use Laminas\Diactoros\UploadedFile;
use Reports\Services\FormExport;
use Reports\Services\StarterForms;
use Reports\Services\TemplateLibrary;
use Reports\Services\TemplateReviewConflictException;
use Reports\Test\TestCase\TemplateLibraryTrait;
use RuntimeException;

/**
 * The platform admin report template library: publishing files and starter forms, new versions,
 * withdrawal, and reviewing forms kingdoms submit.
 */
class ReportTemplatesControllerTest extends HttpIntegrationTestCase
{
    use TemplateLibraryTrait;

    private const HOST = 'http://platform.kmp.localhost';

    /**
     * @var array<string, mixed>
     */
    private array $savedPortal = [];

    private Connection $platform;

    private TemplateLibrary $library;

    /**
     * @var list<string>
     */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->savedPortal = (array)Configure::read('Platform.adminPortal', []);
        Configure::write('Platform.adminPortal.enabled', true);
        Configure::write('Platform.adminPortal.hosts', ['platform.kmp.localhost']);
        Configure::write('Platform.adminPortal.allowedStatuses', ['active']);
        $this->platform = $this->useLibraryDatabase();
        $this->platform->execute(
            'CREATE TABLE platform_users (id TEXT PRIMARY KEY, email TEXT NOT NULL, status TEXT NOT NULL,
                locked_until TEXT NULL, auth_version TEXT NOT NULL, totp_secret_ref TEXT NULL)',
        );
        $this->platform->insert('platform_users', [
            'id' => 'platform-admin-1',
            'email' => 'admin@example.org',
            'status' => 'active',
            'auth_version' => 'initial',
        ]);
        $this->platform->execute(
            'CREATE TABLE audit_events (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id TEXT NULL,
                platform_user_id TEXT NULL, action TEXT NOT NULL, subject_type TEXT NULL, subject_id TEXT NULL,
                reason TEXT NULL, metadata TEXT NOT NULL, ip_address TEXT NOT NULL, user_agent TEXT NOT NULL,
                previous_hash TEXT NULL, event_hash TEXT NOT NULL, created_at TEXT NOT NULL)',
        );
        $this->library = new TemplateLibrary($this->platform);
        $this->session(['PlatformAdmin' => [
            'version' => 1,
            'auth_version' => 'initial',
            'id' => 'platform-admin-1',
            'email' => 'admin@example.org',
            'status' => 'active',
            'host' => 'platform.kmp.localhost',
        ]]);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        Configure::write('Platform.adminPortal', $this->savedPortal);
        $this->restoreLibraryDatabase();
        parent::tearDown();
    }

    public function testThePortalPublishesTheStarterFormsOnce(): void
    {
        $this->get(self::HOST . '/platform-admin/report-templates');
        $this->assertResponseOk();
        $this->assertResponseContains('The library is empty.');
        $this->assertResponseContains('Publish the starter forms');

        $this->post(self::HOST . '/platform-admin/report-templates/publish-starters');
        $this->assertRedirectContains('/platform-admin/report-templates');
        $count = count((new StarterForms())->definitions());
        $this->assertFlashMessage(sprintf('Published %d starter forms.', $count));
        $templates = $this->library->templates();
        $this->assertCount($count, $templates);
        $this->assertContains('seneschal-monthly', array_column($templates, 'slug'));
        $this->assertSame([], $this->library->missingStarters());
        $this->assertSame('report_template.starters_published', $this->lastAudit());

        $this->get(self::HOST . '/platform-admin/report-templates');
        $this->assertResponseOk();
        $this->assertResponseContains('Seneschal Monthly Report');
        $this->assertResponseNotContains('Publish the starter forms');
    }

    public function testAnUploadedFileBecomesATemplateAndThenANewVersion(): void
    {
        $document = $this->document('Uploaded Report');

        $this->post(self::HOST . '/platform-admin/report-templates/publish', [
            'document_file' => $this->upload($document),
            'change_summary' => '',
        ]);
        $template = $this->library->templates()[0];
        $this->assertRedirectContains('/platform-admin/report-templates/view/' . $template['id']);
        $this->assertSame(1, (int)$template['version']);
        $this->assertSame('report_template.published', $this->lastAudit());

        $this->get(self::HOST . '/platform-admin/report-templates/view/' . $template['id']);
        $this->assertResponseOk();
        $this->assertResponseContains('Uploaded Report');
        $this->assertResponseContains('Publish version 2');

        $document['schema']['sections'][0]['fields'][] = ['key' => 'more', 'type' => 'text', 'label' => 'More'];
        $this->post(self::HOST . '/platform-admin/report-templates/publish', [
            'document_file' => $this->upload($document),
            'template_id' => $template['id'],
            'change_summary' => 'Added More',
        ]);
        $this->assertRedirectContains('/platform-admin/report-templates/view/' . $template['id']);
        $updated = $this->library->template((string)$template['id']);
        $this->assertSame(2, (int)$updated['version']);
        $this->assertSame('Added More', $updated['change_summary']);
        $this->assertCount(2, $updated['document']['schema']['sections'][0]['fields']);

        $this->get(self::HOST . '/platform-admin/report-templates/download/' . $template['id']);
        $this->assertResponseOk();
        $this->assertSame(2, json_decode((string)$this->_response->getBody(), true)['version']);

        $this->post(self::HOST . '/platform-admin/report-templates/status/' . $template['id'], ['status' => 'withdrawn']);
        $this->assertRedirectContains('/platform-admin/report-templates/view/' . $template['id']);
        $this->assertSame([], $this->library->templates());
        $this->assertSame('report_template.withdrawn', $this->lastAudit());
    }

    public function testAFileWithInvalidQuestionsIsRefused(): void
    {
        $document = $this->document('Broken Report');
        $document['schema']['sections'][0]['fields'][0]['type'] = 'no_such_type';

        $this->post(self::HOST . '/platform-admin/report-templates/publish', [
            'document_file' => $this->upload($document),
        ]);

        $this->assertRedirectContains('/platform-admin/report-templates');
        $this->assertSame([], $this->library->templates(false));
    }

    public function testASubmissionIsPublishedOrDeclined(): void
    {
        $kingdom = ['id' => null, 'slug' => 'otherland', 'name' => 'Kingdom of Otherland'];
        $member = ['name' => 'Ysabel of Otherland', 'email' => 'ysabel@example.org'];
        $first = $this->library->submit($this->document('Their Report'), $kingdom, $member, 'Works well for us.');
        $second = $this->library->submit($this->document('Another Report'), $kingdom, $member, null);

        $this->get(self::HOST . '/platform-admin/report-templates');
        $this->assertResponseOk();
        $this->assertResponseContains('Their Report');
        $this->assertResponseContains('Kingdom of Otherland');

        $this->get(self::HOST . '/platform-admin/report-templates/submission/' . $first);
        $this->assertResponseOk();
        $this->assertResponseContains('Works well for us.');
        $this->assertResponseContains('ysabel@example.org');

        $this->post(self::HOST . '/platform-admin/report-templates/review/' . $first, [
            'outcome' => 'publish',
            'template_id' => '',
            'change_summary' => 'From Otherland',
            'review_note' => '',
        ]);
        $template = $this->library->templates()[0];
        $this->assertRedirectContains('/platform-admin/report-templates/view/' . $template['id']);
        $this->assertSame('Their Report', $template['name']);
        $reviewed = $this->library->submission($first);
        $this->assertSame(TemplateLibrary::PUBLISHED, $reviewed['status']);
        $this->assertSame($template['id'], $reviewed['template_id']);

        $this->post(self::HOST . '/platform-admin/report-templates/review/' . $second, [
            'outcome' => 'decline',
            'review_note' => 'Too close to an existing template.',
        ]);
        $this->assertRedirectContains('/platform-admin/report-templates');
        $this->assertSame(TemplateLibrary::DECLINED, $this->library->submission($second)['status']);
        $this->assertSame('report_template.submission_declined', $this->lastAudit());

        $this->post(self::HOST . '/platform-admin/report-templates/review/' . $second, ['outcome' => 'publish']);
        $this->assertRedirectContains('/platform-admin/report-templates/submission/' . $second);
        $this->assertCount(1, $this->library->templates());
    }

    public function testASubmissionIsReviewedOnceWhoeverSendsTheSecondReview(): void
    {
        $kingdom = ['id' => null, 'slug' => 'otherland', 'name' => 'Kingdom of Otherland'];
        $member = ['name' => 'Ysabel of Otherland', 'email' => 'ysabel@example.org'];
        $id = $this->library->submit($this->document('Their Report'), $kingdom, $member, null);
        $publish = ['outcome' => 'publish', 'template_id' => '', 'change_summary' => 'From Otherland'];

        $this->post(self::HOST . '/platform-admin/report-templates/review/' . $id, $publish);
        $template = $this->library->templates()[0];
        $this->assertRedirectContains('/platform-admin/report-templates/view/' . $template['id']);

        // A second admin had the same submission open: publishing or declining it again changes nothing.
        foreach ([$publish, ['outcome' => 'decline', 'review_note' => 'Not this one.']] as $late) {
            $this->post(self::HOST . '/platform-admin/report-templates/review/' . $id, $late);
            $this->assertRedirectContains('/platform-admin/report-templates/submission/' . $id);
            $this->assertFlashMessage('This submission was already reviewed.');
        }
        $this->assertCount(1, $this->library->templates(false));
        $this->assertSame(1, (int)$this->library->templates()[0]['version']);
        $reviewed = $this->library->submission($id);
        $this->assertSame(TemplateLibrary::PUBLISHED, $reviewed['status']);
        $this->assertSame($template['id'], $reviewed['template_id']);
        $this->assertNull($reviewed['review_note']);
        $this->assertSame(1, $this->auditCount('report_template.published'));
        $this->assertSame(0, $this->auditCount('report_template.submission_declined'));

        // The same holds one layer down, where two requests would meet.
        $this->expectException(TemplateReviewConflictException::class);
        $this->library->reviewSubmission($id, TemplateLibrary::DECLINED, 'second@example.org');
    }

    public function testAReviewThatFailsPartWayLeavesTheSubmissionToReviewAgain(): void
    {
        $kingdom = ['id' => null, 'slug' => 'otherland', 'name' => 'Kingdom of Otherland'];
        $member = ['name' => 'Ysabel of Otherland', 'email' => 'ysabel@example.org'];
        $id = $this->library->submit($this->document('Their Report'), $kingdom, $member, null);

        // Publishing over a template that is gone: nothing is published and the claim is undone.
        $this->post(self::HOST . '/platform-admin/report-templates/review/' . $id, [
            'outcome' => 'publish',
            'template_id' => '7b0c55c4-3f43-4d1c-9a51-2d58a4e2f0b1',
        ]);
        $this->assertRedirectContains('/platform-admin/report-templates/submission/' . $id);
        $this->assertFlashMessage('That template no longer exists.');
        $this->assertSame(TemplateLibrary::PENDING, $this->library->submission($id)['status']);
        $this->assertSame([], $this->library->templates(false));
        $this->assertSame(0, $this->auditCount('report_template.published'));

        // The audit record failing after the template was written undoes the template and the outcome too.
        try {
            $this->library->reviewSubmission(
                $id,
                TemplateLibrary::PUBLISHED,
                'admin@example.org',
                record: function (): void {
                    throw new RuntimeException('The audit log is not available.');
                },
            );
            $this->fail('The review went through without its audit record');
        } catch (RuntimeException $e) {
            $this->assertSame('The audit log is not available.', $e->getMessage());
        }
        $pending = $this->library->submission($id);
        $this->assertSame(TemplateLibrary::PENDING, $pending['status']);
        $this->assertNull($pending['template_id']);
        $this->assertNull($pending['reviewed_by']);
        $this->assertSame([], $this->library->templates(false));

        // It can still be reviewed.
        $this->post(self::HOST . '/platform-admin/report-templates/review/' . $id, [
            'outcome' => 'publish',
            'template_id' => '',
        ]);
        $this->assertCount(1, $this->library->templates());
        $this->assertSame(TemplateLibrary::PUBLISHED, $this->library->submission($id)['status']);
        $this->assertSame(1, $this->auditCount('report_template.published'));
    }

    public function testTheLibraryIsOnlyOnThePlatformHost(): void
    {
        $this->get('http://kmp.localhost/platform-admin/report-templates');

        $this->assertResponseCode(404);
    }

    /**
     * A small shared form document.
     *
     * @return array<string, mixed>
     */
    private function document(string $name): array
    {
        return [
            'format' => FormExport::FORMAT,
            'format_version' => FormExport::FORMAT_VERSION,
            'name' => $name,
            'department' => 'Marshallate',
            'category' => 'Martial',
            'schema' => ['sections' => [[
                'key' => 'main',
                'title' => 'Main',
                'fields' => [
                    ['key' => 'office', 'type' => 'office', 'label' => 'Office', 'filter' => ['department_ids' => ['Marshallate']]],
                ],
            ]]],
        ];
    }

    /**
     * @param array<string, mixed> $document
     */
    private function upload(array $document): UploadedFile
    {
        $json = (string)json_encode($document);
        $path = (string)tempnam(sys_get_temp_dir(), 'kmp-report-template-');
        file_put_contents($path, $json);
        $this->files[] = $path;

        return new UploadedFile($path, strlen($json), UPLOAD_ERR_OK, 'report.json', 'application/json');
    }

    private function auditCount(string $action): int
    {
        return (int)$this->platform->execute('SELECT COUNT(*) FROM audit_events WHERE action = ?', [$action])
            ->fetchColumn(0);
    }

    private function lastAudit(): string
    {
        return (string)$this->platform->execute('SELECT action FROM audit_events ORDER BY id DESC LIMIT 1')->fetchColumn(0);
    }
}
