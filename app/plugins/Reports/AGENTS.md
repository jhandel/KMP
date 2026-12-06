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
- Stored identifiers are fixed from the first release: table aliases used as `entity_type`, data source keys, email template slugs, workflow keys and URLs are never renamed.
- `reports_forms.department_id` has no database foreign key, because deploy scripts can run core migrations before the Officers stream on a new database. `FormsTable` checks it with an application rule.
- Form configuration tables are listed in `TrainingConfigCatalog`.
- User-facing screens meet WCAG 2.2 AA: keyboard-only designer, Move up/Move down alternatives to dragging, labelled properties, announced changes, and publish errors that link to the field concerned.

## Verification

- Module tests: `vendor/bin/phpunit plugins/Reports/tests/TestCase`
- Default-off contract: `vendor/bin/phpunit tests/TestCase/Services/ModuleAvailabilityTest.php`
- Frontend controllers: `npm run test:js`
- Changed PHP files: `vendor/bin/phpcs plugins/Reports/src plugins/Reports/tests`
