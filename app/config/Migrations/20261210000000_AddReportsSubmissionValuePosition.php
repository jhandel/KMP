<?php
declare(strict_types=1);

use Migrations\BaseMigration;

// phpcs:disable PSR1.Classes.ClassDeclaration.MissingNamespace
// phpcs:disable Squiz.Classes.ClassFileName.NoMatch

/**
 * Reports: a saved data block value remembers which row of the block it belongs to. One record can fill
 * several rows of a block (the same office vacant at several branches), so the record alone does not say
 * which row a value is for. Values saved before this have no position and are matched by record as before.
 */
class AddReportsSubmissionValuePosition extends BaseMigration
{
    /**
     * Add the row position to saved block values.
     *
     * @return void
     */
    public function change(): void
    {
        $this->table('reports_submission_values')
            ->addColumn('position', 'integer', [
                'null' => true,
                'default' => null,
                'comment' => 'Position of the saved reference the value belongs to; null for block totals',
            ])
            ->update();
    }
}
