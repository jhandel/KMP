<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Oversight for the Reports module (design sections 10 and 11): retention policies on forms, the record of
 * removed report data, and the permission to remove report data early.
 */
class AddReportsOversight extends BaseMigration
{
    private const REMOVE_PERMISSION = 'Can Remove Report Data';

    /**
     * Add the retention column, the removals table and the removal permission.
     *
     * @return void
     */
    public function up(): void
    {
        $this->table('reports_forms')
            ->addColumn('retention', 'jsonb', [
                'default' => null,
                'null' => true,
                'comment' => 'Months to keep: {"report": n|null, "sections": {"<section key>": n}}',
            ])
            ->update();

        $this->table('reports_submission_removals')
            ->addColumn('submission_id', 'integer', ['null' => false])
            ->addColumn('section_key', 'string', [
                'limit' => 63,
                'default' => null,
                'null' => true,
                'comment' => 'Null when the whole report was removed',
            ])
            ->addColumn('reason', 'string', ['limit' => 20, 'null' => false, 'comment' => 'retention or manual'])
            ->addColumn('note', 'text', ['default' => null, 'null' => true])
            ->addColumn('actor_member_id', 'integer', ['default' => null, 'null' => true])
            ->addColumn('removed_at', 'datetime', ['null' => false])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addIndex(['submission_id'], ['name' => 'idx_reports_submission_removals_submission'])
            ->addForeignKey('submission_id', 'reports_submissions', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_submission_removals_submission',
            ])
            ->addForeignKey('actor_member_id', 'members', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_submission_removals_actor',
            ])
            ->create();

        $this->addPermission(self::REMOVE_PERMISSION, 'canRemoveData');
    }

    /**
     * Drop the removals table, the retention column and the permission.
     *
     * @return void
     */
    public function down(): void
    {
        $id = $this->permissionId(self::REMOVE_PERMISSION);
        if ($id !== null) {
            foreach (['permission_policies', 'roles_permissions'] as $table) {
                $this->getQueryBuilder('delete')->delete($table)->where(['permission_id' => $id])->execute();
            }
            $this->getQueryBuilder('delete')->delete('permissions')->where(['id' => $id])->execute();
        }
        $this->table('reports_submission_removals')->drop()->save();
        $this->table('reports_forms')->removeColumn('retention')->update();
    }

    /**
     * Add a scoped permission bound to one SubmissionPolicy method. Granted to no role.
     */
    private function addPermission(string $name, string $policyMethod): void
    {
        if ($this->permissionId($name) === null) {
            $this->table('permissions')->insert([
                'name' => $name,
                'is_system' => true,
                'is_super_user' => false,
                'require_active_membership' => true,
                'require_active_background_check' => false,
                'require_min_age' => 0,
                'requires_warrant' => false,
                'created' => date('Y-m-d H:i:s'),
                'modified' => date('Y-m-d H:i:s'),
            ])->save();
        }
        $id = $this->permissionId($name);
        if ($id === null) {
            return;
        }
        $exists = $this->getQueryBuilder('select')
            ->select(['id'])
            ->from('permission_policies')
            ->where([
                'permission_id' => $id,
                'policy_class' => 'Reports\Policy\SubmissionPolicy',
                'policy_method' => $policyMethod,
            ])
            ->execute()
            ->fetch('assoc');
        if (!$exists) {
            $this->table('permission_policies')->insert([
                'permission_id' => $id,
                'policy_class' => 'Reports\Policy\SubmissionPolicy',
                'policy_method' => $policyMethod,
            ])->save();
        }
    }

    /**
     * Id of a permission by name, or null.
     */
    private function permissionId(string $name): ?int
    {
        $row = $this->getQueryBuilder('select')
            ->select(['id'])
            ->from('permissions')
            ->where(['name' => $name])
            ->execute()
            ->fetch('assoc');

        return $row ? (int)$row['id'] : null;
    }
}
