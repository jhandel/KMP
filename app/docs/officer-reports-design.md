# Officer reports: design

Status: **draft for review**. Branch: `feature/officer-reports`, based on `claude/plugin-integration` (see section 12). Target: several 1.5.x releases before merge.

This document plans a feature that replaces the kingdom's FormCraft officer report forms. Officers would fill in only the information KMP does not already have, and the rest would be attached automatically.

Reports come in three kinds:

- **Scheduled:** set per office, they appear as to-dos before they are due and notify office mailboxes.
- **Triggered:** KMP creates them when something happens, such as a gathering with martial activities ending.
- **Ad hoc:** filed from a catalog whenever needed, such as an injury or incident report.

Each catalog form decides who can file it: holders of certain offices, authorized members, gathering staff, or any member. Every report is owned by an office, so it reaches that office and everyone above it in the reporting chain, even when the person who filed it holds no office.

## 1. Goals and non-goals

**Goals**

1. Kingdom admins configure report forms without code: fields, sections, conditional display and repeating rows.
2. Any value already in KMP is **attached, not asked**: identity, membership, office, branch, region, term, warrant, deputies, events, authorizations and waivers.
3. Reports are scheduled **per office** (monthly, quarterly, half-year, per warrant period) and create one obligation for each branch where the office exists.
4. The current officer, their deputies, and configured proxies such as a warranted officer or an authorized marshal can submit for the office.
5. Obligations appear in **My To-Dos** a configurable number of days before they are due.
6. Office email addresses get notified when a report opens, when it is due soon, and when it is overdue.
7. A submitted report is visible to the office that owns it (including successors in that office), to every office above it in the reporting chain, and to the person who filed it.
8. **Triggered reports:** KMP creates an expected report when an event happens. The first trigger is a gathering with martial activities, other than practices, which needs an activity report from the Martial in Charge.
9. **Ad hoc catalog:** members see a "File a report" catalog listing only the forms they may file, based on office held, authorization, gathering staff role, or "any member". This covers self-reported injuries, and a visiting Martial in Charge who is not an officer.
10. Ad hoc and triggered reports use the same forms, attached data, routing and visibility as scheduled ones.

**Non-goals for the first merge**

- A general public form builder (anonymous forms, payments, file-upload-heavy forms).
- Importing FormCraft submission history.
- "Application for Office": it is in the export bundle, but it is a hiring workflow, not a report.
- Analytics beyond a compliance view and CSV export.

## 2. What the FormCraft exports tell us

There are 17 report forms (plus Application for Office). Between them they have about 435 input fields across 9 input types: one-line text, email, textarea, dropdown, checkbox/radio, date, repeating table, display text and heading. Only the Missile Weapons Quarterly Report uses multiple pages. Conditional show/hide is used heavily, with up to 40 rules on one form.

Most of what officers type today is already in KMP:

| Currently typed by hand | KMP source | Forms affected |
| --- | --- | --- |
| SCA name, legal name, email, phone, address | Member profile | All 17 |
| Membership number and expiration | Member profile | 14 |
| Group or branch, region | Officer assignment branch, ancestor branch by type | 13 and 8 |
| Office, term end, warrant expiration | Officer assignment, current warrant | CHA-L, CHA-R, SMO |
| Reporting month, quarter or half | The obligation's period | 9 |
| Today's date | Submission timestamp | 4 |
| Deputy roster | Current deputies of the office at that branch | SEN-M, CHA-R, ARM, RAP |
| Local events with dates and autocrats | Gatherings hosted by the branch in the period | SEN-M, SEN-E, HER-L |
| Waivers signed at demos | Waivers module gathering compliance | SEN-M, SEN-E |
| Marshals authorized, authorized marshal counts | Activities authorizations | MIS-Q, ARM, RAP |
| cc email boxes, Recipients box | Routing from the office hierarchy | 10 |
| Region and branch email routing rules (27+ per form) | `reports_to` chain and office email addresses | 12 |

What stays **net new** is mostly narrative ("how is your group doing", successes, problems, plans), counts KMP does not track (newcomers, gate count, horses, participants by discipline), yes/no questions about the period, and incident details.

The structural problems listed in the analysis go away, because nothing is matched by string any more: misspelled branch names that silently drop routing, branches missing from dropdowns, cross-wired cc boxes, address typos, region naming drift, and forms with no fixed recipient.

**Security:** nine exports contain plain-text SMTP credentials. The raw exports must never be committed to this repository, and those passwords should be rotated.

## 3. Concepts

| Term | Meaning |
| --- | --- |
| **Report form** | A configurable form definition, for example "Local Chatelaine Report". Has versions. |
| **Form version** | An immutable, published snapshot of a form's fields and logic. Submissions point to the version they were filled against. |
| **Attached data** | A value KMP supplies from its own records, shown read-only on the form and frozen into the submission. |
| **Form kind** | `scheduled`, `triggered` or `ad_hoc`. One form can be both triggered and ad hoc; an activity report is expected after a gathering but can also be filed unprompted. |
| **Schedule** | Binds a form to an office with a cadence, a due offset and a to-do lead time. |
| **Trigger** | Binds a form to an event type (for example "gathering with these activities ended") that creates obligations. |
| **Filing rules** | Who may file a catalog form: office holders, warranted officers, authorized members, gathering staff by role, or any member. |
| **Anchor** | What a report is about: an office the filer holds, a gathering, or a branch. It decides which branch the report belongs to. |
| **Owning office** | The office (at a branch) the report belongs to, used for routing and visibility. For scheduled reports it is the filer's office. For catalog reports it is resolved from the form's `route_to` setting at the anchor's branch. |
| **Obligation** | One expected report: owning office + branch + period or source event + due date. Created by a schedule or trigger. Not tied to one person. |
| **Submission** | The answers plus the frozen attached data, filed by a member for an obligation or ad hoc from the catalog. |

## 4. Data model (Reports module, core migration stream, prefix `reports_`)

```
report_forms            id, name, slug, description, category, current_version_id,
                        catalog_enabled (ad hoc filing allowed), filing_rules (jsonb),
                        anchor (office|gathering|branch), route_to (jsonb),
                        extra_recipients (jsonb), active, timestamps/audit
report_triggers         id, report_form_id, trigger_type (gathering_with_activity|submission_answer),
                        config (jsonb), due_offset_days, todo_lead_days, assignee_rules (jsonb), active
report_form_versions    id, report_form_id, version, schema (jsonb), published_at, published_by
report_schedules        id, report_form_id, office_id, cadence, period_anchor_month,
                        due_offset_days, todo_lead_days, reminder_days (jsonb),
                        generate_when_vacant, allow_deputies, proxy_rules (jsonb),
                        extra_recipients (jsonb), starts_on, ends_on, active
report_obligations      id, report_form_id, report_schedule_id | report_trigger_id,
                        source_type, source_id (e.g. Gatherings/42, or a parent submission),
                        office_id, branch_id, period_start, period_end, due_on, opens_on,
                        assigned_member_ids (jsonb, for trigger assignees such as the MIC),
                        status (upcoming|open|submitted|late|excused),
                        submission_id, excused_by, excused_reason, timestamps
report_submissions      id, report_form_id, report_form_version_id,
                        report_obligation_id (null for unprompted ad hoc),
                        parent_submission_id (e.g. injury report linked to its activity report),
                        gathering_id (when anchored to a gathering),
                        office_id, branch_id (owning office, resolved at filing time),
                        officer_id (filer's assignment, nullable),
                        submitted_by_member_id, submitted_capacity
                        (officer|deputy|proxy|upline|gathering_staff|authorized|member),
                        status (draft|submitted|returned),
                        answers (jsonb), attached (jsonb snapshot), recipients (jsonb snapshot),
                        submitted_at, timestamps
```

- The `schema`, `answers` and `attached` columns use jsonb. Answers are keyed by stable field keys, not labels.
- One obligation exists per (schedule, branch, period) or per (trigger, source). Unique indexes make generation idempotent.
- Scheduled forms put `route_to` on the schedule's office. Catalog forms put it on the form (section 11).
- Drafts are saved server-side so an officer can come back to a long report.
- `returned` lets an upline send a report back with a comment. The officer resubmits the same submission, and history is kept in the audit log.
- Form, version and schedule tables are configuration, so they get added to `TrainingConfigCatalog`.

## 5. Form schema

A version's `schema` is an ordered list of sections, each with fields:

```json
{
  "sections": [
    { "key": "group_health", "title": "Group health", "fields": [
      { "key": "newcomers", "type": "number", "label": "Newcomers this month", "required": true, "min": 0 },
      { "key": "demo_soon", "type": "yes_no", "label": "Demo or kingdom event in the next 3-6 months?" },
      { "key": "demo_ready", "type": "checklist", "label": "Readiness", "options": ["..."],
        "show_if": { "field": "demo_soon", "equals": true } },
      { "key": "practices", "type": "table", "label": "Practices",
        "columns": [ { "key": "date", "type": "date" }, { "key": "attendance", "type": "number" } ] },
      { "key": "attached_events", "type": "attached", "source": "core.branch_gatherings_in_period" }
    ]}
  ]
}
```

- **Input types:** text, textarea, email, number, date, select, multi-select checklist, yes/no, radio, table (repeating rows of scalar types), and display text/heading. These cover everything in the exports.
- **Attached type:** `attached` places a data source's output in the form at that position.
- **Conditional logic:** `show_if` supports equals, in, and not-empty against another field in the same version. Hidden fields are neither validated nor stored. This covers every FormCraft rule except email routing, which moves into recipients (section 9).
- **Sensitive flag:** a field can be marked `sensitive`, for example injury details or medical follow-up. Sensitive answers are shown only to viewers who hold an additional permission (section 10).
- **Validation:** the PHP service validates every answer server-side against the version schema. A Stimulus controller handles show/hide and table rows client-side, with accessible add and remove row buttons, live announcements and labelled controls (WCAG 2.2 AA).
- **Versioning:** publishing freezes a version. Editing a published form creates a new draft version, and open obligations pick up the new version only if they have no draft yet.

## 6. Attached data sources

`ReportDataSources` in the Reports module is a fixed catalogue that maps each attachable key to a resolver. Resolvers call core, Officers, Activities and Waivers services and tables **directly**, as `app/docs/module-integration.md` allows. Nothing registers into it at bootstrap.

The catalogue itself stays because form versions store its keys (`core.branch_gatherings_in_period`). That puts it in the "lookup keyed by strings stored in tenant data" group that module integration keeps on purpose. Keys are therefore persisted identifiers and are never renamed. A source whose module is turned off for the kingdom (`ModuleAvailability`) resolves to "not available" instead of failing.

Each source declares a key, a label, an output shape (scalar, record or list of rows), and a resolver that takes the report context (member, office, branch, officer assignment, period). It also declares a renderer for display, so the same attached data looks identical on the form, on the submitted report and in the email.

**First sources**

| Key | Supplies |
| --- | --- |
| `core.submitter_identity` | SCA name, legal name, email, phone, address |
| `core.membership` | Membership number and expiration |
| `core.branch` | Branch, plus nearest ancestors by type (region, principality) |
| `core.period` | Period label, start, end and due date |
| `core.branch_gatherings_in_period` | Gatherings hosted by the branch: name, dates, steward |
| `officers.assignment` | Office, start and end of term, current warrant expiration |
| `officers.deputies` | Current deputies of the office at the branch, with membership status |
| `activities.authorized_in_branch` | Members of the branch with current authorizations for configured activities, with counts |
| `activities.authorized_by_submitter_in_period` | Authorizations the submitter approved during the period ("Marshals I authorized") |
| `waivers.gathering_compliance_in_period` | Branch gatherings with waiver status |

- The schedule or field configures which source options apply, such as which activities count as "Rapier" for a rapier report.
- **Freeze on submit:** when a report is submitted, the attached values are frozen into `attached`, so a report reads the same years later even if profiles change.
- **Wrong data:** attached values are read-only on the form. When something is wrong, the form links to the source record (profile, gathering, officer record) to fix it. A free-text "corrections" note is available on every form.

## 7. Scheduling and obligations

A schedule binds one form to one office. It applies at every branch where that office exists, using the office's `applicable_branch_types`.

| Cadence | Period | Notes |
| --- | --- | --- |
| Monthly | Calendar month | |
| Quarterly | 3 months from `period_anchor_month` | SMO quarters start in December (anchor 12). Chatelaine quarters start in January. |
| Half-yearly | 6 months from the anchor | SEN-E uses January–June and July–December. |
| Per warrant period | The kingdom's warrant periods | Closest existing concept to "end of reign"; KMP has no reign model. |
| Annual | 12 months from the anchor | |

- `due_offset_days` sets the due date relative to the period end, for example 10 days after the month ends.
- `todo_lead_days` sets `opens_on = due_on - todo_lead_days`. This is the "show in to-dos N days before due" requirement, set per schedule.
- `reminder_days` lists extra reminders, for example `[3, 0, -7]` days relative to the due date.
- A daily `officer_reports generate` command creates upcoming obligations, opens them, and marks late ones. It is added to the platform schedule allowlist and seeded as a `platform_schedules` row.
- **Vacant offices:** when `generate_when_vacant` is off, an obligation is created only where the office has a current officer. When it is on, obligations are created for vacant offices too, so a proxy can file. That is the rapier marshal use case.
- **Mid-period assignments:** the obligation belongs to the office, so whoever holds it when it opens sees the to-do, and an outgoing officer can still submit for a closed period they served.
- **Excusing:** an upline or admin can excuse an obligation with a reason, for example a group in abeyance.

## 8. Who can submit

A `ReportEligibilityService` answers two questions:

- "Who can file this obligation?" — covered below for scheduled reports, and in section 11 for triggered ones.
- "Which catalog forms can this member file, and for which anchors?" — covered by the filing rules in section 11.

The capacity a member files in is recorded on the submission.

For a scheduled obligation:

1. **Officer:** a current officer of the office at that branch.
2. **Deputy:** a current officer whose assignment is `deputy_to` this office at this branch, if the schedule allows deputies. Optionally this is limited to deputy offices flagged as acting with the primary's authority (see the ER deputy question in section 14).
3. **Proxy:** someone matched by one of the schedule's proxy rules. Each rule is limited to the obligation's branch (and optionally its children):
   - `warranted_officer_in_branch`: any member with a current warranted officer assignment in the branch, optionally limited to listed offices or departments.
   - `authorized_for_activity`: members of the branch with a current authorization for listed activities, for example Rapier Marshal.
4. **Upline:** current officers in the reporting chain above the office can file or correct a report on the office's behalf.

Proxy and upline submissions are flagged in the UI and in the notification email ("submitted on behalf of the Rapier Marshal of the Barony of X by ...").

## 9. To-dos and notifications

**To-dos:** use the core ActionItems service rather than a new list.

- When an obligation opens, the generator calls `ActionItemService::materializeFor('Reports.ReportObligations', id, ...)` with a `dynamic` assignee. The assignee resolver wraps the eligibility service, following the pattern of `BestowalTodoAssigneeResolver` in Awards.
- By default, to-dos go to officers and deputies. Proxies see the obligation on a "Reports I can file" page but get no to-do unless the office is vacant. This avoids flooding every authorized marshal every month. (Open question 3.)
- Triggered obligations go to the trigger's assignees, for example the gathering's Martial in Charge. Staff entries that are free text with no linked member cannot get a to-do, so those obligations fall back to the owning office (section 11).
- Submitting completes the action item. Excusing cancels it.

**Office notifications:** go to the office's address, which is the assignment's `email_address`, falling back to the office's `default_contact_address`. When an office has no address, the current officer's own email is used.

| Event | Sent to |
| --- | --- |
| Obligation opens | Office address |
| Each reminder day | Office address |
| Overdue | Office address, with a copy to the upline office's address (configurable) |
| Submitted | Submitter, the owning office address, every upline office address up the effective `reports_to` chain (stopping at the configured depth), and the schedule's or form's extra recipients |
| Returned | Submitter and office address |

- **Extra recipients:** this replaces FormCraft's per-branch rules. Each entry is one of:
  - an office plus a branch resolution (`same_branch`, `nearest_filled_ancestor`, `kingdom`), which reproduces "Baron and Baroness of the branch or of the parent barony";
  - a fixed address, such as a waivers mailbox;
  - a conditional entry ("when field `injuries` = yes, notify the Crown offices").
- **Recipient snapshot:** the recipient list is frozen on the submission for audit purposes.
- **Mail delivery:** all mail goes through `QueuedMailerAwareTrait` with new DB email templates (`officer-report-open`, `-reminder`, `-overdue`, `-submitted`, `-returned`). Submission emails link to the report in KMP rather than carrying the full answers. Sensitive fields are never sent by email.

## 10. Visibility

A member can view a submission when any of these is true:

1. They submitted it. This covers a non-officer Martial in Charge or a self-reported injury: the filer keeps read access to their own report, including its sensitive fields.
2. They currently hold the owning office at the owning branch, or are a deputy of it. This includes successors, so a new officer can read their predecessors' reports.
3. They currently hold an office that the owning office reports to, directly or transitively, at the corresponding branch or one of its ancestors. This is computed at read time: the member's offices → `getReportingTreeOffices` (office tree downward) × their branch and its descendants (tree `lft`/`rght`). Because it is computed at read time, hierarchy changes take effect immediately.
4. They hold the `Can View Officer Reports` permission (or a new `Can View All Submitted Reports` permission) in a branch scope that covers the submission's branch. This is for kingdom admins.

**Sensitive fields** additionally need `Can View Sensitive Report Fields` in scope. This follows `app/docs/privacy-boundaries.md`.

All of this lives in a `ReportSubmissionPolicy` with a matching `scopeIndex` query, so grid screens list only what the viewer may see.

## 11. Report catalog: triggered and ad hoc reports

| Kind | How it starts | Examples |
| --- | --- | --- |
| Scheduled | A schedule on an office, every period | Monthly chatelaine, quarterly missile, SMO quarterly |
| Triggered | An event in KMP creates an obligation with a to-do | Activity report after a gathering with rapier or armored activities |
| Ad hoc | A member chooses the form from the catalog | Injury report, incident report, an activity report nobody prompted |

### Filing rules

A catalog form lists its filing rules. A member who matches any rule sees the form under **File a report**, and the server checks again on submit.

| Rule | Matches | Options |
| --- | --- | --- |
| `holds_office` | A current officer of listed offices or departments | Include deputies; branch types |
| `warranted_officer` | Anyone holding a current warranted office | Limit to departments |
| `authorized_for_activity` | A current authorization in listed Activities-module activities (for example Rapier Marshal) | — |
| `gathering_staff` | Listed on a gathering's staff, with a role matching configured names (for example "Martial in Charge", "MIC") | Window, for example from the gathering's start to 30 days after it ends |
| `any_member` | Any signed-in member | Require current membership |

Self-reported injuries use `any_member`. A visiting Martial in Charge matches `gathering_staff` even if they hold no office and live in another group.

### Anchor and owning office

Catalog reports are often filed by someone without an office, so each form says what the report is about and which office owns it.

- **Anchor:**
  - `gathering`: the filer picks a gathering. The picker lists gatherings they are staff on first, then recent gatherings, with search. The gathering's name, dates, location, host branch, steward, activities and waiver status are attached, and the anchor branch is the **host** branch. That is why a visiting MIC's report goes to the host group, not their home group.
  - `branch`: the filer picks a branch, defaulting to their home branch, for example an incident outside a gathering.
  - `office`: the filer files as an office they hold. Scheduled reports always use this anchor.
- **`route_to`:** names the owning office, resolved at the anchor branch. When that office is vacant there, it falls back to the nearest ancestor branch where the office is filled, the same rule as `can_skip_report`. The owning office can also be chosen by an answer: a "Discipline" field maps Armored → Armored Marshal, Rapier → Rapier Marshal, Missile → Missile Marshal. This lets one injury form serve every discipline, instead of the current ARM, RAP, MIS-I and EQ-I copies.
- **Result:** once the owning office and branch are set, routing, notifications, extra recipients (including the Crown copy for injuries) and visibility work exactly as they do for scheduled reports.

### Triggers

**`gathering_with_activity`** (first merge)

- **When it fires:** when a gathering has any of the configured gathering activities. Configured gathering types (for example Practice) are excluded.
- **Obligation:** one per gathering per form. It opens when the gathering ends and is due `due_offset_days` later. The anchor is the gathering, and the owning office comes from `route_to`.
- **Assignees:** gathering staff whose role matches the configured MIC names and who are linked to a member. With none, the to-do goes to the owning office.
- **Keeping in sync:** a cancelled gathering excuses the obligation. Removing the triggering activities before the gathering ends removes it. Changing the MIC reassigns the to-do, because the assignee resolver is dynamic.

**`submission_answer`** (later)

- When a submission of form A has an answer, such as "Were there injuries?" = yes, KMP creates an obligation for form B, assigned to the same filer and linked by `parent_submission_id`.
- This replaces the event forms' "injuries? show a notice", which currently does nothing more than show text.

### Linked reports on gatherings

Reports anchored to a gathering are listed in a Reports tab that the gathering page declares through `ModuleTabs::forGathering()`, using the gathering it already loaded. Only viewers who may see each report under section 10 see it listed.

### Injured person versus filer

The person filing an injury report may not be the injured person. The injured-person field is a member picker that attaches their identity, with free-text name fields for non-members. Those fields are `sensitive`.

### Mapping today's martial forms

| Today | Becomes |
| --- | --- |
| ARM, RAP monthly | A scheduled form on each marshal office |
| ARM, RAP, MIS-E, EQ-E event | A shared "Martial activity report": triggered by gatherings with martial activities, also available in the catalog, anchored to a gathering, with the owning office chosen by discipline |
| ARM, RAP, MIS-I, EQ-I injury | A shared "Injury or incident report": ad hoc, `any_member`, anchored to a gathering or branch, with the owning office chosen by discipline, and also created by `submission_answer` |
| MIS-Q quarterly | A scheduled form on the missile marshal office |

## 12. Placement and branch strategy

This work builds on `claude/plugin-integration`, which ends the plugin architecture for the four domains (see `app/docs/module-integration.md`). Merging `feature/officer-reports` into `dev` lands both.

**Branches**

- `claude/plugin-integration` takes `dev` merges and any module-integration fixes. `feature/officer-reports` merges it, or `dev` directly, to stay current.
- Persisted identifiers are fixed from the first phase and never renamed: `entity_type` values such as `Reports.ReportObligations`, `ReportDataSources` keys, workflow keys and public URLs. This follows the module integration rules.

**Reports is a module, not a plugin.**

- **Location and naming:** it lives in `app/plugins/Reports` (namespace `Reports`, routes under `/reports`). The plugin container is only a folder and routing boundary.
- **Dependencies:** it depends directly on Officers, Activities, Waivers and core gatherings through constructor injection, ORM associations and method calls. No registry, event or `class_exists` guard is added to avoid naming a module.
- **Per-kingdom switch:** `Reports` is added to `ModuleAvailability::MODULES`, off by default. Platform admins turn it on per kingdom from the tenant Config page, starting with training and a pilot kingdom. This is how it ships dark in 1.5.x releases once merged, and it replaces a `Plugin.*.Active` flag.
- **Migrations:** new tables go in `app/config/Migrations`, after `TenantMigrationPlan::CORE_CUTOFF`, with the `reports_` prefix. There is no module migration stream. Form, version, schedule and trigger tables are added to `TrainingConfigCatalog`.
- **Host pages:** gathering, branch, office and member pages show their Reports tab through `ModuleTabs`, passing the record they already loaded.
- **Navigation:** one navigation provider for the domain, like the other modules (session-cached).
- **Cross-module queries:** associations such as `Gatherings hasMany ReportSubmissions` or `Offices hasMany ReportSchedules` are added when a screen needs them. Examples are an "activity report missing" column on the gatherings grid, and a compliance view joining office, department, branch and warrant.
- **Kept handler maps:** to-dos register `Reports.ReportObligations` completion and delegation handlers in the ActionItems handler maps. Those maps are keyed by stored `entity_type`, so module integration keeps them.
- **Workflow engine (later):** expose "Report submitted" as a workflow trigger and "Expect a report" as a workflow action in the lazily built workflow catalogue. Admins could then define new triggers without code, alongside the built-in `gathering_with_activity` trigger.
- **Conventions:** grids use `DataverseGridTrait` and `BaseGridColumns`. The module gets its own `AGENTS.md` (indexed in `app/plugins/AGENTS.md`), its `src` goes in `phpdoc.dist.xml`, and published docs follow as phases land.

## 13. Phases

| Phase | Delivers | Exit check |
| --- | --- | --- |
| 0 | This design agreed; open questions answered | Sign-off |
| 1 | Module skeleton (folder, routes, `ModuleAvailability` entry off by default, core-stream migrations, `AGENTS.md`); forms and versions; schema validator; form renderer with conditional logic and tables; admin form editor (structured field list, not drag-and-drop) | PHPUnit for the validator; Jest for the renderer; accessibility review |
| 2 | `ReportDataSources` catalogue with core and Officers sources; freeze on submit; submit, draft and view for current officers | One real form (Local Chatelaine) end to end |
| 3 | Schedules; obligation generator command and platform schedule; to-dos via ActionItems; office email notifications | Command tests over month, quarter and anchor edge cases; mail templates |
| 4 | Eligibility: deputies, proxies, uplines; vacant-office obligations | Rapier proxy scenario test |
| 5 | Visibility policy and scope; submissions grid; compliance view (open, late, excused by branch and office); CSV export; return-for-revision | Policy tests over a three-level tree and two tenants |
| 6 | Catalog: filing rules, File a report page, gathering and branch anchors, `route_to` with fallback and answer-based offices; conditional recipients; sensitive fields; Activities and Waivers sources | Self-reported injury → Rapier Marshal and Crown test; visiting MIC → host branch test |
| 7 | Triggers: `gathering_with_activity` with MIC assignees and sync on gathering changes; linked reports on gathering pages; `submission_answer` | Gathering lifecycle tests (cancel, activity removed, MIC changed) |
| 8 | Configure Ansteorra's forms (data, not code) using the net-new list; training tenant; published docs; pilot with one department | Department sign-off; then merge |

## 14. Open questions

1. **Proxy rule for the rapier case.** Should "warranted officer" mean any member holding a warranted office in the branch, or a member with a current authorization (for example Rapier Marshal) who is not necessarily warranted? The design supports both. Which should be the default?
2. **ER deputies.** What exactly should "ER deputy has the same view and permissions as the primary" cover: just reports, or all of the office's granted role and supervision checks? The proposal is a flag on deputy offices (`acts_as_primary`) in the Officers module. Reports would honor it in eligibility and visibility, and the broader permission parity would be its own change.
3. **To-dos for proxies.** Should proxies get to-dos only when the office is vacant (proposed), or always?
4. **Upline visibility depth.** Should every upline up to the kingdom see every report, or only up to a configurable depth? The requirement says all uplines, so the default would be unlimited.
5. **Who configures schedules.** Kingdom department heads for their department's offices, or only kingdom admins?
6. **Late or missing reports.** Do they affect anything, such as warrant renewal or a flag on the roster, or are they informational only?
7. **Landed nobility.** Are Baron and Baroness offices in KMP for Ansteorra, so they can be extra recipients, or do they need fixed addresses?
8. **Branch strategy.** *Decided:* build on `claude/plugin-integration` and merge both together. After merge, Reports stays off per kingdom through `ModuleAvailability` until it is ready.
9. **Identifying the Martial in Charge.** Gathering staff roles are free text today. Should we match a configured list of role names, or add a structured staff-role catalog to gatherings? With modules, the catalog is ordinary core code that Reports can use directly, so the cost is just the core migration and UI.
10. **What triggers an activity report.** Which gathering activities count, and which gathering types (Practice) are excluded? Is it one report per gathering, or one per discipline when a gathering has both armored and rapier?
11. **Filing without logging in.** Must a non-member, or someone without an account, be able to file an injury report? The current design requires signing in.
12. **Gathering stewards.** Should stewards (autocrats) see the reports anchored to their gathering, or only the owning office chain and the filer?
