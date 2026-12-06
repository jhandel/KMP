<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services\ApprovalContext;

use App\Model\Entity\Warrant;
use App\Model\Entity\WarrantRoster;
use App\Model\Entity\WorkflowInstance;
use App\Services\ApprovalContext\WarrantRosterApprovalContextRenderer;
use App\Test\TestCase\BaseTestCase;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Reports\Model\Entity\Obligation;
use Reports\Services\FormVersionService;

class WarrantRosterApprovalContextRendererTest extends BaseTestCase
{
    public function testContextIncludesRosterCreatorMemberId(): void
    {
        $rosters = $this->getTableLocator()->get('WarrantRosters');
        $roster = $rosters->saveOrFail($rosters->newEntity([
            'name' => 'Requester Snapshot Roster',
            'approvals_required' => 1,
            'created_by' => self::ADMIN_MEMBER_ID,
        ]));
        $instance = new WorkflowInstance([
            'entity_type' => 'WarrantRosters',
            'entity_id' => $roster->id,
        ]);

        $context = (new WarrantRosterApprovalContextRenderer())->render($instance);

        $this->assertSame(self::ADMIN_MEMBER_ID, $context->getRequesterMemberId());
        $this->assertSame('Admin von Admin', $context->getRequester());
    }

    public function testContextOmitsInvalidCreatorIdWhenDisplayNameCannotBeLoaded(): void
    {
        $rosters = $this->getTableLocator()->get('WarrantRosters');
        $roster = $rosters->saveOrFail($rosters->newEntity([
            'name' => 'Missing Requester Name Roster',
            'approvals_required' => 1,
            'created_by' => self::ADMIN_MEMBER_ID,
        ]));
        $rosters->updateAll(['created_by' => 999999], ['id' => $roster->id]);
        $instance = new WorkflowInstance([
            'entity_type' => 'WarrantRosters',
            'entity_id' => $roster->id,
        ]);

        $context = (new WarrantRosterApprovalContextRenderer())->render($instance);

        $this->assertNull($context->getRequesterMemberId());
        $this->assertNull($context->getRequester());
    }

    public function testContextCountsOnlyPendingWarrantsInSharedRoster(): void
    {
        $rosters = $this->getTableLocator()->get('WarrantRosters');
        $roster = $rosters->saveOrFail($rosters->newEntity([
            'name' => 'Mixed status roster',
            'approvals_required' => 2,
            'created_by' => self::ADMIN_MEMBER_ID,
        ]));
        $warrants = $this->getTableLocator()->get('Warrants');
        foreach ([Warrant::PENDING_STATUS, Warrant::REPLACED_STATUS] as $index => $status) {
            $warrants->saveOrFail($warrants->newEntity([
                'name' => 'Mixed status warrant ' . $index,
                'member_id' => self::TEST_MEMBER_BRYCE_ID,
                'warrant_roster_id' => $roster->id,
                'entity_type' => 'WarrantRosterApprovalContextTests',
                'entity_id' => 992000 + $index,
                'status' => $status,
                'start_on' => DateTime::now(),
                'expires_on' => DateTime::now()->addMonths(6),
                'created_by' => self::ADMIN_MEMBER_ID,
            ], ['accessibleFields' => ['*' => true]]));
        }
        $instance = new WorkflowInstance([
            'entity_type' => 'WarrantRosters',
            'entity_id' => $roster->id,
        ]);

        $context = (new WarrantRosterApprovalContextRenderer())->render($instance);
        $fields = array_column($context->getFields(), 'value', 'label');

        $this->assertSame('1', $fields['Warrant Count']);
        $this->assertStringContainsString('1 warrant(s)', $context->getDescription());
    }

    public function testCompletedContextRetainsHistoricalWarrantCount(): void
    {
        $rosters = $this->getTableLocator()->get('WarrantRosters');
        $roster = $rosters->saveOrFail($rosters->newEntity([
            'name' => 'Completed mixed status roster',
            'approvals_required' => 2,
            'status' => WarrantRoster::STATUS_APPROVED,
            'created_by' => self::ADMIN_MEMBER_ID,
        ], ['accessibleFields' => ['*' => true]]));
        $warrants = $this->getTableLocator()->get('Warrants');
        foreach ([Warrant::CURRENT_STATUS, Warrant::REPLACED_STATUS] as $index => $status) {
            $warrants->saveOrFail($warrants->newEntity([
                'name' => 'Completed status warrant ' . $index,
                'member_id' => self::TEST_MEMBER_BRYCE_ID,
                'warrant_roster_id' => $roster->id,
                'entity_type' => 'WarrantRosterApprovalContextTests',
                'entity_id' => 993000 + $index,
                'status' => $status,
                'start_on' => DateTime::now(),
                'expires_on' => DateTime::now()->addMonths(6),
                'created_by' => self::ADMIN_MEMBER_ID,
            ], ['accessibleFields' => ['*' => true]]));
        }
        $instance = new WorkflowInstance([
            'entity_type' => 'WarrantRosters',
            'entity_id' => $roster->id,
        ]);

        $context = (new WarrantRosterApprovalContextRenderer())->render($instance);
        $fields = array_column($context->getFields(), 'value', 'label');

        $this->assertSame('2', $fields['Warrant Count']);
        $this->assertStringContainsString('2 warrant(s)', $context->getDescription());
    }

    public function testContextWarnsAboutReportsMissedDuringTheOfficersTerm(): void
    {
        $officer = $this->getTableLocator()->get('Officers.Officers')->find()
            ->contain(['Members', 'Offices', 'Branches'])
            ->where(['Officers.member_id' => 2908, 'Officers.office_id' => 31, 'Officers.branch_id' => 29])
            ->firstOrFail();
        $officer->start_on = DateTime::now()->subMonths(6);
        $this->getTableLocator()->get('Officers.Officers')->saveOrFail($officer);
        $form = (new FormVersionService())->create(['name' => 'Renewal Check Report']);
        $obligations = $this->getTableLocator()->get('Reports.Obligations');
        foreach ([[2, Obligation::STATUS_OPEN], [3, Obligation::STATUS_SUBMITTED], [9, Obligation::STATUS_OPEN]] as [$ago, $status]) {
            $start = new Date('first day of -' . $ago . ' months');
            $obligation = $obligations->newEmptyEntity();
            $obligation->patch([
                'form_id' => $form->id,
                'office_id' => 31,
                'branch_id' => 29,
                'period_start' => $start,
                'period_end' => $start->addMonths(1)->subDays(1),
                'opens_at' => new DateTime($start->addMonths(1)->format('Y-m-d')),
                'due_at' => new DateTime($start->addMonths(1)->addDays(10)->format('Y-m-d')),
                'status' => $status,
            ], ['guard' => false]);
            $obligations->saveOrFail($obligation);
        }
        $rosters = $this->getTableLocator()->get('WarrantRosters');
        $roster = $rosters->saveOrFail($rosters->newEntity([
            'name' => 'Renewal roster',
            'approvals_required' => 1,
            'created_by' => self::ADMIN_MEMBER_ID,
        ]));
        $warrants = $this->getTableLocator()->get('Warrants');
        $warrants->saveOrFail($warrants->newEntity([
            'name' => 'Renewal warrant',
            'member_id' => 2908,
            'warrant_roster_id' => $roster->id,
            'entity_type' => 'Officers.Officers',
            'entity_id' => $officer->id,
            'status' => Warrant::PENDING_STATUS,
            'start_on' => DateTime::now(),
            'expires_on' => DateTime::now()->addMonths(6),
            'created_by' => self::ADMIN_MEMBER_ID,
        ], ['accessibleFields' => ['*' => true]]));

        $context = (new WarrantRosterApprovalContextRenderer())->render(new WorkflowInstance([
            'entity_type' => 'WarrantRosters',
            'entity_id' => $roster->id,
        ]));
        $fields = array_column($context->getFields(), 'value', 'label');
        $label = sprintf(
            'Missed reports: %s, %s (%s)',
            $officer->member->sca_name,
            $officer->office->name,
            $officer->branch->name,
        );

        $this->assertArrayHasKey($label, $fields);
        $this->assertSame(1, substr_count($fields[$label], 'Renewal Check Report'), 'Only the open report in the term');
    }
}
