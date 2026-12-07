<?php
declare(strict_types=1);

use Migrations\BaseMigration;

// phpcs:disable PSR1.Classes.ClassDeclaration.MissingNamespace
// phpcs:disable Squiz.Classes.ClassFileName.NoMatch

/**
 * Reports (design section 10, decision 30): the `report-returned` email no longer quotes what the reviewer
 * wrote. It says the report was returned and links to it; the comment is read on the report, signed in.
 */
class RemoveCommentFromReportReturnedEmail extends BaseMigration
{
    private const SLUG = 'report-returned';

    /** The bodies the template was seeded with. */
    private const SEEDED_HTML = '{{returnedBy}} returned the **{{formName}}** for **{{periodLabel}}** '
        . "({{officeName}}, {{branchName}}):\n\n> {{comment}}\n\n"
        . "[Change and submit it again]({{reportUrl}})\n\n{{siteAdminSignature}}";
    private const SEEDED_TEXT = '{{returnedBy}} returned the {{formName}} for {{periodLabel}} '
        . "({{officeName}}, {{branchName}}):\n\n{{comment}}\n\n"
        . "Change and submit it again: {{reportUrl}}\n\n{{siteAdminSignature}}";

    private const HTML = '{{returnedBy}} returned the **{{formName}}** for **{{periodLabel}}** '
        . "({{officeName}}, {{branchName}}) with a note on what to change.\n\n"
        . "[Read the note, change the report and submit it again]({{reportUrl}})\n\n{{siteAdminSignature}}";
    private const TEXT = '{{returnedBy}} returned the {{formName}} for {{periodLabel}} '
        . "({{officeName}}, {{branchName}}) with a note on what to change.\n\n"
        . "Read the note, change the report and submit it again: {{reportUrl}}\n\n{{siteAdminSignature}}";

    /**
     * Rewrite the template.
     *
     * @return void
     */
    public function up(): void
    {
        $this->rewrite();
    }

    /**
     * Nothing to undo: the comment is no longer sent, so the earlier wording would have nothing to quote.
     *
     * @return void
     */
    public function down(): void
    {
    }

    /**
     * Take the comment out of the template and its list of variables. A body a kingdom has edited keeps its
     * wording and loses only the comment. Public so tests can run it after restoring the templates.
     *
     * @return void
     */
    public function rewrite(): void
    {
        $row = $this->getQueryBuilder('select')
            ->select(['id', 'html_template', 'text_template', 'available_vars', 'variables_schema'])
            ->from('email_templates')
            ->where(['slug' => self::SLUG])
            ->execute()
            ->fetch('assoc');
        if (!$row) {
            return;
        }
        $variables = json_decode((string)$row['available_vars'], true) ?: [];
        $schema = json_decode((string)$row['variables_schema'], true) ?: [];
        unset($schema['comment']);
        $variables = array_values(array_filter(
            $variables,
            static fn($variable) => ($variable['name'] ?? null) !== 'comment',
        ));

        $this->getQueryBuilder('update')
            ->update('email_templates')
            ->set([
                'html_template' => $this->withoutComment((string)$row['html_template'], self::SEEDED_HTML, self::HTML),
                'text_template' => $this->withoutComment((string)$row['text_template'], self::SEEDED_TEXT, self::TEXT),
                'available_vars' => json_encode($variables, JSON_THROW_ON_ERROR),
                'variables_schema' => json_encode((object)$schema, JSON_THROW_ON_ERROR),
                'modified' => gmdate('Y-m-d H:i:s'),
            ])
            ->where(['id' => (int)$row['id']])
            ->execute();
    }

    /**
     * The new wording for a seeded body, or an edited body with the comment taken out.
     */
    private function withoutComment(string $body, string $seeded, string $replacement): string
    {
        if (trim($body) === trim($seeded)) {
            return $replacement;
        }

        return str_replace(["> {{comment}}\n\n", "{{comment}}\n\n", '{{comment}}'], '', $body);
    }
}
