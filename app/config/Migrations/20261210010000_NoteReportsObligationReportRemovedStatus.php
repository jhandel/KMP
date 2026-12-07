<?php
declare(strict_types=1);

use Migrations\BaseMigration;

// phpcs:disable PSR1.Classes.ClassDeclaration.MissingNamespace
// phpcs:disable Squiz.Classes.ClassFileName.NoMatch

/**
 * Reports: an obligation can be `report_removed`. Its report was filed, returned for changes and then removed
 * whole (by retention or by hand) before it was sent again, so nothing more can be filed for it. The status
 * column already holds any short word; only its description changes.
 */
class NoteReportsObligationReportRemovedStatus extends BaseMigration
{
    /**
     * Describe the new status on the column.
     *
     * @return void
     */
    public function up(): void
    {
        $this->execute(
            'COMMENT ON COLUMN reports_obligations.status IS '
            . "'upcoming, open, submitted, excused, cancelled or report_removed'",
        );
    }

    /**
     * Put the earlier description back.
     *
     * @return void
     */
    public function down(): void
    {
        $this->execute(
            "COMMENT ON COLUMN reports_obligations.status IS 'upcoming, open, submitted, excused or cancelled'",
        );
    }
}
