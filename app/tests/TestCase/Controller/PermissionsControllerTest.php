<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Test\TestCase\Support\HttpIntegrationTestCase;

class PermissionsControllerTest extends HttpIntegrationTestCase
{
    public function testRetiredMatrixRedirectsToPermissions(): void
    {
        $this->authenticateAsSuperUser();
        $this->get('/permissions/matrix');
        $this->assertResponseCode(302);
        $this->assertRedirect('/permissions');
    }

    public function testPermissionRecordStillOffersPolicyManagement(): void
    {
        $this->authenticateAsSuperUser();
        $permission = $this->getTableLocator()->get('Permissions')->find()
            ->where(['is_super_user' => false])->firstOrFail();
        $this->get('/permissions/view/' . $permission->id);

        $this->assertResponseOk();
        $this->assertResponseContains('id="nav-policies-tab"');
        $this->assertResponseContains('data-permission-manage-policies-url-value=');
        $this->assertResponseContains('data-method-name="canUpdatePolicy"');
        $this->assertResponseNotContains('data-method-name="canMatrix"');
    }
}
