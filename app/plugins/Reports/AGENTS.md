# Reports module guide

## Purpose

Own officer reports: kingdom-designed report forms and their versions, schedules, obligations, submissions and data blocks, and later to-dos and notifications. The design and release plan live in `app/docs/officer-reports-design.md`; read the relevant section before changing behavior.

## Ownership

- Namespace `Reports`, routes under `/reports`, tables prefixed `reports_`, table aliases `Reports.Forms`, `Reports.FormVersions` and so on.
- Reports is a module of the application, like Activities, Officers, Awards and Waivers. It is listed in `App\Services\ModuleAvailability::DEFAULT_OFF`, so it stays off for a kingdom until a platform admin enables it on the tenant Config page.
- Migrations go in `app/config/Migrations`. There is no module migration stream.

## Local contracts

- A form's questions live in `reports_form_versions.schema` (jsonb). `Reports\Services\FormSchema` defines the field types and `FormSchemaValidator` checks every saved draft and every publish. Answers are stored by field key, so a published key keeps its type forever.
- Show/hide rules (`show_if`) may only refer to fields earlier in the form. That keeps rules readable and rules out loops.
- `FormVersionService` is the only writer of versions: one draft per form, published versions are frozen, published forms are retired rather than deleted.
- `Manage Report Forms` controls the designer. `FormPolicy` lets a Global grant edit every form; any other grant edits only forms of departments the member heads (a current office in that department at a top-level branch, via `FormEditorAccess`).
- `Reports.form_renderer` (with `form_field` and `form_table_row`) is the one renderer of a form's questions, used by the designer's Preview tab now and by filing later. Answers post as `answers[<key>]`; table rows as `answers[<key>][<row>][<column>]`. The caller supplies the `<form>`.
- The `reports-form` Stimulus controller applies show rules and adds and removes table rows. Questions whose rule fails sit in a disabled `<fieldset role="none">`, so the browser neither validates nor sends them.
- `assets/js/form-logic.js` mirrors the validator's rule semantics for the browser (evaluation, plain-words descriptions, rule problems). The server stays the authority: change both together.
- The designer (`FormsController::view`, `reports-form-designer` controller) edits the draft schema in the browser and saves it as JSON through `saveDraft`; `publish` saves and publishes in one request. Server problems carry a schema path (`sections.0.fields.2.options`) that the error summary links to.
- Branch, office and activity pickers render as searchable dropdowns from `PickerOptions`; member pickers use `/members/auto-complete`; gathering pickers search through `FormsController::gatherings`.
- Stored identifiers are fixed from the first release: table aliases used as `entity_type`, data source keys, email template slugs, workflow keys and URLs are never renamed.
- `reports_forms.department_id` has no database foreign key, because deploy scripts can run core migrations before the Officers stream on a new database. `FormsTable` checks it with an application rule.
- Form configuration tables (`reports_forms`, `reports_form_versions`, `reports_schedules`) are listed in `TrainingConfigCatalog`.
- `config/StarterForms/*.json` holds the starter forms converted from FormCraft (`app/docs/officer-reports-starter-forms.md`). `StarterForms` and the `load_starter_forms --tenant <slug>` command create missing ones as unpublished drafts by department name and never change an existing form. Starter forms ask only what KMP doesn't know: no identity, membership, office, branch, period, cc email or signature questions.
- Data blocks are `data_block` fields with a `source` key from `ReportDataSources::SOURCES` (core, Officers, Activities and Waivers sources). The catalogue says per source whether scope and period apply, which columns, values, summaries, `with` options and filters exist, and which columns are personal data. `FormSchemaValidator::dataBlock` accepts only those settings, and `data-block-designer.js` offers only those settings: change all three together. A block is not an answer, so rules can't test it and it can't be required or sensitive.
- `DataBlocks` resolves blocks live for the filer and as filed for readers. On submit, `DataBlockSnapshot` saves one `reports_submission_references` row per record (entity type and id) and the source's `values` plus summaries in `reports_submission_values`. Readers see names read live, the saved values, and a "Now:" note where a value has changed since; a deleted record shows as "Record removed".
- Personal-data columns (legal name, membership details) show as "Hidden" unless the viewer is that member or passes `MemberPolicy::canViewPii` for them. Never resolve a block for a reader without this check.
- A schedule binds one published form to one office (`SchedulesController`, the designer's **When it's due** tab, unique per form and office). `ReportPeriods` works out periods, `opens_at` and `due_at` in the kingdom time zone and stores UTC. Until the phase 4 generator exists, `ReportEligibilityService::fileable` creates the current period's obligation on demand when someone who can file it opens My Reports; `ObligationService::ensure` relies on the unique (schedule, branch, period) index, so creating twice returns the same row.
- `ReportEligibilityService::capacityFor` is the one answer to "who can file": officer or ER, then anyone who held the office during the period, then deputies when the schedule allows them, then stand-ins only while the office is empty at that branch (uplines for every policy except `no_one`, plus the policy's branch-wide group). On-demand creation for a stand-in also needs the office to be expected there (a required office, or held within `vacancy_grace_months`), so nobody creates obligations for offices a branch never had.
- `OfficeReach` answers "which offices at which branches does this member reach from above", using the same deputy, direct-report and reporting-tree permissions and grant sources as officer management. `SubmissionPolicy` (one report) and `SubmissionsTablePolicy::scopeIndex` (lists) both use it, together with "Can View All Submitted Reports" at the report's branch. Drafts stay with the people who can file them. Keep the policy and the scope in step.
- `SubmissionService` is the only writer of submissions: one per obligation, drafts move to the newest published version, and submit, return, resubmit and review each add a `reports_submission_revisions` row. Returning needs a comment and reopens the obligation. `AnswerValidator` checks and normalizes answers on the server and drops questions a rule hides.
- Sensitive answers show only to the filer and holders of "Can View Sensitive Report Fields". `SubmissionAnswers::forExport` and `searchText` always remove them, whoever asks; use those for any export or search index. Each view that shows sensitive answers adds a `reports_view_log` row.
- User-facing screens meet WCAG 2.2 AA: keyboard-only designer, Move up/Move down alternatives to dragging, labelled properties, announced changes, and publish errors that link to the field concerned.

## Verification

- Module tests: `vendor/bin/phpunit plugins/Reports/tests/TestCase`
- Default-off contract: `vendor/bin/phpunit tests/TestCase/Services/ModuleAvailabilityTest.php`
- Starter forms: `StarterFormsTest` checks every file passes the publish checks and asks nothing KMP already knows
- Filing and reading: `SubmissionPolicyTest` covers capacities, the three-level seneschal tree, a second kingdom, drafts, sensitive answers and personal data in blocks; `SubmissionsControllerTest` covers the pages, the view log and the schedule editor
- Frontend controllers: `npm run test:js` (Reports tests are `tests/js/controllers/reports-*.test.js`)
- Changed PHP files: `vendor/bin/phpcs plugins/Reports/src plugins/Reports/tests plugins/Reports/templates`
- UI changes: keyboard-only walk through the designer tabs (add, move, rule builder, data blocks, publish errors), My Reports, filing with errors, and the report page; check announcements
