<?php
declare(strict_types=1);

use Migrations\BaseMigration;

// phpcs:disable PSR1.Classes.ClassDeclaration.MissingNamespace
// phpcs:disable Squiz.Classes.ClassFileName.NoMatch

/**
 * Reports phase 7 (design section 12): catalog settings on forms (filing rules, anchor, owning office, extra
 * recipients, steward access, confirmation message), drafts of catalog reports whose owning office is not
 * known until the filer answers, the branch a catalog report is about, and the email that tells a filer their
 * report arrived.
 */
class AddReportsCatalog extends BaseMigration
{
    /** Template slug => [name, description, subject, markdown body, text body, variables]. */
    private const TEMPLATES = [
        'report-received' => [
            'Report Received',
            'Sent to the member who filed a report, with the form\'s confirmation message. Never includes the '
                . 'answers.',
            '{{siteTitle}}: your {{formName}} was received',
            'Your **{{formName}}** ({{periodLabel}}) for {{officeName}}, {{branchName}} was received on '
                . "{{submittedOn}}.\n\n{{#if hasConfirmation}}{{confirmation}}\n\n{{/if}}"
                . "[Read your report]({{reportUrl}})\n\n{{siteAdminSignature}}",
            'Your {{formName}} ({{periodLabel}}) for {{officeName}}, {{branchName}} was received on '
                . "{{submittedOn}}.\n\n{{#if hasConfirmation}}{{confirmation}}\n\n{{/if}}"
                . "Read your report: {{reportUrl}}\n\n{{siteAdminSignature}}",
            [
                'formName',
                'periodLabel',
                'officeName',
                'branchName',
                'submittedOn',
                'hasConfirmation',
                'confirmation',
                'reportUrl',
            ],
        ],
    ];

    private const LABELS = [
        'siteTitle' => 'Application short title',
        'formName' => 'Report form name',
        'periodLabel' => 'Report period or date, e.g. November 2026',
        'officeName' => 'Office the report belongs to',
        'branchName' => 'Branch the report belongs to',
        'submittedOn' => 'When it was submitted',
        'hasConfirmation' => 'Whether the form has a confirmation message',
        'confirmation' => 'The form\'s confirmation message',
        'reportUrl' => 'Link to the report',
        'siteAdminSignature' => 'Site administrator signature',
    ];

    /**
     * Add the catalog columns, let drafts wait for their owning office, and seed the filer's email.
     *
     * @return void
     */
    public function up(): void
    {
        $this->table('reports_forms')
            ->addColumn('catalog_enabled', 'boolean', [
                'default' => false,
                'null' => false,
                'comment' => 'Members who match a filing rule can file it from File a report',
            ])
            ->addColumn('filing_rules', 'jsonb', [
                'default' => null,
                'null' => true,
                'comment' => 'List of {"type": holds_office|warranted_officer|authorized_for_activity|any_member, ...}',
            ])
            ->addColumn('anchor', 'jsonb', [
                'default' => null,
                'null' => true,
                'comment' => '{"type": office|gathering|branch, "field": picker key, "branch_field": picker key}',
            ])
            ->addColumn('route_to', 'jsonb', [
                'default' => null,
                'null' => true,
                'comment' => '{"by": office|answer|picked_office, ..., "fallback_office_id": id}',
            ])
            ->addColumn('extra_recipients', 'jsonb', [
                'default' => null,
                'null' => true,
                'comment' => 'List of office or fixed-address recipients, each with an optional "when" condition',
            ])
            ->addColumn('steward_can_view', 'boolean', [
                'default' => false,
                'null' => false,
                'comment' => 'Stewards of the report\'s gathering can read it',
            ])
            ->addColumn('confirmation_message', 'text', [
                'default' => null,
                'null' => true,
                'comment' => 'Shown after submitting and in the filer\'s email',
            ])
            ->update();

        $this->table('reports_submissions')
            ->changeColumn('office_id', 'integer', ['null' => true, 'default' => null])
            ->changeColumn('branch_id', 'integer', ['null' => true, 'default' => null])
            ->addColumn('anchor_branch_id', 'integer', [
                'default' => null,
                'null' => true,
                'comment' => 'Branch a catalog report is about: its gathering\'s host branch or the branch picked',
            ])
            ->addIndex(['anchor_branch_id'], ['name' => 'idx_reports_submissions_anchor_branch'])
            ->addForeignKey('anchor_branch_id', 'branches', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_submissions_anchor_branch',
            ])
            ->update();

        $this->seedTemplates();
    }

    /**
     * Drop the catalog columns. Drafts without an owning office are deleted first. The email template stays,
     * since kingdoms may have edited it.
     *
     * @return void
     */
    public function down(): void
    {
        $this->execute('DELETE FROM reports_submissions WHERE office_id IS NULL OR branch_id IS NULL');
        $this->table('reports_submissions')
            ->dropForeignKey('anchor_branch_id')
            ->removeIndexByName('idx_reports_submissions_anchor_branch')
            ->removeColumn('anchor_branch_id')
            ->changeColumn('office_id', 'integer', ['null' => false])
            ->changeColumn('branch_id', 'integer', ['null' => false])
            ->update();
        $this->table('reports_forms')
            ->removeColumn('catalog_enabled')
            ->removeColumn('filing_rules')
            ->removeColumn('anchor')
            ->removeColumn('route_to')
            ->removeColumn('extra_recipients')
            ->removeColumn('steward_can_view')
            ->removeColumn('confirmation_message')
            ->update();
    }

    /**
     * Add each email template a kingdom does not have yet. Public so tests can restore it after the data-only
     * test seed replaces the table.
     *
     * @return void
     */
    public function seedTemplates(): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $rows = [];
        foreach (self::TEMPLATES as $slug => [$name, $description, $subject, $html, $text, $variables]) {
            // Slugs are the constants above, so they are safe to inline.
            if ($this->fetchRow(sprintf("SELECT id FROM email_templates WHERE slug = '%s'", $slug))) {
                continue;
            }
            $variables = array_merge(['siteTitle'], $variables, ['siteAdminSignature']);
            $schema = [];
            foreach ($variables as $variable) {
                $type = str_starts_with($variable, 'has') ? 'boolean' : 'string';
                $schema[$variable] = ['type' => $type, 'label' => self::LABELS[$variable] ?? $variable];
            }
            $rows[] = [
                'slug' => $slug,
                'name' => $name,
                'description' => $description,
                'subject_template' => $subject,
                'html_template' => $html,
                'text_template' => $text,
                'available_vars' => json_encode(
                    array_map(static fn($variable) => ['name' => $variable], $variables),
                    JSON_THROW_ON_ERROR,
                ),
                'variables_schema' => json_encode($schema, JSON_THROW_ON_ERROR),
                'is_active' => true,
                'created' => $now,
                'modified' => $now,
                'created_by' => 1,
                'modified_by' => 1,
            ];
        }
        if ($rows !== []) {
            $this->table('email_templates')->insert($rows)->saveData();
        }
    }
}
