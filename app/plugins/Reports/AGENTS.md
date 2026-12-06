# Reports module guide

## Purpose

Own officer reports: kingdom-designed report forms and their versions, and later schedules, obligations, submissions, data blocks, to-dos and notifications. The design and release plan live in `app/docs/officer-reports-design.md`; read the relevant section before changing behavior.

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
- Form configuration tables are listed in `TrainingConfigCatalog`.
- `config/StarterForms/*.json` holds the starter forms converted from FormCraft (`app/docs/officer-reports-starter-forms.md`). `StarterForms` and the `load_starter_forms --tenant <slug>` command create missing ones as unpublished drafts by department name and never change an existing form. Starter forms ask only what KMP doesn't know: no identity, membership, office, branch, period, cc email or signature questions.
- User-facing screens meet WCAG 2.2 AA: keyboard-only designer, Move up/Move down alternatives to dragging, labelled properties, announced changes, and publish errors that link to the field concerned.

## Verification

- Module tests: `vendor/bin/phpunit plugins/Reports/tests/TestCase`
- Default-off contract: `vendor/bin/phpunit tests/TestCase/Services/ModuleAvailabilityTest.php`
- Starter forms: `StarterFormsTest` checks every file passes the publish checks and asks nothing KMP already knows
- Frontend controllers: `npm run test:js` (Reports tests are `tests/js/controllers/reports-form*.test.js`)
- Changed PHP files: `vendor/bin/phpcs plugins/Reports/src plugins/Reports/tests plugins/Reports/templates`
- UI changes: keyboard-only walk through the designer tabs (add, move, rule builder, publish errors) and check announcements
