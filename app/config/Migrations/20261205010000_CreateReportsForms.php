<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Report forms and their versions (Reports module, design section 4).
 *
 * A form owns an ordered list of versions. A version's `schema` is frozen once `published_at`
 * is set; at most one unpublished draft exists per form. Later phases add the scheduling,
 * filing, routing and retention columns to `reports_forms`.
 */
class CreateReportsForms extends BaseMigration
{
    /** Create the tables. */
    public function up(): void
    {
        $this->table('reports_forms')
            ->addColumn('name', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('slug', 'string', [
                'limit' => 120,
                'null' => false,
                'comment' => 'Stable identifier derived from the first name',
            ])
            ->addColumn('description', 'text', ['default' => null, 'null' => true])
            ->addColumn('category', 'string', ['limit' => 100, 'default' => null, 'null' => true])
            ->addColumn('department_id', 'integer', [
                'default' => null,
                'null' => true,
                'comment' => 'Owning department, which decides who can edit the form',
            ])
            ->addColumn('current_version_id', 'integer', [
                'default' => null,
                'null' => true,
                'comment' => 'Latest published version',
            ])
            ->addColumn('retired_at', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addColumn('modified', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('created_by', 'integer', ['default' => null, 'null' => true])
            ->addColumn('modified_by', 'integer', ['default' => null, 'null' => true])
            ->addIndex(['slug'], ['unique' => true, 'name' => 'ux_reports_forms_slug'])
            // No foreign key to officers_departments: deploy scripts still run a plain core migrate
            // before the module streams on a brand-new database (module-integration.md follow-ups).
            // The table's application rules check the department instead.
            ->addIndex(['department_id'], ['name' => 'idx_reports_forms_department'])
            ->create();

        $this->table('reports_form_versions')
            ->addColumn('form_id', 'integer', ['null' => false])
            ->addColumn('version', 'integer', ['null' => false])
            ->addColumn('schema', 'jsonb', ['null' => false])
            ->addColumn('change_summary', 'text', ['default' => null, 'null' => true])
            ->addColumn('published_at', 'datetime', [
                'default' => null,
                'null' => true,
                'comment' => 'Null while the version is a draft',
            ])
            ->addColumn('published_by', 'integer', [
                'default' => null,
                'null' => true,
                'comment' => 'Nullable because training copies configuration without its members',
            ])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addColumn('modified', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('created_by', 'integer', ['default' => null, 'null' => true])
            ->addColumn('modified_by', 'integer', ['default' => null, 'null' => true])
            ->addIndex(['form_id', 'version'], ['unique' => true, 'name' => 'ux_reports_form_versions_number'])
            ->addForeignKey('form_id', 'reports_forms', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_form_versions_form',
            ])
            ->addForeignKey('published_by', 'members', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_form_versions_published_by',
            ])
            ->create();

        $this->execute(
            'CREATE UNIQUE INDEX ux_reports_form_versions_one_draft
                ON reports_form_versions (form_id) WHERE published_at IS NULL',
        );

        $this->table('reports_forms')
            ->addForeignKey('current_version_id', 'reports_form_versions', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_forms_current_version',
            ])
            ->update();
    }

    /** Drop the tables. */
    public function down(): void
    {
        $this->table('reports_forms')->dropForeignKey('current_version_id')->update();
        $this->table('reports_form_versions')->drop()->save();
        $this->table('reports_forms')->drop()->save();
    }
}
