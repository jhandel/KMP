# Module and plugin guide

## Purpose

Own the folder, namespace, route, migration, asset, and test contracts for the first-party domain modules and the utility plugins that live under `app/plugins`.

## Ownership

- `Activities`, `Officers`, `Awards`, and `Waivers` are domain modules of one application that every kingdom runs. `Reports` is a domain module that is off for a kingdom until a platform admin enables it. Their child guides own local business rules. They are not an extension mechanism.
- `app/docs/module-integration.md` owns the target shape, the decisions, and the remaining integration phases. Read it before changing how a module is wired.
- `Bootstrap`, `GitHubIssueSubmitter`, and `Queue` are utility/infrastructure plugins; use this guide plus nearby code unless a child guide is added.

## Local Contracts

- Plugin namespaces are PascalCase and map to `src/` through plugin `composer.json`.
- Plugin controllers extend app controller bases, models extend app model bases, and policies extend `App\Policy\BasePolicy`.
- Module migration streams (`plugins/{Module}/config/Migrations`) are frozen: never add, edit, or move a file there. New tenant migrations for any module go in `app/config/Migrations`. `App\Services\Platform\TenantMigrationPlan` fixes stream order for every runner and is the only code allowed to issue a migration target.
- Plugin bootstrap classes register navigation through `NavigationRegistry`. Module content on core pages comes from each module's `*ViewCellProvider`, composed per host page by `App\Services\ModuleTabs`; providers decide visibility from the record and viewer they are given, and cells use the host record passed as their third argument.
- Whether a module is on for a kingdom is decided once by `App\Services\ModuleAvailability` and enforced at the `AppController` route gate, in `ModuleTabs`, and in the navigation and live-update registries. Providers, controllers, and cells must not check it themselves.
- Plugin bootstrap runs before a tenant database is bound and must not read or write application settings. Default
  settings for every module belong to `App\Services\TenantDefaultSettingsInitializer`.
- API-capable plugins implement the app plugin API route contract and register routes from the plugin.
- Plugin-specific assets stay under the plugin and are wired into Vite only when needed by the app.
- Plugin tests live under `plugins/{Plugin}/tests/TestCase` and run through the `plugins` PHPUnit suite.
- A module's global search providers live in its `src/Services` and are listed in `App\Services\Search\GlobalSearchService::providers()`. When a module adds a list page, consider a provider; if it is left out, add the reason to the "Left out on purpose" table in `app/docs/global-search.md`. See `app/src/Services/Search/AGENTS.md`.

## Work Guidance

1. Keep a domain's rules in its own module, and call across modules or from core directly. Do not add a registry, discovery event, `class_exists` guard, or enable check to hide a dependency.
2. Never rename stored identifiers: policy class names, `entity_type` values such as `Officers.Officers`, workflow keys, table names, and public URLs are persisted in tenant data and backups.
3. Before changing migration order or plugin activation, review `app/config/plugins.php`, `app/docs/module-integration.md`, and affected child guides. Never edit or move an applied migration.
4. Add tests under the owning module or `app/tests/TestCase/Plugins` for cross-module harness behavior.
5. Create a child `AGENTS.md` when a module gains durable workflows or local rules not covered here.

## Verification

- All plugin tests: `vendor/bin/phpunit --testsuite plugins`
- Targeted plugin tests: `vendor/bin/phpunit plugins/PluginName/tests/TestCase`
- Changed plugin PHP files: `vendor/bin/phpcs plugins/PluginName/src`
- Cross-plugin changes: `bash bin/verify.sh`

## Child AGENTS index

| Path | Purpose |
| --- | --- |
| `app/plugins/Activities/AGENTS.md` | Authorization lifecycle, approval context integration, activity groups, and activity workflows |
| `app/plugins/Officers/AGENTS.md` | Officer roster, departments, offices, warrants, and officer workflow integration |
| `app/plugins/Awards/AGENTS.md` | Award recommendations, bestowals, feedback approvals, state transitions, and award workflows |
| `app/plugins/Waivers/AGENTS.md` | Gathering waiver types, waiver records, uploads, compliance services, and waiver workflows |
| `app/plugins/Reports/AGENTS.md` | Officer report forms, versions, the form designer, and later schedules and submissions |
