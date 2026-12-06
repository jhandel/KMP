<?php
declare(strict_types=1);

use Migrations\BaseMigration;

// phpcs:disable PSR1.Classes.ClassDeclaration.MissingNamespace
// phpcs:disable Squiz.Classes.ClassFileName.NoMatch

/**
 * Reports phase 4 (design sections 8 and 10): branch exemptions, notice tracking on obligations, the record of
 * who was told about a report, the upline digest log, and the report email templates.
 */
class AddReportsScheduling extends BaseMigration
{
    /** Template slug => [name, description, subject, markdown body, text body, variables]. */
    private const TEMPLATES = [
        'report-open' => [
            'Report Open',
            'Sent to the office address when a scheduled report opens.',
            '{{siteTitle}}: {{formName}} for {{periodLabel}} is open',
            "The **{{formName}}** for **{{periodLabel}}** is open for {{officeName}}, {{branchName}}.\n\n"
                . "It is due on **{{dueDate}}**.\n\n[File the report]({{reportUrl}})\n\n{{siteAdminSignature}}",
            "The {{formName}} for {{periodLabel}} is open for {{officeName}}, {{branchName}}.\n\n"
                . "It is due on {{dueDate}}.\n\nFile the report: {{reportUrl}}\n\n{{siteAdminSignature}}",
            ['formName', 'periodLabel', 'officeName', 'branchName', 'dueDate', 'reportUrl'],
        ],
        'report-reminder' => [
            'Report Reminder',
            'Sent to the office address on each reminder day of a scheduled report.',
            '{{siteTitle}}: reminder, {{formName}} for {{periodLabel}} {{dueText}}',
            "Reminder: the **{{formName}}** for **{{periodLabel}}** ({{officeName}}, {{branchName}}) {{dueText}}.\n\n"
                . "[File the report]({{reportUrl}})\n\n{{siteAdminSignature}}",
            "Reminder: the {{formName}} for {{periodLabel}} ({{officeName}}, {{branchName}}) {{dueText}}.\n\n"
                . "File the report: {{reportUrl}}\n\n{{siteAdminSignature}}",
            ['formName', 'periodLabel', 'officeName', 'branchName', 'dueDate', 'dueText', 'reportUrl'],
        ],
        'report-overdue' => [
            'Report Overdue',
            'Sent to the office address, with a copy to the office above, when a scheduled report is overdue.',
            '{{siteTitle}}: {{formName}} for {{periodLabel}} is overdue',
            'The **{{formName}}** for **{{periodLabel}}** ({{officeName}}, {{branchName}}) was due on '
                . "**{{dueDate}}** and has not been filed.\n\n[File the report]({{reportUrl}})\n\n"
                . '{{siteAdminSignature}}',
            'The {{formName}} for {{periodLabel}} ({{officeName}}, {{branchName}}) was due on {{dueDate}} '
                . "and has not been filed.\n\nFile the report: {{reportUrl}}\n\n{{siteAdminSignature}}",
            ['formName', 'periodLabel', 'officeName', 'branchName', 'dueDate', 'reportUrl'],
        ],
        'report-submitted' => [
            'Report Submitted',
            'Sent when a report is submitted: to the filer, the office address and the office above. '
                . 'Never includes the answers.',
            '{{siteTitle}}: {{formName}} for {{periodLabel}} submitted ({{branchName}})',
            '{{submitterName}} submitted the **{{formName}}** for **{{periodLabel}}** '
                . "({{officeName}}, {{branchName}}) on {{submittedOn}}.\n\n[Read the report]({{reportUrl}})\n\n"
                . '{{siteAdminSignature}}',
            '{{submitterName}} submitted the {{formName}} for {{periodLabel}} ({{officeName}}, {{branchName}}) '
                . "on {{submittedOn}}.\n\nRead the report: {{reportUrl}}\n\n{{siteAdminSignature}}",
            ['formName', 'periodLabel', 'officeName', 'branchName', 'submitterName', 'submittedOn', 'reportUrl'],
        ],
        'report-returned' => [
            'Report Returned',
            'Sent to the filer and the office address when an officer above returns a report.',
            '{{siteTitle}}: {{formName}} for {{periodLabel}} was returned',
            '{{returnedBy}} returned the **{{formName}}** for **{{periodLabel}}** ({{officeName}}, {{branchName}}):'
                . "\n\n> {{comment}}\n\n[Change and submit it again]({{reportUrl}})\n\n{{siteAdminSignature}}",
            "{{returnedBy}} returned the {{formName}} for {{periodLabel}} ({{officeName}}, {{branchName}}):\n\n"
                . "{{comment}}\n\nChange and submit it again: {{reportUrl}}\n\n{{siteAdminSignature}}",
            ['formName', 'periodLabel', 'officeName', 'branchName', 'returnedBy', 'comment', 'reportUrl'],
        ],
        'report-digest' => [
            'Report Digest',
            'Daily summary for offices above the direct upline: reports submitted and reports that became overdue.',
            '{{siteTitle}}: {{submittedCount}} new reports, {{overdueCount}} overdue',
            "Reports below {{officeName}}, {{branchName}} since the last summary.\n\n"
                . "{{#if hasSubmitted}}**Submitted ({{submittedCount}})**\n\n{{submittedList}}\n\n{{/if}}"
                . "{{#if hasOverdue}}**Now overdue ({{overdueCount}})**\n\n{{overdueList}}\n\n{{/if}}"
                . "[All reports]({{reportsUrl}})\n\n{{siteAdminSignature}}",
            "Reports below {{officeName}}, {{branchName}} since the last summary.\n\n"
                . "{{#if hasSubmitted}}Submitted ({{submittedCount}}):\n{{submittedText}}\n\n{{/if}}"
                . "{{#if hasOverdue}}Now overdue ({{overdueCount}}):\n{{overdueText}}\n\n{{/if}}"
                . "All reports: {{reportsUrl}}\n\n{{siteAdminSignature}}",
            [
                'officeName', 'branchName', 'submittedCount', 'overdueCount', 'hasSubmitted', 'hasOverdue',
                'submittedList', 'overdueList', 'submittedText', 'overdueText', 'reportsUrl',
            ],
        ],
    ];

    /** Variable => label, for the template editor. */
    private const LABELS = [
        'siteTitle' => 'Application short title',
        'formName' => 'Report form name',
        'periodLabel' => 'Report period, e.g. November 2026',
        'officeName' => 'Office the report belongs to',
        'branchName' => 'Branch the report belongs to',
        'dueDate' => 'Due date',
        'dueText' => 'When it is due, e.g. "is due in 3 days"',
        'reportUrl' => 'Link to the report',
        'submitterName' => 'Who submitted the report',
        'submittedOn' => 'When it was submitted',
        'returnedBy' => 'Who returned the report',
        'comment' => 'What needs changing',
        'submittedCount' => 'Number of reports submitted',
        'overdueCount' => 'Number of reports now overdue',
        'hasSubmitted' => 'Whether any reports were submitted',
        'hasOverdue' => 'Whether any reports became overdue',
        'submittedList' => 'Markdown list of submitted reports',
        'overdueList' => 'Markdown list of overdue reports',
        'submittedText' => 'Plain-text list of submitted reports',
        'overdueText' => 'Plain-text list of overdue reports',
        'reportsUrl' => 'Link to the Reports list',
        'siteAdminSignature' => 'Site administrator signature',
    ];

    /**
     * Create the scheduling tables and columns and seed the report email templates.
     *
     * @return void
     */
    public function up(): void
    {
        $this->table('reports_schedule_exemptions')
            ->addColumn('schedule_id', 'integer', ['null' => false])
            ->addColumn('branch_id', 'integer', ['null' => false])
            ->addColumn('reason', 'text', ['null' => false])
            ->addColumn('until', 'date', ['default' => null, 'null' => true])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addColumn('modified', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('created_by', 'integer', ['default' => null, 'null' => true])
            ->addColumn('modified_by', 'integer', ['default' => null, 'null' => true])
            ->addIndex(['schedule_id', 'branch_id'], ['name' => 'idx_reports_schedule_exemptions_branch'])
            ->addForeignKey('schedule_id', 'reports_schedules', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_schedule_exemptions_schedule',
            ])
            ->addForeignKey('branch_id', 'branches', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_schedule_exemptions_branch',
            ])
            ->create();

        $this->table('reports_obligations')
            ->addColumn('opened_notice_at', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('reminders_sent', 'jsonb', ['default' => null, 'null' => true])
            ->addColumn('overdue_notice_at', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('excused_at', 'datetime', ['default' => null, 'null' => true])
            ->update();

        $this->table('reports_submission_recipients')
            ->addColumn('submission_id', 'integer', ['null' => false])
            ->addColumn('event', 'string', ['limit' => 20, 'null' => false])
            ->addColumn('reason', 'string', ['limit' => 20, 'null' => false])
            ->addColumn('office_id', 'integer', ['default' => null, 'null' => true])
            ->addColumn('branch_id', 'integer', ['default' => null, 'null' => true])
            ->addColumn('member_id', 'integer', ['default' => null, 'null' => true])
            ->addColumn('fixed_address', 'string', ['limit' => 255, 'default' => null, 'null' => true])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addIndex(['submission_id'], ['name' => 'idx_reports_submission_recipients_submission'])
            ->addForeignKey('submission_id', 'reports_submissions', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_reports_submission_recipients_submission',
            ])
            ->create();

        // One digest per upline office seat per kingdom-local day.
        $this->table('reports_digests')
            ->addColumn('office_id', 'integer', ['null' => false])
            ->addColumn('branch_id', 'integer', ['null' => false])
            ->addColumn('sent_on', 'date', ['null' => false])
            ->addColumn('covered_until', 'datetime', ['null' => false])
            ->addColumn('submitted_count', 'integer', ['default' => 0, 'null' => false])
            ->addColumn('overdue_count', 'integer', ['default' => 0, 'null' => false])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addIndex(
                ['office_id', 'branch_id', 'sent_on'],
                ['unique' => true, 'name' => 'ux_reports_digests_seat_day'],
            )
            ->create();

        $this->seedTemplates();
    }

    /**
     * Drop the scheduling tables and columns. The email templates stay, since kingdoms may have edited them.
     *
     * @return void
     */
    public function down(): void
    {
        $this->table('reports_digests')->drop()->save();
        $this->table('reports_submission_recipients')->drop()->save();
        $this->table('reports_obligations')
            ->removeColumn('opened_notice_at')
            ->removeColumn('reminders_sent')
            ->removeColumn('overdue_notice_at')
            ->removeColumn('excused_at')
            ->update();
        $this->table('reports_schedule_exemptions')->drop()->save();
        // Email templates stay: each kingdom owns its copy once installed.
    }

    /**
     * Add each report email template a kingdom does not have yet. Public so tests can restore the templates
     * after the data-only test seed replaces the table.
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
                $type = str_starts_with($variable, 'has') ? 'boolean'
                    : (str_ends_with($variable, 'Count') ? 'number' : 'string');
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
