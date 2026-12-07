<?php
declare(strict_types=1);

namespace Reports\Test\TestCase\Services;

use App\Model\Entity\Member;
use App\Services\AuthorizationService;
use App\Test\TestCase\BaseTestCase;
use Authorization\Policy\OrmResolver;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\DateTime;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Schedule;
use Reports\Model\Entity\Submission;
use Reports\Services\FormVersionService;
use Reports\Services\ObligationService;
use Reports\Services\ReportFormSearchProvider;
use Reports\Services\SubmissionSearchProvider;
use Reports\Services\SubmissionService;

/**
 * Global search finds a submitted report only for the members its Submitted Reports list
 * shows it to, by form, office, branch, or filer, and never by its answers.
 */
class SubmissionSearchProviderTest extends BaseTestCase
{
    private const LOCAL_SENESCHAL = 31;

    private const ELFSEA = 29;

    /** Local Seneschal of Elfsea. */
    private const ELFSEA_SENESCHAL = 2908;

    /** Role granting "Manage Officers And Deputies Under Me" (Branch and Children). */
    private const OFFICER_MANAGEMENT_ROLE = 1118;

    /** Eirik's Kingdom Seneschal assignment in the seed. */
    private const EIRIK_SENESCHAL_OFFICER_ID = 952;

    private const FORM_NAME = 'Quarterly Searchable Report';

    private Schedule $schedule;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schedule = $this->scheduleFor($this->publishedForm(), self::LOCAL_SENESCHAL);
    }

    public function testTheFilerFindsTheirReportByFormBranchOrName(): void
    {
        $submission = $this->submitted(self::TEST_BRANCH_STARGATE_ID, self::TEST_MEMBER_BRYCE_ID);
        $bryce = $this->viewer(self::TEST_MEMBER_BRYCE_ID);

        foreach (['Quarterly Searchable', 'Stargate', 'Bryce Local'] as $term) {
            $hits = $this->search($term, $bryce);
            $this->assertCount(1, $hits, $term);
            $this->assertSame(self::FORM_NAME, $hits[0]->title);
            $this->assertStringContainsString('Barony of Stargate', (string)$hits[0]->subtitle);
            $this->assertSame(
                ['plugin' => 'Reports', 'controller' => 'Submissions', 'action' => 'view', $submission->id],
                $hits[0]->url,
            );
        }
    }

    public function testAnUplineFindsItAndAnUnrelatedMemberDoesNot(): void
    {
        $this->grantKingdomOfficerManagement();
        $this->submitted(self::TEST_BRANCH_STARGATE_ID, self::TEST_MEMBER_BRYCE_ID);

        $this->assertCount(1, $this->search('Quarterly Searchable', $this->viewer(self::TEST_MEMBER_EIRIK_ID)));
        $this->assertSame([], $this->search('Quarterly Searchable', $this->viewer(self::TEST_MEMBER_AGATHA_ID)));
    }

    public function testAnswersAreNeverSearched(): void
    {
        $this->submitted(self::TEST_BRANCH_STARGATE_ID, self::TEST_MEMBER_BRYCE_ID);
        $bryce = $this->viewer(self::TEST_MEMBER_BRYCE_ID);

        $this->assertSame([], $this->search('Quiet month', $bryce), 'An ordinary answer.');
        $this->assertSame([], $this->search('private matter', $bryce), 'A sensitive answer.');
    }

    public function testDraftsAreNeverFound(): void
    {
        $draft = (new SubmissionService())->forObligation($this->obligationAt(self::ELFSEA));
        $this->getTableLocator()->get('Reports.Submissions')->updateAll(
            ['submitted_by_member_id' => self::ELFSEA_SENESCHAL],
            ['id' => $draft->id],
        );
        $this->assertSame(Submission::STATUS_DRAFT, $draft->status);

        $this->assertSame([], $this->search('Quarterly Searchable', $this->viewer(self::ELFSEA_SENESCHAL)));
    }

    public function testReportFormsAreOnlyForMembersWhoManageThem(): void
    {
        $provider = new ReportFormSearchProvider();

        $this->assertFalse($provider->isAvailableTo($this->viewer(self::TEST_MEMBER_BRYCE_ID)));
        $hits = $provider->search('Quarterly Searchable', $this->viewer(self::ADMIN_MEMBER_ID), 6);
        $this->assertCount(1, $hits);
        $this->assertSame(self::FORM_NAME, $hits[0]->title);
    }

    /**
     * @return list<\App\Services\Search\SearchHit>
     */
    private function search(string $term, Member $viewer): array
    {
        return (new SubmissionSearchProvider())->search($term, $viewer, 6);
    }

    private function viewer(int $memberId): Member
    {
        $member = $this->getTableLocator()->get('Members')->get($memberId);
        assert($member instanceof Member);
        $member->setAuthorization(new AuthorizationService(new OrmResolver()));

        return $member;
    }

    private function publishedForm(): int
    {
        $service = new FormVersionService();
        $departmentId = $this->getTableLocator()->get('Officers.Offices')->get(self::LOCAL_SENESCHAL)->department_id;
        $form = $service->create(['name' => self::FORM_NAME, 'department_id' => $departmentId]);
        $this->assertSame([], $service->saveDraft($form, ['sections' => [[
            'key' => 'health',
            'title' => 'Group health',
            'fields' => [
                ['key' => 'summary', 'type' => 'textarea', 'label' => 'Summary'],
                ['key' => 'concerns', 'type' => 'textarea', 'label' => 'Concerns', 'sensitive' => true],
            ],
        ]]]));
        $this->assertSame([], $service->publish($form, 'First', self::ADMIN_MEMBER_ID));

        return (int)$form->id;
    }

    private function scheduleFor(int $formId, int $officeId): Schedule
    {
        $schedules = $this->getTableLocator()->get('Reports.Schedules');
        $schedule = $schedules->newEntity([
            'office_id' => $officeId,
            'cadence' => 'monthly',
            'due_offset_days' => 10,
            'todo_lead_days' => 14,
            'stand_in_policy' => 'upline_only',
            'active' => true,
        ]);
        $schedule->form_id = $formId;

        return $schedules->saveOrFail($schedule);
    }

    private function obligationAt(int $branchId): Obligation
    {
        $obligation = (new ObligationService())->ensureCurrent($this->schedule, $branchId);
        $this->assertNotNull($obligation);

        return $obligation;
    }

    private function submitted(int $branchId, int $memberId): Submission
    {
        $service = new SubmissionService();
        $submission = $service->forObligation($this->obligationAt($branchId));
        $this->assertSame([], $service->submit(
            $submission,
            ['summary' => 'Quiet month', 'concerns' => 'A private matter'],
            $this->viewer($memberId),
            'officer',
        ));

        return $submission;
    }

    private function grantKingdomOfficerManagement(): void
    {
        $now = DateTime::now();
        ConnectionManager::get('test')->insert('member_roles', [
            'member_id' => self::TEST_MEMBER_EIRIK_ID,
            'role_id' => self::OFFICER_MANAGEMENT_ROLE,
            'start_on' => $now->subMonths(6)->format('Y-m-d H:i:s'),
            'expires_on' => $now->addYears(1)->format('Y-m-d H:i:s'),
            'entity_type' => 'Officers.Officers',
            'entity_id' => self::EIRIK_SENESCHAL_OFFICER_ID,
            'branch_id' => self::KINGDOM_BRANCH_ID,
            'approver_id' => self::ADMIN_MEMBER_ID,
            'created' => $now->format('Y-m-d H:i:s'),
        ]);
    }
}
