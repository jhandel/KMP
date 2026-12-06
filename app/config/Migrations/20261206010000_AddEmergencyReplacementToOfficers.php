<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Emergency Replacement (ER): an office may allow one ER per branch, held as an extra
 * assignment to the office itself and flagged on the officer row.
 *
 * Every office starts with ER off; a kingdom turns it on per office.
 */
class AddEmergencyReplacementToOfficers extends BaseMigration
{
    /** Add the office setting and the officer flag. */
    public function change(): void
    {
        $this->table('officers_offices')
            ->addColumn('allows_emergency_replacement', 'boolean', ['default' => false, 'null' => false])
            ->update();

        $this->table('officers_officers')
            ->addColumn('is_emergency_replacement', 'boolean', ['default' => false, 'null' => false])
            ->addIndex(['office_id', 'branch_id', 'is_emergency_replacement'])
            ->update();
    }
}
