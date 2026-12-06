# Module integration

KMP runs as one hosted application with a database per kingdom. Activities, Officers, Awards, and Waivers are
therefore **modules of one application**, not optional plugins that a deployment may omit. This note records the
target shape, the decisions behind it, and what remains. Update it as each phase lands and delete finished detail.

## Target shape

- The four domains keep their folders, namespaces, table prefixes, routes (`/awards/...`), and guides under
  `app/plugins/`. CakePHP's plugin container is used only as a folder and routing boundary.
- Core may depend on a module directly, and modules may depend on each other. Use constructor injection, ORM
  associations, and ordinary method calls. Do not add a registry, event, or `class_exists` guard to avoid naming a
  module.
- Each module keeps its own routes and container wiring in its plugin class, and does nothing else at bootstrap that
  costs a request. One initializer owns default tenant settings. One migration stream receives new migrations.
- A host page declares its own tabs and passes the entity it already loaded.
- Platform admins change module choices on the tenant Config page. The general Edit form preserves those choices.
- Queue, Bootstrap, the feedback submitter, and vendor plugins remain ordinary CakePHP plugins.
- Reports is a fifth module, off by default (see "Adding a module").

## Decisions

| Topic | Decision |
| --- | --- |
| Physical move into `App\` | Not now. Revisit once the machinery is gone. |
| Per-kingdom module on/off | Kept, but owned by the platform portal and cached in each tenant's configuration, not stored in tenant app settings. Enforced in one place. |
| Migrations | Frozen plus cutoff. Existing files and every tenant's history tables stay untouched. New migrations go in `config/Migrations` only. A fresh database runs core up to the cutoff, then the frozen module streams, then the rest of core. |
| Stored identifiers | Frozen. Policy class names, `entity_type` values such as `Officers.Officers`, workflow keys such as `Awards.BestowalCreated`, and public URLs are persisted in tenant data, backups, and email, and are not renamed. One deliberate exception: the old report pages became Analytics so the Reports module could own `/reports`. `RenameReportPagesToAnalytics` renames their policy classes and permissions, `App\Services\AnalyticsRename` repeats it after a restore, and the old URLs redirect. |

`migrate --target` rolls a database **back** when it is already past the target. `TenantMigrationPlan` therefore issues
the staged target only while the applied core version is strictly below the cutoff, every runner takes its steps from
the plan, and `TenantMigrationPlanTest` covers the guard and the frozen streams. See
`docs/3.4-migration-documentation.md`.

## Kept on purpose

- Workflow trigger, action, condition, and entity registries: a catalogue keyed by strings stored in tenant workflow
  definitions. They are registered lazily rather than on every request.
- Handler maps keyed by a stored `entity_type` (approval context renderers, action-item completion and delegation).
- `GridSubscriptionRegistry` and `GatheringActivityDelegationRegistry`. Each has one registrant today, but both are
  server-owned allow-lists with a documented security contract in `app/src/Services/AGENTS.md`, so they stay.
- Session-cached navigation built from one provider per domain.

## Phases

| Phase | Scope | Status |
| --- | --- | --- |
| Settings | One create-only tenant settings initializer that runs inside the bound tenant | Done |
| 0 | Guides describe modules; host-record load baselines in `HostPageQueryBaselineTest`; `Template` skeleton and other dead code removed | Done |
| 1 | Workflow catalogue and trigger dispatcher load on first use instead of every request; unused workflow plugin interface, always-true `class_exists`/`Plugin::isLoaded` guards, and plugin class boilerplate removed | Done |
| 2 | Module on/off stored in the platform tenant configuration, edited in the portal, and enforced through `ModuleAvailability` at the route gate and the navigation, view-cell, and live-update registries | Done |
| 3 | Host pages declare their module tabs through `ModuleTabs` and pass the loaded record; `ViewCellRegistry`, route matching, and the per-request provider scan removed. Host-record loads fell from 11 to 8 (gathering), 5 to 3 (branch and gathering activity), and 14 to 13 (member) | Done |
| 4 | `ApiDataRegistry` replaced by a direct, module-gated call from the branch API. Cross-module ORM associations and injected services are added when a consumer needs them, not speculatively | Done |
| 5 | `TenantMigrationPlan` is the one stream ordering for `updateDatabase`, provisioning, `tenant migrate`, and the test bootstrap, with the cutoff guard and frozen-stream test; `migrationOrder` and `KMPPluginInterface` removed | Done |

## Follow-ups outside the phases

- Deployment scripts under `docker/` and `deploy/azure/` still run a plain `migrations migrate` before
  `updateDatabase`. That is safe for existing databases. Change them to rely on `updateDatabase` alone before the first
  post-cutoff core migration that touches a module table, or a brand-new default database will reach it too early.
- `plugins/Awards/Assets` is capitalised unlike every other module's `assets` folder, so the Jest coverage and
  Stryker mutation globs skip Awards controllers. Renaming it changes mutation scope and needs a mutation run.
- Module availability still inherits `Plugin.<Module>.Active` for a kingdom whose portal choice is "Inherit". The
  portal cannot show what the inherited value is. Once every kingdom has an explicit choice, remove
  `ModuleAvailability::inheritedSetting()` and the "Inherit" option.

## Adding a module

Reports was the first module added after this integration. A new module touches:

- `app/plugins/<Module>` with its plugin class, `composer.json`, `AGENTS.md`, and tests under `tests/TestCase`;
- `config/plugins.php`, the `autoload` map in `composer.json`, `phpstan.neon`, and `phpdoc.dist.xml`;
- `ModuleAvailability::MODULES`, plus `DEFAULT_OFF` so shipping it turns it on for no kingdom, and the
  `module_<name>` field in `TenantConfigSchema::FIELDS`;
- `app/config/Migrations` for its tables (no module stream), avoiding database foreign keys to module tables
  until the deploy-script follow-up above is done;
- `TrainingConfigCatalog` for its configuration tables, and `tests/pg_seed.sql` for any permission its
  migrations add, because the test seed reloads the permission tables after migrating;
- `app/plugins/AGENTS.md` (child index) and this note.

## Host pages and their module tabs

| Host page | Module content |
| --- | --- |
| Members view and profile | Authorizations (Activities), offices (Officers), submitted and received recommendations (Awards) |
| Member card JSON | Authorization details (Activities) |
| Branches view | Officers |
| Permissions view | Activities that grant the permission |
| Gatherings view | Bestowals (Awards), waivers (Waivers) |
| Gathering activity view | Waivers, awards |
| Mobile menu | Request authorization (Activities), submit waiver (Waivers), core items |
