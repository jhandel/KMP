<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Add the "Manage Report Forms" permission for the Reports form designer.
 *
 * Not granted to any role: kingdoms grant it to department-head offices or administrators.
 * Without a Global scope a holder edits only forms of departments they head (FormPolicy).
 */
class AddManageReportFormsPermission extends BaseMigration
{
    private const NAME = 'Manage Report Forms';

    private const POLICIES = [
        ['Reports\Policy\FormsTablePolicy', 'canIndex'],
        ['Reports\Policy\FormsTablePolicy', 'canAdd'],
        ['Reports\Policy\FormsTablePolicy', 'canGridData'],
        ['Reports\Policy\FormPolicy', 'canView'],
        ['Reports\Policy\FormPolicy', 'canEdit'],
        ['Reports\Policy\FormPolicy', 'canPublish'],
        ['Reports\Policy\FormPolicy', 'canRetire'],
        ['Reports\Policy\FormPolicy', 'canDelete'],
    ];

    /** Add the permission and its policies. */
    public function up(): void
    {
        $permissionId = $this->permissionId();
        if ($permissionId === null) {
            $this->table('permissions')->insert([
                'name' => self::NAME,
                'is_system' => true,
                'is_super_user' => false,
                'require_active_membership' => true,
                'require_active_background_check' => false,
                'require_min_age' => 0,
                'requires_warrant' => false,
                'created' => date('Y-m-d H:i:s'),
                'modified' => date('Y-m-d H:i:s'),
            ])->save();
            $permissionId = $this->permissionId();
        }
        if ($permissionId === null) {
            return;
        }

        foreach (self::POLICIES as [$class, $method]) {
            $exists = $this->getQueryBuilder('select')
                ->select(['id'])
                ->from('permission_policies')
                ->where(['permission_id' => $permissionId, 'policy_class' => $class, 'policy_method' => $method])
                ->execute()
                ->fetch('assoc');
            if (!$exists) {
                $this->table('permission_policies')->insert([
                    'permission_id' => $permissionId,
                    'policy_class' => $class,
                    'policy_method' => $method,
                ])->save();
            }
        }
    }

    /** Remove the permission, its policies and role grants. */
    public function down(): void
    {
        $permissionId = $this->permissionId();
        if ($permissionId === null) {
            return;
        }
        foreach (['permission_policies', 'roles_permissions'] as $table) {
            $this->getQueryBuilder('delete')->delete($table)->where(['permission_id' => $permissionId])->execute();
        }
        $this->getQueryBuilder('delete')->delete('permissions')->where(['id' => $permissionId])->execute();
    }

    /**
     * Id of the permission, or null when it doesn't exist yet.
     */
    private function permissionId(): ?int
    {
        $row = $this->getQueryBuilder('select')
            ->select(['id'])
            ->from('permissions')
            ->where(['name' => self::NAME])
            ->execute()
            ->fetch('assoc');

        return $row ? (int)$row['id'] : null;
    }
}
