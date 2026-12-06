<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Schedules, obligations and submissions for the Reports module (design sections 4, 8, 9 and 11).
 *
 * Phase 3 fills obligations on demand when an eligible filer opens a period; phase 4's generator
 * creates the same rows ahead of time. Recipients and retention removals arrive with notifications
 * and retention.
 */
class CreateReportsFiling extends BaseMigration
{
    /** Create the tables and the two viewing permissions. */
    public function up(): void
    {
        $this->table('reports_schedules')
            ->addColumn('form_id', 'integer', ['null' => false])
            ->addColumn('office_id', 'integer', ['null' => false])
            ->addColumn('cadence', 'string', [
                'limit' => 20,
                'null' => false,
                'comment' => 'monthly, quarterly, half_yearly or annual',
            ])
            ->addColumn('period_anchor_month', 'smallinteger', ['default' => 1, 'null' => false])
            ->addColumn('due_offset_days', 'integer', ['default' => 10, 'null' => false])
            ->addColumn('todo_lead_days', 'integer', ['default' => 14, 'null' => false])
            ->addColumn('reminder_days', 'jsonb', ['default' => null, 'null' => true])
            ->addColumn('allow_deputies', 'boolean', ['default' => false, 'null' => false])
            ->addColumn('stand_in_policy', 'string', [
                'limit' => 30,
                'default' => 'upline_only',
                'null' => false,
                'comment' => 'no_one, upline_only, other_officer, authorized_for_activity or any_member',
            ])
            ->addColumn('stand_in_config', 'jsonb', ['default' => null, 'null' => true])
            ->addColumn('vacancy_grace_months', 'integer', ['default' => 12, 'null' => false])
            ->addColumn('upline_notice', 'string', ['limit' => 20, 'default' => 'digest', 'null' => false])
            ->addColumn('extra_recipients', 'jsonb', ['default' => null, 'null' => true])
            ->addColumn('starts_on', 'date', ['default' => null, 'null' => true])
            ->addColumn('ends_on', 'date', ['default' => null, 'null' => true])
            ->addColumn('active', 'boolean', ['default' => true, 'null' => false])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addColumn('modified', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('created_by', 'integer', ['default' => null, 'null' => true])
            ->addColumn('modified_by', 'integer', ['default' => null, 'null' => true])
            ->addIndex(['form_id', 'office_id'], ['unique' => true, 'name' => 'ux_reports_schedules_form_office'])
            ->addIndex(['office_id'], ['name' => 'idx_reports_schedules_office'])
            ->addForeignKey('form_id', 'reports_forms', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_schedules_form',
            ])
            ->addForeignKey('office_id', 'officers_offices', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_schedules_office',
            ])
            ->create();

        $this->table('reports_obligations')
            ->addColumn('form_id', 'integer', ['null' => false])
            ->addColumn('schedule_id', 'integer', ['default' => null, 'null' => true])
            ->addColumn('trigger_id', 'integer', ['default' => null, 'null' => true])
            ->addColumn('source_type', 'string', ['limit' => 100, 'default' => null, 'null' => true])
            ->addColumn('source_id', 'integer', ['default' => null, 'null' => true])
            ->addColumn('office_id', 'integer', ['null' => false])
            ->addColumn('branch_id', 'integer', ['null' => false])
            ->addColumn('warrant_period_id', 'integer', ['default' => null, 'null' => true])
            ->addColumn('period_start', 'date', ['default' => null, 'null' => true])
            ->addColumn('period_end', 'date', ['default' => null, 'null' => true])
            ->addColumn('opens_at', 'datetime', ['null' => false])
            ->addColumn('due_at', 'datetime', ['null' => false])
            ->addColumn('status', 'string', [
                'limit' => 20,
                'default' => 'open',
                'null' => false,
                'comment' => 'upcoming, open, submitted, excused or cancelled',
            ])
            ->addColumn('submission_id', 'integer', ['default' => null, 'null' => true])
            ->addColumn('excused_by', 'integer', ['default' => null, 'null' => true])
            ->addColumn('excused_reason', 'text', ['default' => null, 'null' => true])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addColumn('modified', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('created_by', 'integer', ['default' => null, 'null' => true])
            ->addColumn('modified_by', 'integer', ['default' => null, 'null' => true])
            ->addIndex(['office_id', 'branch_id'], ['name' => 'idx_reports_obligations_office_branch'])
            ->addIndex(['status', 'due_at'], ['name' => 'idx_reports_obligations_status_due'])
            ->addForeignKey('form_id', 'reports_forms', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_obligations_form',
            ])
            ->addForeignKey('schedule_id', 'reports_schedules', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_obligations_schedule',
            ])
            ->addForeignKey('office_id', 'officers_offices', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_obligations_office',
            ])
            ->addForeignKey('branch_id', 'branches', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_obligations_branch',
            ])
            ->addForeignKey('excused_by', 'members', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_obligations_excused_by',
            ])
            ->create();
        // One obligation per schedule, branch and period, so on-demand creation and the generator agree.
        $this->execute(
            'CREATE UNIQUE INDEX ux_reports_obligations_schedule_period
                ON reports_obligations (schedule_id, branch_id, period_start) WHERE schedule_id IS NOT NULL',
        );

        $this->table('reports_submissions')
            ->addColumn('form_id', 'integer', ['null' => false])
            ->addColumn('form_version_id', 'integer', ['null' => false])
            ->addColumn('obligation_id', 'integer', ['default' => null, 'null' => true])
            ->addColumn('parent_submission_id', 'integer', ['default' => null, 'null' => true])
            ->addColumn('gathering_id', 'integer', ['default' => null, 'null' => true])
            ->addColumn('office_id', 'integer', ['null' => false])
            ->addColumn('branch_id', 'integer', ['null' => false])
            ->addColumn('officer_id', 'integer', [
                'default' => null,
                'null' => true,
                'comment' => "The filer's officer assignment, when they filed as an office holder",
            ])
            ->addColumn('submitted_by_member_id', 'integer', ['default' => null, 'null' => true])
            ->addColumn('submitted_capacity', 'string', [
                'limit' => 30,
                'default' => null,
                'null' => true,
                'comment' => 'officer, emergency_replacement, deputy, past_holder, stand_in, upline, '
                    . 'responsible_staff, authorized or member',
            ])
            ->addColumn('status', 'string', [
                'limit' => 20,
                'default' => 'draft',
                'null' => false,
                'comment' => 'draft, submitted or returned',
            ])
            ->addColumn('answers', 'jsonb', ['null' => false])
            ->addColumn('period_start', 'date', ['default' => null, 'null' => true])
            ->addColumn('period_end', 'date', ['default' => null, 'null' => true])
            ->addColumn('submitted_at', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('reviewed_by_member_id', 'integer', ['default' => null, 'null' => true])
            ->addColumn('reviewed_at', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addColumn('modified', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('created_by', 'integer', ['default' => null, 'null' => true])
            ->addColumn('modified_by', 'integer', ['default' => null, 'null' => true])
            ->addIndex(['office_id', 'branch_id'], ['name' => 'idx_reports_submissions_office_branch'])
            ->addIndex(['submitted_by_member_id'], ['name' => 'idx_reports_submissions_submitter'])
            ->addIndex(['gathering_id'], ['name' => 'idx_reports_submissions_gathering'])
            ->addForeignKey('form_id', 'reports_forms', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_submissions_form',
            ])
            ->addForeignKey('form_version_id', 'reports_form_versions', 'id', [
                'delete' => 'RESTRICT',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_submissions_version',
            ])
            ->addForeignKey('obligation_id', 'reports_obligations', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_submissions_obligation',
            ])
            ->addForeignKey('parent_submission_id', 'reports_submissions', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_submissions_parent',
            ])
            ->addForeignKey('office_id', 'officers_offices', 'id', [
                'delete' => 'RESTRICT',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_submissions_office',
            ])
            ->addForeignKey('branch_id', 'branches', 'id', [
                'delete' => 'RESTRICT',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_submissions_branch',
            ])
            ->addForeignKey('officer_id', 'officers_officers', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_submissions_officer',
            ])
            ->addForeignKey('submitted_by_member_id', 'members', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_submissions_submitter',
            ])
            ->addForeignKey('reviewed_by_member_id', 'members', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_submissions_reviewer',
            ])
            ->create();
        // An obligation has one report, which is returned and resubmitted rather than replaced.
        $this->execute(
            'CREATE UNIQUE INDEX ux_reports_submissions_obligation
                ON reports_submissions (obligation_id) WHERE obligation_id IS NOT NULL',
        );

        $this->table('reports_obligations')
            ->addForeignKey('submission_id', 'reports_submissions', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_obligations_submission',
            ])
            ->update();

        $this->table('reports_submission_references')
            ->addColumn('submission_id', 'integer', ['null' => false])
            ->addColumn('field_key', 'string', ['limit' => 120, 'null' => false])
            ->addColumn('entity_type', 'string', ['limit' => 100, 'null' => false])
            ->addColumn('entity_id', 'integer', ['null' => false])
            ->addColumn('position', 'integer', ['default' => 0, 'null' => false])
            ->addIndex(['submission_id', 'field_key'], ['name' => 'idx_reports_submission_references_field'])
            ->addIndex(['entity_type', 'entity_id'], ['name' => 'idx_reports_submission_references_entity'])
            ->addForeignKey('submission_id', 'reports_submissions', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_submission_references_submission',
            ])
            ->create();

        $this->table('reports_submission_values')
            ->addColumn('submission_id', 'integer', ['null' => false])
            ->addColumn('field_key', 'string', ['limit' => 120, 'null' => false])
            ->addColumn('entity_type', 'string', ['limit' => 100, 'default' => null, 'null' => true])
            ->addColumn('entity_id', 'integer', [
                'default' => null,
                'null' => true,
                'comment' => 'Null for block totals',
            ])
            ->addColumn('name', 'string', ['limit' => 120, 'null' => false])
            ->addColumn('value', 'jsonb', ['default' => null, 'null' => true])
            ->addIndex(['submission_id', 'field_key'], ['name' => 'idx_reports_submission_values_field'])
            ->addForeignKey('submission_id', 'reports_submissions', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_submission_values_submission',
            ])
            ->create();

        $this->table('reports_submission_revisions')
            ->addColumn('submission_id', 'integer', ['null' => false])
            ->addColumn('revision', 'integer', ['null' => false])
            ->addColumn('action', 'string', [
                'limit' => 20,
                'null' => false,
                'comment' => 'submitted, returned, resubmitted, corrected or reviewed',
            ])
            ->addColumn('answers', 'jsonb', ['default' => null, 'null' => true])
            ->addColumn('comment', 'text', ['default' => null, 'null' => true])
            ->addColumn('actor_member_id', 'integer', ['default' => null, 'null' => true])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addIndex(['submission_id', 'revision'], ['unique' => true, 'name' => 'ux_reports_submission_revisions'])
            ->addForeignKey('submission_id', 'reports_submissions', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_submission_revisions_submission',
            ])
            ->addForeignKey('actor_member_id', 'members', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_submission_revisions_actor',
            ])
            ->create();

        $this->table('reports_view_log')
            ->addColumn('submission_id', 'integer', ['null' => false])
            ->addColumn('member_id', 'integer', ['default' => null, 'null' => true])
            ->addColumn('viewed_at', 'datetime', ['null' => false])
            ->addColumn('showed_sensitive', 'boolean', ['default' => false, 'null' => false])
            ->addIndex(['submission_id', 'viewed_at'], ['name' => 'idx_reports_view_log_submission'])
            ->addForeignKey('submission_id', 'reports_submissions', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_view_log_submission',
            ])
            ->addForeignKey('member_id', 'members', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_view_log_member',
            ])
            ->create();

        $this->addPermission('Can View All Submitted Reports', 'canViewAllSubmitted');
        $this->addPermission('Can View Sensitive Report Fields', 'canViewSensitive');
    }

    /** Drop the tables and the permissions. */
    public function down(): void
    {
        foreach (['Can View All Submitted Reports', 'Can View Sensitive Report Fields'] as $name) {
            $id = $this->permissionId($name);
            if ($id === null) {
                continue;
            }
            foreach (['permission_policies', 'roles_permissions'] as $table) {
                $this->getQueryBuilder('delete')->delete($table)->where(['permission_id' => $id])->execute();
            }
            $this->getQueryBuilder('delete')->delete('permissions')->where(['id' => $id])->execute();
        }
        $this->table('reports_obligations')->dropForeignKey('submission_id')->update();
        foreach (
            [
                'reports_view_log',
                'reports_submission_revisions',
                'reports_submission_values',
                'reports_submission_references',
                'reports_submissions',
                'reports_obligations',
                'reports_schedules',
            ] as $table
        ) {
            $this->table($table)->drop()->save();
        }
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
