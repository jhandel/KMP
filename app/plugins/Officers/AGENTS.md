# Officers plugin guide

## Purpose

Own officer assignment management, department and office hierarchy, roster APIs, warrant integration, temporal assignments, and officer workflow actions/conditions.

## Ownership

- Parent plugin contracts live in `app/plugins/AGENTS.md`.
- `OfficersPlugin.php` registers navigation, API routes, officer manager services, workflow actions, and read-only API services.
- Plugin docs are under `docs/5.1*officers*` and related office reporting docs.

## Local Contracts

- Plugin path is `/officers`; API routes expose departments, offices, and roster resources under API v1.
- This module's migration stream is frozen. Add new migrations for its tables to `app/config/Migrations`; `TenantMigrationPlan` fixes the stream order.
- Officer lifecycle behavior belongs in `OfficerManagerInterface` implementations and related services.
- Warrant interactions should use `WarrantManagerInterface`; do not duplicate warrant state logic.
- `InitCalendarDeputySeed` and the Calendar Deputy migration provision the kingdom
  deputy office, its role, global gathering preparation, and calendar publication.
  Reuse safe existing permissions and repair required policy mappings. Preserve local
  Seneschal scopes and existing permission requirements; reject deleted, superuser,
  non-global, or conflicting office configuration instead of expanding authority.
  Office appointments still use the normal officer and warrant workflows.
- `InitLocalCalendarDeputySeed` provisions a separate deputy to Local Seneschal.
  Its office and two permissions do not require a personal warrant. The role grants
  gathering create/edit and desktop/mobile waiver upload in Branch and Children
  scope, with current membership required. It grants neither publication nor waiver
  administration. Reject conflicting scope, warrant flags, extra policy bindings,
  role permissions, or office hierarchy rather than silently expanding authority.
- An Emergency Replacement (ER) is an extra assignment to the office itself, flagged `is_emergency_replacement`
  (never mass-assignable). Offices allow it through `allows_emergency_replacement`, which needs One Per Branch.
  The setting governs making an ER (a new row, a row turned into an ER, an ER moved to another office); an ER
  that exists is still released, expired or replaced after the office stops allowing new ones.
  Appoint and Promote both run the stored `officer-hire` workflow; the ER flag rides on the trigger so edited
  workflows keep working. An ER hire conflicts only with ER rows; a primary hire conflicts with all rows. Use
  "ER" or "Emergency Replacement" only, and label ER holders with `Officer::labelOfficeName()` wherever an
  office holder is shown. See `docs/5.1-officers-plugin.md`.
- `ReportingChain` is the one place that works out who an office reports to: a deputy reports to the office it
  deputises for at the same branch, otherwise `reports_to_id` at the compatible branch above, climbing to a filled
  branch when `can_skip_report` is set. Hiring (`DefaultOfficerManager`, `OfficerWorkflowActions`) and the Reports
  module both use it, and it works for vacant offices. `OfficeContactAddress` gives an office's address at a
  branch: the assignment's `email_address`, else `default_contact_address` at the branch or department domain,
  else the holder's own email.
- The officer roster's Reports column shows a branch seat's overdue reports from `Reports\Services\Compliance`.
  `OfficersController::buildOfficerQueryCallback()` adds it to current rows of both grid paths when the column is
  loaded; it reads only obligations, never answers.
- Global search finds current officers through `OfficerSearchProvider` for every signed-in member, as the branch Officers tab shows them, by office, branch, holder's SCA name, and deputy description, and labels ER holders with `Officer::labelOfficeName()`. It never searches or shows `revoked_reason` or the office contact address. Offices and departments are setup providers for holders of those lists' grants. See `app/src/Services/Search/AGENTS.md`.
- Navigation and branch API data stay registered through the module's providers; tabs on member and branch pages come from `OfficersViewCellProvider`, composed by `App\Services\ModuleTabs`.
- Settings use `Officer.*` and `Plugin.Officers.*` keys through `StaticHelpers`.
- Hiring lookup options must distinguish same-name accounts with textual membership verification,
  group, and account ID labels. Escape names and labels, preserve the selected account ID, and
  retain warrant eligibility restrictions; never infer that identical names mean duplicate accounts.

## Work Guidance

1. Keep officer assignment and release behavior service-driven and test state transitions.
2. Preserve department, office, roster, and warrant relationships when changing schema or policies.
3. Update API read-only services when changing data exposed to core branch screens or API consumers.
4. Update docs when officer hierarchy, roster behavior, or warrant integration changes.

## Verification

- Plugin tests: `vendor/bin/phpunit plugins/Officers/tests/TestCase`
- All plugin tests: `vendor/bin/phpunit --testsuite plugins`
- Changed PHP files: `vendor/bin/phpcs plugins/Officers/src`

## Child AGENTS index

No child `AGENTS.md` files are currently present.
