<?php
declare(strict_types=1);

use Migrations\BaseMigration;

// phpcs:disable PSR1.Classes.ClassDeclaration.MissingNamespace
// phpcs:disable Squiz.Classes.ClassFileName.NoMatch

/**
 * Reports phase 9 (design section 6): a form started from a platform template remembers which template and
 * version, so the designer can say when the template has a newer version.
 */
class AddReportsFormTemplateSource extends BaseMigration
{
    /**
     * Add the template columns to report forms.
     *
     * @return void
     */
    public function change(): void
    {
        $this->table('reports_forms')
            ->addColumn('source_template_id', 'string', ['limit' => 36, 'null' => true, 'default' => null])
            ->addColumn('source_template_version', 'integer', ['null' => true, 'default' => null])
            ->update();
    }
}
