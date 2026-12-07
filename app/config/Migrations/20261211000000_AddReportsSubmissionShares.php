<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Members a report's people chose to tell about it (design section 10). They get the submitted email and
 * can read the report. The recipient record also says whether an email went to each recipient.
 */
class AddReportsSubmissionShares extends BaseMigration
{
    /**
     * @return void
     */
    public function up(): void
    {
        $this->table('reports_submission_shares')
            ->addColumn('submission_id', 'integer', ['null' => false])
            ->addColumn('member_id', 'integer', ['null' => false])
            ->addColumn('added_by', 'integer', ['default' => null, 'null' => true])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addIndex(
                ['submission_id', 'member_id'],
                ['unique' => true, 'name' => 'ux_reports_submission_shares_member'],
            )
            ->addIndex(['member_id'], ['name' => 'idx_reports_submission_shares_member'])
            ->addForeignKey('submission_id', 'reports_submissions', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_submission_shares_submission',
            ])
            ->addForeignKey('member_id', 'members', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_submission_shares_member',
            ])
            ->addForeignKey('added_by', 'members', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_submission_shares_added_by',
            ])
            ->create();

        // False for an office that had no address to write to: its holders read the report in KMP.
        $this->table('reports_submission_recipients')
            ->addColumn('emailed', 'boolean', ['default' => true, 'null' => false])
            ->addIndex(['office_id', 'branch_id'], ['name' => 'idx_reports_submission_recipients_seat'])
            ->update();
    }

    /**
     * @return void
     */
    public function down(): void
    {
        $this->table('reports_submission_recipients')
            ->removeIndexByName('idx_reports_submission_recipients_seat')
            ->removeColumn('emailed')
            ->update();
        $this->table('reports_submission_shares')->drop()->save();
    }
}
