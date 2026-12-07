<?php
declare(strict_types=1);

use Migrations\BaseMigration;

// phpcs:disable PSR1.Classes.ClassDeclaration.MissingNamespace
// phpcs:disable Squiz.Classes.ClassFileName.NoMatch

/**
 * The shared report form library (Reports design section 6): templates platform admins publish for every
 * kingdom, and forms kingdoms submit for consideration.
 */
class CreateReportFormTemplates extends BaseMigration
{
    /**
     * Create the template and submission tables.
     *
     * @return void
     */
    public function change(): void
    {
        $this->table('report_form_templates', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid', ['null' => false])
            ->addColumn('slug', 'string', ['limit' => 120, 'null' => false])
            ->addColumn('name', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('description', 'text', ['null' => true])
            ->addColumn('category', 'string', ['limit' => 100, 'null' => true])
            ->addColumn('department', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('document', 'jsonb', ['null' => false])
            ->addColumn('version', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('change_summary', 'text', ['null' => true])
            ->addColumn('status', 'string', ['limit' => 20, 'null' => false, 'default' => 'published'])
            ->addColumn('published_by', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('published_at', 'datetime', ['null' => false])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->addColumn('modified_at', 'datetime', ['null' => true])
            ->addIndex(['slug'], ['unique' => true, 'name' => 'ux_report_form_templates_slug'])
            ->addIndex(['status', 'name'], ['name' => 'ix_report_form_templates_status'])
            ->create();

        $this->table('report_form_template_submissions', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid', ['null' => false])
            ->addColumn('tenant_id', 'string', ['limit' => 36, 'null' => true])
            ->addColumn('tenant_slug', 'string', ['limit' => 80, 'null' => false])
            ->addColumn('tenant_name', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('form_name', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('document', 'jsonb', ['null' => false])
            ->addColumn('note', 'text', ['null' => true])
            ->addColumn('submitted_by_name', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('submitted_by_email', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('status', 'string', ['limit' => 20, 'null' => false, 'default' => 'pending'])
            ->addColumn('template_id', 'uuid', ['null' => true])
            ->addColumn('review_note', 'text', ['null' => true])
            ->addColumn('reviewed_by', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('reviewed_at', 'datetime', ['null' => true])
            ->addColumn('submitted_at', 'datetime', ['null' => false])
            ->addIndex(['status', 'submitted_at'], ['name' => 'ix_report_form_template_submissions_status'])
            ->addForeignKey('template_id', 'report_form_templates', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_report_form_template_submissions_template',
            ])
            ->create();
    }
}
