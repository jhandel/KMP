<?php
declare(strict_types=1);

namespace Reports\Test\TestCase\Policy;

use App\KMP\KmpIdentityInterface;
use App\Model\Entity\Permission;
use App\Test\TestCase\BaseTestCase;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\DateTime;
use Reports\Model\Entity\Form;
use Reports\Policy\FormPolicy;
use Reports\Policy\FormsTablePolicy;

/**
 * Department ownership for report forms (design decision 5).
 */
class FormPolicyTest extends BaseTestCase
{
    private const MARTIAL_OFFICE_ID = 3;

    private const SENESCHAL_OFFICE_ID = 28;

    private const MEMBER_ID = self::TEST_MEMBER_BRYCE_ID;

    private int $martialDepartmentId;

    private int $seneschalDepartmentId;

    protected function setUp(): void
    {
        parent::setUp();
        $offices = $this->getTableLocator()->get('Officers.Offices');
        $this->martialDepartmentId = (int)$offices->get(self::MARTIAL_OFFICE_ID)->department_id;
        $this->seneschalDepartmentId = (int)$offices->get(self::SENESCHAL_OFFICE_ID)->department_id;
        $this->assertNotSame($this->martialDepartmentId, $this->seneschalDepartmentId);
    }

    public function testNoGrantMeansNoAccess(): void
    {
        $user = $this->user(null);
        $form = $this->form($this->martialDepartmentId);

        $this->assertFalse((new FormPolicy())->canView($user, $form));
        $this->assertFalse((new FormPolicy())->canEdit($user, $form));
        $this->assertFalse((new FormsTablePolicy())->canIndex($user, $this->getTableLocator()->get('Reports.Forms')));
    }

    public function testGlobalGrantEditsEveryDepartment(): void
    {
        $user = $this->user(Permission::SCOPE_GLOBAL);
        $policy = new FormPolicy();

        $this->assertTrue($policy->canEdit($user, $this->form($this->martialDepartmentId)));
        $this->assertTrue($policy->canPublish($user, $this->form($this->seneschalDepartmentId)));
        $this->assertTrue($policy->canRetire($user, $this->form(null)));
    }

    public function testDepartmentHeadEditsOnlyTheirDepartment(): void
    {
        $this->appoint(self::MARTIAL_OFFICE_ID, self::KINGDOM_BRANCH_ID);
        $user = $this->user(Permission::SCOPE_BRANCH_ONLY);
        $policy = new FormPolicy();

        $this->assertTrue($policy->canView($user, $this->form($this->seneschalDepartmentId)));
        $this->assertTrue($policy->canEdit($user, $this->form($this->martialDepartmentId)));
        $this->assertTrue($policy->canDelete($user, $this->form($this->martialDepartmentId)));
        $this->assertFalse($policy->canEdit($user, $this->form($this->seneschalDepartmentId)));
        $this->assertFalse($policy->canPublish($user, $this->form(null)));
        $this->assertTrue($policy->canUseDepartment($user, $this->martialDepartmentId));
        $this->assertFalse($policy->canUseDepartment($user, null));
    }

    public function testLocalOfficeIsNotADepartmentHead(): void
    {
        $this->appoint(self::MARTIAL_OFFICE_ID, self::TEST_BRANCH_LOCAL_ID);
        $user = $this->user(Permission::SCOPE_BRANCH_AND_CHILDREN);

        $this->assertFalse((new FormPolicy())->canEdit($user, $this->form($this->martialDepartmentId)));
    }

    public function testExpiredOfficeIsNotADepartmentHead(): void
    {
        $this->appoint(self::MARTIAL_OFFICE_ID, self::KINGDOM_BRANCH_ID, expired: true);
        $user = $this->user(Permission::SCOPE_BRANCH_ONLY);

        $this->assertFalse((new FormPolicy())->canEdit($user, $this->form($this->martialDepartmentId)));
    }

    private function form(?int $departmentId): Form
    {
        $form = new Form(['department_id' => $departmentId], ['guard' => false]);
        $form->setNew(false);

        return $form;
    }

    private function appoint(int $officeId, int $branchId, bool $expired = false): void
    {
        $now = DateTime::now();
        ConnectionManager::get('test')->insert('officers_officers', [
            'member_id' => self::MEMBER_ID,
            'branch_id' => $branchId,
            'office_id' => $officeId,
            'status' => $expired ? 'Expired' : 'Current',
            'start_on' => $now->subYears(2)->format('Y-m-d H:i:s'),
            'expires_on' => ($expired ? $now->subDays(1) : $now->addYears(1))->format('Y-m-d H:i:s'),
            'approver_id' => self::ADMIN_MEMBER_ID,
            'approval_date' => $now->format('Y-m-d H:i:s'),
            'created' => $now->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * A member holding `Manage Report Forms` at the given scope, or nothing when null.
     */
    private function user(?string $scope): KmpIdentityInterface
    {
        $policies = [];
        if ($scope !== null) {
            $grant = (object)[
                'scoping_rule' => $scope,
                'branch_ids' => $scope === Permission::SCOPE_GLOBAL ? [] : [self::KINGDOM_BRANCH_ID],
                'entity_id' => null,
                'entity_type' => 'Direct Grant',
            ];
            foreach (['canView', 'canEdit', 'canPublish', 'canRetire', 'canDelete'] as $method) {
                $policies[FormPolicy::class][$method] = $grant;
            }
            foreach (['canIndex', 'canAdd', 'canGridData'] as $method) {
                $policies[FormsTablePolicy::class][$method] = $grant;
            }
        }
        $user = $this->createMock(KmpIdentityInterface::class);
        $user->method('isSuperUser')->willReturn(false);
        $user->method('getIdentifier')->willReturn(self::MEMBER_ID);
        $user->method('getPolicies')->willReturn($policies);

        return $user;
    }
}
