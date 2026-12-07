<?php
declare(strict_types=1);

use Migrations\BaseMigration;

// phpcs:disable PSR1.Classes.ClassDeclaration.MissingNamespace
// phpcs:disable Squiz.Classes.ClassFileName.NoMatch

/**
 * Reports phase 8 (design section 12): triggers that expect a report after gatherings with chosen activities,
 * and on each obligation the gathering it came from and the branch it is about.
 */
class AddReportsTriggers extends BaseMigration
{
    /**
     * Create the triggers table and the gathering columns on obligations.
     *
     * @return void
     */
    public function up(): void
    {
        $this->table('reports_triggers')
            ->addColumn('form_id', 'integer', ['null' => false])
            ->addColumn('trigger_type', 'string', [
                'limit' => 40,
                'default' => 'gathering_with_activity',
                'null' => false,
            ])
            ->addColumn('granularity', 'string', [
                'limit' => 30,
                'default' => 'gathering_activity',
                'null' => false,
                'comment' => 'gathering | gathering_activity | scheduled_activity',
            ])
            ->addColumn('config', 'jsonb', [
                'default' => null,
                'null' => true,
                'comment' => '{"activity_ids", "activity_types", "exclude_gathering_type_ids", "office_map", '
                    . '"default_office_ids"}',
            ])
            ->addColumn('due_offset_days', 'integer', ['default' => 14, 'null' => false])
            ->addColumn('active', 'boolean', ['default' => true, 'null' => false])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addColumn('modified', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('created_by', 'integer', ['default' => null, 'null' => true])
            ->addColumn('modified_by', 'integer', ['default' => null, 'null' => true])
            ->addIndex(['form_id'], ['name' => 'idx_reports_triggers_form'])
            ->addForeignKey('form_id', 'reports_forms', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_triggers_form',
            ])
            ->create();

        $this->table('reports_obligations')
            ->addColumn('gathering_id', 'integer', [
                'default' => null,
                'null' => true,
                'comment' => 'Gathering a triggered report is about',
            ])
            ->addColumn('anchor_branch_id', 'integer', [
                'default' => null,
                'null' => true,
                'comment' => 'Branch a triggered report is about: the activity\'s sponsor, or the host branch',
            ])
            ->addIndex(['gathering_id'], ['name' => 'idx_reports_obligations_gathering'])
            ->addForeignKey('trigger_id', 'reports_triggers', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_obligations_trigger',
            ])
            ->addForeignKey('gathering_id', 'gatherings', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_obligations_gathering',
            ])
            ->addForeignKey('anchor_branch_id', 'branches', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_obligations_anchor_branch',
            ])
            ->update();

        // One obligation per trigger and source, so the generator and the gathering hooks agree.
        $this->execute(
            'CREATE UNIQUE INDEX ux_reports_obligations_trigger_source
                ON reports_obligations (trigger_id, gathering_id, source_type, source_id)
                WHERE trigger_id IS NOT NULL',
        );
    }

    /**
     * Drop the triggers table and the gathering columns. Triggered obligations are deleted first.
     *
     * @return void
     */
    public function down(): void
    {
        $this->execute('DROP INDEX IF EXISTS ux_reports_obligations_trigger_source');
        $this->execute('DELETE FROM reports_obligations WHERE trigger_id IS NOT NULL');
        $this->table('reports_obligations')
            ->dropForeignKey('trigger_id')
            ->dropForeignKey('gathering_id')
            ->dropForeignKey('anchor_branch_id')
            ->removeIndexByName('idx_reports_obligations_gathering')
            ->removeColumn('gathering_id')
            ->removeColumn('anchor_branch_id')
            ->update();
        $this->table('reports_triggers')->drop()->save();
    }
}
