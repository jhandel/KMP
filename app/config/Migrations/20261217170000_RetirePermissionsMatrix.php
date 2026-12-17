<?php
declare(strict_types=1);

use Migrations\BaseMigration;

// phpcs:disable PSR1.Classes.ClassDeclaration.MissingNamespace
// phpcs:disable Squiz.Classes.ClassFileName.NoMatch

class RetirePermissionsMatrix extends BaseMigration
{
    /**
     * Remove only the retired assignments so policy exports no longer include them.
     */
    public function up(): void
    {
        $this->getQueryBuilder('delete')
            ->delete('permission_policies')
            ->where([
                'policy_class IN' => ['App\Policy\PermissionPolicy', 'App\Policy\PermissionsTablePolicy'],
                'policy_method' => 'canMatrix',
            ])
            ->execute();
    }

    /**
     * A rollback cannot reconstruct each tenant's former grants safely.
     */
    public function down(): void
    {
    }
}
