# Activities plugin guide

## Purpose

Own member authorization and participation workflows for activities, activity groups, approval context rendering, activity navigation/view cells, and related workflow actions.

## Ownership

- Parent plugin contracts live in `app/plugins/AGENTS.md`.
- `ActivitiesPlugin.php` registers navigation, approval context rendering, API routes, services, workflow actions, and workflow conditions.
- Plugin docs are under `docs/5.6*activities*`.

## Local Contracts

- Plugin path is `/activities`; API route `/activities/member-authorizations` is registered under API v1.
- This module's migration stream is frozen. Add new migrations for its tables to `app/config/Migrations`; `TenantMigrationPlan` fixes the stream order.
- Authorization lifecycle logic belongs in `AuthorizationManagerInterface` implementations and related services.
- Navigation goes through `ActivitiesNavigationProvider`; content on member and permission pages and the mobile menu comes from `ActivitiesViewCellProvider`, composed by `App\Services\ModuleTabs`.
- Global search finds activities and activity groups by name (`ActivitySearchProvider`, `ActivityGroupSearchProvider`) for holders of those lists' grants. Authorizations are not searchable: they have no general list and show per member behind the member's `view` check. See `app/src/Services/Search/AGENTS.md`.
- Activation and denial resolve the persisted workflow `entity_id` before `trigger.authorizationId`, with legacy action parameters as a fallback. Conflicting authoritative IDs or lifecycle failures stop the workflow; never return a success-shaped false result.
- Reviewed legacy authorization repairs use `config/repairs/migrated-authorizations.sql` with a tenant-specific manifest. Preview first; preserve approval responses and original execution logs, and record additive repair evidence. See the repair runbook in `app/docs`.
- Settings use `Activities.*` and `Plugin.Activities.*` keys through `StaticHelpers`.

## Work Guidance

1. Use services for authorization request, approval, denial, revocation, and workflow behavior.
2. Keep activity UI extension points dynamic through the registered providers.
3. Preserve redirects from legacy authorization approval URLs to unified approvals unless intentionally removing compatibility.
4. Update plugin docs when authorization lifecycle or approval context contracts change.

## Verification

- Plugin tests: `vendor/bin/phpunit plugins/Activities/tests/TestCase`
- All plugin tests: `vendor/bin/phpunit --testsuite plugins`
- Changed PHP files: `vendor/bin/phpcs plugins/Activities/src`

## Child AGENTS index

No child `AGENTS.md` files are currently present.
