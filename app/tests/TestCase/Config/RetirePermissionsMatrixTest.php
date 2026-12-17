<?php
declare(strict_types=1);

namespace App\Test\TestCase\Config;

use App\Policy\PermissionPolicy;
use App\Policy\PermissionsTablePolicy;
use App\Test\TestCase\BaseTestCase;
use Migrations\Migration\Environment;
use RetirePermissionsMatrix;

class RetirePermissionsMatrixTest extends BaseTestCase
{
    public function testOnlyRetiredGrantsAreRemoved(): void
    {
        require_once ROOT . '/config/Migrations/20261217170000_RetirePermissionsMatrix.php';
        $adapter = (new Environment('retired-permissions-matrix-test', ['connection' => 'test']))->getAdapter();
        $migration = (new RetirePermissionsMatrix(20261217170000))->setAdapter($adapter);
        $policies = $this->getTableLocator()->get('PermissionPolicies');
        $permission = $this->getTableLocator()->get('Permissions')->find()
            ->where(['is_super_user' => false])->firstOrFail();
        $rows = [
            [PermissionPolicy::class, 'canMatrix', false],
            [PermissionsTablePolicy::class, 'canMatrix', false],
            [PermissionPolicy::class, 'canUpdatePolicy', true],
            ['Example\Policy\OtherPolicy', 'canMatrix', true],
        ];
        foreach ($rows as [$class, $method]) {
            $policies->getConnection()->insert('permission_policies', [
                'permission_id' => $permission->id,
                'policy_class' => $class,
                'policy_method' => $method,
            ]);
        }

        $migration->up();
        $migration->up();
        foreach ($rows as [$class, $method, $shouldRemain]) {
            $this->assertSame($shouldRemain, $policies->exists([
                'permission_id' => $permission->id,
                'policy_class' => $class,
                'policy_method' => $method,
            ]), $class . '::' . $method);
        }
    }
}
