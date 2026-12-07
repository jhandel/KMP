<?php
declare(strict_types=1);

use Migrations\BaseMigration;

// phpcs:disable PSR1.Classes.ClassDeclaration.MissingNamespace
// phpcs:disable Squiz.Classes.ClassFileName.NoMatch

/**
 * Gathering changes for reports after gatherings (officer reports design section 12): which staff are responsible
 * for which activities and scheduled entries, and the branch that sponsors each activity at a gathering.
 */
class AddGatheringResponsibilitiesAndSponsors extends BaseMigration
{
    /**
     * Add the sponsoring branch and the responsibility table.
     *
     * @return void
     */
    public function up(): void
    {
        $this->table('gatherings_gathering_activities')
            ->addColumn('sponsoring_branch_id', 'integer', [
                'default' => null,
                'null' => true,
                'comment' => 'Branch that runs this activity at the gathering; null means the host branch',
            ])
            ->addIndex(['sponsoring_branch_id'], ['name' => 'idx_gga_sponsoring_branch'])
            ->addForeignKey('sponsoring_branch_id', 'branches', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_gga_sponsoring_branch',
            ])
            ->update();

        // One row per staff entry and activity or scheduled entry they are responsible for.
        $this->table('gathering_responsibilities')
            ->addColumn('gathering_staff_id', 'integer', ['null' => false])
            ->addColumn('gatherings_gathering_activity_id', 'integer', ['default' => null, 'null' => true])
            ->addColumn('gathering_scheduled_activity_id', 'integer', ['default' => null, 'null' => true])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addColumn('created_by', 'integer', ['default' => null, 'null' => true])
            ->addIndex(['gathering_staff_id'], ['name' => 'idx_gr_staff'])
            ->addIndex(['gatherings_gathering_activity_id'], ['name' => 'idx_gr_activity'])
            ->addIndex(['gathering_scheduled_activity_id'], ['name' => 'idx_gr_scheduled'])
            ->addForeignKey('gathering_staff_id', 'gathering_staff', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_gr_staff',
            ])
            ->addForeignKey('gatherings_gathering_activity_id', 'gatherings_gathering_activities', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_gr_activity',
            ])
            ->addForeignKey('gathering_scheduled_activity_id', 'gathering_scheduled_activities', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_gr_scheduled',
            ])
            ->create();

        $this->execute(
            'ALTER TABLE gathering_responsibilities ADD CONSTRAINT ck_gr_one_target CHECK ('
            . '(gatherings_gathering_activity_id IS NULL) <> (gathering_scheduled_activity_id IS NULL))',
        );
        $this->execute(
            'CREATE UNIQUE INDEX ux_gr_staff_activity ON gathering_responsibilities '
            . '(gathering_staff_id, gatherings_gathering_activity_id) '
            . 'WHERE gatherings_gathering_activity_id IS NOT NULL',
        );
        $this->execute(
            'CREATE UNIQUE INDEX ux_gr_staff_scheduled ON gathering_responsibilities '
            . '(gathering_staff_id, gathering_scheduled_activity_id) WHERE gathering_scheduled_activity_id IS NOT NULL',
        );
    }

    /**
     * Remove the responsibility table and the sponsoring branch.
     *
     * @return void
     */
    public function down(): void
    {
        $this->table('gathering_responsibilities')->drop()->save();
        $this->table('gatherings_gathering_activities')
            ->dropForeignKey('sponsoring_branch_id')
            ->removeIndexByName('idx_gga_sponsoring_branch')
            ->removeColumn('sponsoring_branch_id')
            ->update();
    }
}
