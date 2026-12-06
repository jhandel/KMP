# Officer reports: design

Status: **draft for review**. Branch: `feature/officer-reports`, based on `claude/plugin-integration` (see section 13). Target: several 1.5.x releases before merge.

This document plans a feature that replaces the kingdom's FormCraft officer report forms. Officers would fill in only the information KMP does not already have, and the rest would be attached automatically.

Reports come in three kinds:

- **Scheduled:** set per office, they appear as to-dos before they are due and notify office mailboxes.
- **Triggered:** KMP creates them when something happens, such as a gathering with martial activities ending.
- **Ad hoc:** filed from a catalog whenever needed, such as an injury or incident report.

Each catalog form decides who can file it: holders of certain offices, authorized members, gathering staff, or any member. Every report is owned by an office, so it reaches that office and everyone above it in the reporting chain, even when the person who filed it holds no office.

## 1. Goals and non-goals

**Goals**

1. **Each kingdom designs its own reports** in a form designer, without code: fields, sections, show/hide logic, repeating rows and data blocks. The same designer sets when each report is due, who files it and who receives it. Different kingdoms can run different reports under different rules.
2. Any value already in KMP is **attached, not asked**. Configurable data blocks pull in identity, membership, office, term, warrant, gatherings with waiver status, authorization counts, officer rosters, awards given, and reports filed by groups below the office.
3. Kingdoms can **share forms**: export and import between kingdoms, plus a platform library of starter templates.
4. Reports are scheduled **per office** (monthly, quarterly, half-year, per warrant period) and create one obligation for each branch where the office exists.
5. The current officer and their **Emergency Replacement (ER)**, who has the primary's full view and permissions, file for the office. Deputies can file too. Who else may stand in is set per schedule, from "no one" through "upline only", "another officer", "authorized in the activity" or "any member".
6. Obligations appear in **My To-Dos** a configurable number of days before they are due.
7. Office email addresses get notified when a report opens, when it is due soon, and when it is overdue.
8. A submitted report is visible to the office that owns it (including successors in that office), to every office above it in the reporting chain, and to the person who filed it.
9. **Triggered reports:** KMP creates an expected report when an event happens. The first trigger is a gathering with martial activities, other than practices, which needs an activity report from the staff responsible for those activities.
10. **Ad hoc catalog:** members see a "File a report" catalog listing only the forms they may file, based on office held, authorization, being responsible for a gathering activity, or "any member". This covers self-reported injuries, and a visiting marshal who is not an officer.
11. Ad hoc and triggered reports use the same forms, attached data, routing and visibility as scheduled ones.

**Non-goals for the first merge**

- A general public form builder (anonymous forms, payments, file-upload-heavy forms).
- Importing FormCraft submission history.
- Starting the Officers hire workflow from an accepted Application for Office. The application itself is just a catalog form (section 12); the hand-off is a later follow-up.
- Collecting government photo ID (currently asked of Exchequer applicants). KMP only tells applicants where to send it.
- Analytics beyond a compliance view and CSV export.

## 2. What the FormCraft exports tell us

There are 17 report forms, plus Application for Office (an application, analysed separately). Between them they have about 435 input fields across 9 input types: one-line text, email, textarea, dropdown, checkbox/radio, date, repeating table, display text and heading. Only the Missile Weapons Quarterly Report uses multiple pages. Conditional show/hide is used heavily, with up to 40 rules on one form.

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
| **Data block** | A configured part of a form that KMP fills from its own records (gatherings, waivers, authorizations, officers, other reports). Read-only to the filer. On submit, the records it included are saved as references (type and id), and values are read live from the database. Also called attached data. |
| **Designer** | The kingdom's screens for building forms and setting when they are due, who files them and who receives them (section 6). |
| **Template** | A platform-level starter form that any kingdom can copy and adapt. |
| **Form kind** | `scheduled`, `triggered` or `ad_hoc`. One form can be both triggered and ad hoc; an activity report is expected after a gathering but can also be filed unprompted. |
| **Schedule** | Binds a form to an office with a cadence, a due offset and a to-do lead time. |
| **Trigger** | Binds a form to an event type (for example "gathering with these activities ended") that creates obligations. |
| **Filing rules** | Who may file a catalog form: office holders, warranted officers, authorized members, gathering staff by role, or any member. |
| **Anchor** | What a report is about: an office the filer holds, a gathering, or a branch. It decides which branch the report belongs to. |
| **Owning office** | The office (at a branch) the report belongs to, used for routing and visibility. For scheduled reports it is the filer's office. For catalog reports it is resolved from the form's `route_to` setting at the anchor's branch. |
| **Obligation** | One expected report: owning office + branch + period or source event + due date. Created by a schedule or trigger. Not tied to one person. |
| **Submission** | The answers plus references to the records its data blocks included, filed by a member for an obligation or ad hoc from the catalog. |
| **Emergency Replacement (ER)** | One officer per office per branch, appointed by the primary officer, with the primary's full view and permissions for as long as they are warranted (section 9). |
| **Responsible staff** | Gathering staff marked responsible for a gathering activity or a scheduled activity. They share the to-do for that activity's reports (section 12). |
| **Sponsoring branch** | The branch that runs an activity at a gathering, when it isn't the host. Reports for that activity belong to the sponsor's office. |

## 4. Data model (Reports module, core migration stream, prefix `reports_`)

```
report_forms            id, name, slug, description, category, department_id (owner, for edit rights),
                        current_version_id, source_template_id, source_template_version, retired_at,
                        catalog_enabled (ad hoc filing allowed), filing_rules (jsonb),
                        anchor (office|gathering|branch), route_to (jsonb),
                        extra_recipients (jsonb), steward_can_view, active, timestamps/audit
report_triggers         id, report_form_id, trigger_type (gathering_with_activity|submission_answer),
                        granularity (gathering|gathering_activity|scheduled_activity),
                        config (jsonb), due_offset_days, todo_lead_days, active
report_form_versions    id, report_form_id, version, schema (jsonb), published_at, published_by
report_schedules        id, report_form_id, office_id, cadence, period_anchor_month,
                        due_offset_days, todo_lead_days, reminder_days (jsonb),
                        allow_deputies, stand_in_policy (no_one|upline_only|other_officer|
                        authorized_for_activity|any_member), stand_in_config (jsonb),
                        extra_recipients (jsonb), starts_on, ends_on, active
report_obligations      id, report_form_id, report_schedule_id | report_trigger_id,
                        source_type, source_id (a gathering, gathering activity, scheduled activity,
                        or parent submission),
                        office_id, branch_id, period_start, period_end, due_on, opens_on,
                        status (upcoming|open|submitted|late|excused),
                        submission_id, excused_by, excused_reason, timestamps
report_submissions      id, report_form_id, report_form_version_id,
                        report_obligation_id (null for unprompted ad hoc),
                        parent_submission_id (e.g. injury report linked to its activity report),
                        gathering_id (when anchored to a gathering),
                        office_id, branch_id (owning office, resolved at filing time),
                        officer_id (filer's assignment, nullable),
                        submitted_by_member_id, submitted_capacity
                        (officer|emergency_replacement|deputy|stand_in|upline|responsible_staff|
                        authorized|member),
                        status (draft|submitted|returned),
                        answers (jsonb), period_start, period_end, submitted_at, timestamps
report_submission_references
                        id, report_submission_id, field_key (data block or record picker),
                        entity_type (stored identifier, e.g. Gatherings, Activities.Authorizations,
                        Officers.Officers, Members), entity_id, position
report_submission_recipients
                        id, report_submission_id, reason (owning|upline|extra|conditional|submitter),
                        office_id, branch_id, member_id, fixed_address (only for fixed mailboxes)
```

- The `schema` and `answers` columns use jsonb. Answers are keyed by stable field keys, not labels.
- **References, not copies:** submissions store foreign keys and types, never copies of KMP data. Data block rows and record-picker answers go in `report_submission_references`, and recipients go in `report_submission_recipients`. That keeps reports joinable with everything else ("every report that included this gathering", "every report this member appears in").
- One obligation exists per (schedule, branch, period) or per (trigger, source). Unique indexes make generation idempotent.
- Scheduled forms put `route_to` on the schedule's office. Catalog forms put it on the form (section 12).
- Drafts are saved server-side so an officer can come back to a long report.
- `returned` lets an upline send a report back with a comment. The officer resubmits the same submission, and history is kept in the audit log.
- Form, version and schedule tables are configuration, so they get added to `TrainingConfigCatalog`.
- **Platform database:** `report_form_templates` (id, name, description, category, schema, defaults jsonb, version, published_by, published_at) lives in the platform database through `config/PlatformMigrations`. It holds the shared starter library (section 6).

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
      { "key": "branch_events", "type": "data_block", "source": "core.gatherings",
        "scope": "branch", "period": "report_period", "display": { "mode": "table" } }
    ]}
  ]
}
```

- **Input types:** text, textarea, email, number, date, select, multi-select checklist, yes/no, radio, table (repeating rows of scalar types), and display text/heading. These cover everything in the exports.
- **Record pickers:** `member`, `branch`, `office`, `gathering` and `activity` fields search KMP records and store the record's id, never its name. They replace free-text and dropdown copies of KMP lists, which is how today's forms drift: Application for Office asks for the group twice (free text and a dropdown that is missing Myrgenfeld and Marata), and takes the position as free text plus a "Reporting Chain" dropdown. A picker can be limited, for example to offices of a chosen department or to branches of a type. Picked records feed routing (section 12) and data blocks.
- **Attestation:** a required checkbox with a statement set in the designer ("I confirm this report is accurate"). It replaces typed-name signature and date fields: the submission already records who submitted and when.
- **Data block type:** `data_block` places configured system data at that position in the form (section 7).
- **Conditional logic:** `show_if` supports equals, in, and not-empty against another field in the same version. Hidden fields are neither validated nor stored. This covers every FormCraft rule except email routing, which moves into recipients (section 10).
- **Sensitive flag:** a field can be marked `sensitive`, for example injury details or medical follow-up. Sensitive answers are shown only to viewers who hold an additional permission (section 11).
- **Validation:** the PHP service validates every answer server-side against the version schema. A Stimulus controller handles show/hide and table rows client-side, with accessible add and remove row buttons, live announcements and labelled controls (WCAG 2.2 AA).
- **Versioning:** publishing freezes a version. Editing a published form creates a new draft version, and open obligations pick up the new version only if they have no draft yet.

## 6. Form designer and per-kingdom configuration

Each kingdom has its own database, so its forms, versions, schedules, triggers, filing rules and recipients are its own data. Two kingdoms can run completely different reports, due on different calendars, with different rules about who files them. The designer is where a kingdom keeps all of that up to date without code.

### Who can design

- A new `Manage Report Forms` permission controls the designer.
- Each form has an owning department. With a Global grant, a member can edit every form. Otherwise they can edit only forms owned by a department where they hold a current kingdom-level office. For example, the Kingdom Earl Marshal edits martial forms and the Kingdom Chatelaine edits chatelaine forms. (Open question 5.)
- Every save and publish is audited.

### Designer tabs for one form

| Tab | What the designer does there |
| --- | --- |
| **Fields** | Add, edit and reorder sections and fields. A properties panel sets the label, help text, required, options, limits, table columns and the `sensitive` flag. Field keys are generated from the label. They can be edited until the first publish and are then locked, because answers are stored by key. |
| **Logic** | Build show/hide rules by picking a field, a condition and a value. Each rule is listed in plain words ("Show *Readiness checklist* when *Demo coming up* is Yes"). Rules that point at removed fields, or that loop, are flagged. |
| **Data blocks** | Place and configure system data blocks (section 7), with a live sample of what each block returns. |
| **Preview** | Fill in the form as a chosen office, branch and period with real data blocks. It shows both the filing view and the submitted-report view, including a phone-width preview. Previews never save or send mail. |
| **When it's due** | Schedules (office, cadence, anchor month, due offset, to-do lead time, reminders, deputies, stand-in policy) and triggers (including granularity). A calendar preview shows the next obligations, for example "next four Local Chatelaine reports for the Barony of X". |
| **Who files and who receives** | Filing rules, anchor, `route_to`, extra recipients and conditional recipients. A routing tester takes a branch and sample answers and shows the owning office and the full recipient list as they resolve today. |
| **Confirmation** | The message shown after submitting and included in the filer's email, for example "email any supporting documents to the Office Application Coordinator". It replaces FormCraft's per-form autoresponder text. |
| **Versions** | Draft and published versions, a change summary on publish, a field-by-field comparison between versions, how many open reports will move to the new version, and retiring a form. Retiring stops new obligations but keeps its history. |

### Checks on publish

The server refuses to publish with an error summary that links to each problem. It checks for:

- unique keys and non-empty options
- logic that points at existing fields
- data block settings that are valid for the modules the kingdom has turned on
- `route_to` offices that exist
- schedules on offices whose branch types make sense for the cadence

### Sharing forms between kingdoms

- **Export:** a form version exports as JSON, with its schema, data block settings and, optionally, its schedule, trigger and filing-rule settings. Offices, departments, activities, gathering types and gathering activities are exported **by name**, because database ids only mean something inside one kingdom.
- **Import:** importing matches those names to the kingdom's own records. A mapping step handles anything that isn't found, and imported forms land as drafts.
- **Template library:** platform admins publish starter forms to `report_form_templates`, and designers see a **Start from a template** list. A copied form remembers its template and version, so the designer can show "the template has a newer version". A kingdom's form never changes automatically.
- **Seeding the library:** Ansteorra's converted forms (phase 10) are the first templates.
- **Curation:** only platform admins publish templates. A kingdom can submit one of its forms for consideration, and a platform admin reviews and publishes it.

### Accessibility

The designer meets WCAG 2.2 AA:

- Every action works by keyboard.
- Reordering has Move up and Move down buttons, with drag-and-drop as an optional extra (2.5.7, an alternative to dragging).
- Property fields are labelled.
- Adding, moving or removing a field is announced, and focus follows the moved item.
- Publish errors link to the field they concern.

## 7. Data blocks: including system data

A data block is a part of the form that KMP fills in, so officers don't retype what the system already knows. In the designer, a kingdom places a block, picks a source and sets its scope, period, filters and display. Examples are a seneschal report listing every gathering with its waiver status, or a martial report showing counts of authorized fighters and marshals.

```json
{ "key": "events_and_waivers", "type": "data_block", "source": "core.gatherings",
  "scope": "branch_and_children", "period": "report_period",
  "filters": { "exclude_gathering_types": ["Practice"] },
  "with": ["waiver_status", "steward"],
  "display": { "mode": "table_and_summary",
               "columns": ["name", "dates", "steward", "waiver_status"],
               "summary": ["count", "count_by:waiver_status"] } }
```

### Block settings

| Setting | Values |
| --- | --- |
| `scope` | `branch` (the report's branch), `branch_and_children` (needed for regional and kingdom reports), `region` (nearest ancestor of a chosen branch type), `kingdom` |
| `period` | `report_period`, a rolling window (for example the last 90 days), or `as_of_submission` |
| `filters` | Depend on the source: activities, gathering types, gathering activities, waiver statuses, offices, departments, membership status |
| `with` | Optional extra details a source can add, such as waiver status, activities or steward for gatherings, or expiry for authorizations |
| `display` | `table` (columns chosen from the source's fields), `summary` (count, count by a field, sum), or `table_and_summary`, plus empty-state text |

### Sources

`ReportDataSources` in the Reports module maps each source key to a resolver that calls core, Officers, Activities, Waivers and Awards **directly**, as `app/docs/module-integration.md` allows. Nothing registers into it at bootstrap.

The catalogue stays because form versions store its keys. That puts it in the "lookup keyed by strings stored in tenant data" group that module integration keeps on purpose, so keys are persisted identifiers and are never renamed. Each source declares its key, label, fields, the settings and filters it accepts, its `with` options, and a renderer, so a block looks the same on the form, on the submitted report and in exports.

| Key | Rows | Replaces or feeds |
| --- | --- | --- |
| `core.submitter` | The filer: identity, membership, and warrantable status with what is missing (`Member::warrantableReview`) | Name, legal name, membership fields on every form; Application for Office's "make sure you are Warrantable" notice |
| `core.report_context` | Office, branch, region, period, due date, term end, warrant expiration | Group, region, period, term and warrant fields |
| `core.gatherings` | Gatherings in scope and period, with type, dates, location, steward and activities | SEN-M and SEN-E events and demos tables |
| `waivers.gathering_compliance` | Gatherings in scope with waiver counts (required, collected, missing) and status | "Waivers signed?" columns; seneschal waiver checks |
| `activities.authorizations` | Current authorizations in scope for chosen activities, with counts by activity | Martial counts of authorized fighters and marshals; "Number of Authorized Marshals" |
| `activities.authorizations_approved` | Authorizations approved in the period, by the filer or within scope | MIS-Q "Marshals I authorized" |
| `officers.roster` | Officers in scope, optionally limited to offices or departments and including deputies, with warrant status and term end | SEN-M deputy block, CHA-R roster, ARM and RAP deputy marshals |
| `officers.vacancies` | Offices in scope with no current officer | Regional and seneschal reports |
| `reports.child_submissions` | Reports of chosen forms filed by branches in scope during the period. Shows a submitted, late, missing or excused grid, and optionally chosen answers as columns. | A-REG per-group health, CHA-R "Groups Reporting", regional rollups |
| `reports.previous_submission` | Chosen answers from this office's last report on this form | Showing last month's "plans for next month" beside this month's "how did it go" |
| `awards.bestowals` | Awards given at gatherings in scope during the period, optionally limited to award groups | A-SPC "A&S awards given" |

### Rules for every block

- **References, not copies:** on submit, KMP saves which rows each block included as references (entity type and id) in `report_submission_references`. The block settings come from the form version, and the period from the submission. Values are always read live from the normalized tables, and summaries are recomputed from the referenced rows.
- **What that means:** the *set* of records is fixed at submission, for example "these 14 authorizations" or "these 3 gatherings", but their values are current. A renamed gathering shows its new name. An authorization that has since expired still counts, because it was part of the report. A record removed later shows as "record removed"; soft deletes keep most of them.
- **Size:** references are small, so there is no row cap. Large blocks are paginated when viewed.
- **Privacy:** values render live, so the renderer applies each viewer's access. Report-safe fields show by default. Legal names, contact details and medical information show only to viewers with the sensitive-fields permission, or to the filer.
- **Module turned off:** a block whose module is off for the kingdom (`ModuleAvailability`) shows "not available in this kingdom". The designer warns about it on publish.
- **Wrong data:** blocks are read-only to the filer. Each row links to its source record (profile, gathering, officer record, waiver) so it can be fixed there, and every form has a free-text "corrections" note.
- **Before submitting:** blocks are recalculated each time the form opens, so fixes made at the source show up straight away.

## 8. Scheduling and obligations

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
- **Vacant offices:** an obligation is created for a vacant office only when the office has a current ER, or the schedule's stand-in policy is anything other than `no_one`. With `no_one`, a branch without the office can't run the activity itself. Another group sponsors it (section 12), and the sponsor's office reports it.
- **Mid-period assignments:** the obligation belongs to the office, so whoever holds it when it opens sees the to-do, and an outgoing officer can still submit for a closed period they served.
- **Excusing:** an upline or admin can excuse an obligation with a reason, for example a group in abeyance.

## 9. Who can submit

A `ReportEligibilityService` answers two questions:

- "Who can file this obligation?" — covered below for scheduled reports, and in section 12 for triggered ones.
- "Which catalog forms can this member file, and for which anchors?" — covered by the filing rules in section 12.

The capacity a member files in is recorded on the submission.

For a scheduled obligation:

1. **Officer and ER:** the current officer of the office at that branch, and the office's current Emergency Replacement.
2. **Deputies:** other current deputies of this office at this branch, when the schedule allows deputies.
3. **Stand-ins:** set by the schedule's `stand_in_policy`, which the designer chooses per schedule:

| Policy | Who else can file |
| --- | --- |
| `no_one` | Nobody. Only the officer, ER and allowed deputies. |
| `upline_only` | Officers in the reporting chain above the office |
| `other_officer` | Any current warranted officer in the branch (optionally limited to departments), plus uplines |
| `authorized_for_activity` | Members of the branch with a current authorization in listed activities (for example Rapier Marshal), plus uplines |
| `any_member` | Any signed-in member of the branch, plus uplines |

Stand-in and upline submissions are flagged in the UI and in the notification email ("submitted on behalf of the Rapier Marshal of the Barony of X by ..."). Uplines can always excuse or return a report, whatever the policy.

### Emergency Replacement (Officers module, in this branch)

ER parity is built in the Officers module as part of this branch, before report eligibility depends on it.

- **Model:** an office gets an `allows_emergency_replacement` setting. An ER is an assignment **to the primary office itself**, flagged `is_emergency_replacement` on `officers_officers`. Being in the same office gives parity by construction: the same granted role, the same reporting fields, and the same office-based policy checks. Examples are `getPositionPermissions`, the `canWorkWith*` supervision checks, `officesMemberCanWork` and reporting-tree access.
- **Limits:** at most one current ER per office per branch. `only_one_per_branch` and roster "the officer" displays count only the primary assignment. Rosters show "Rapier Marshal (ER)".
- **Appointment and warrant:** the current primary officer appoints their own ER. The ER gets their own warrant at appointment, through the normal warrant workflow (the requirement comes from the office), so it is already active when they need to step in. The warrant approval is the only approval needed. Admins with hire permission can also appoint or release one.
- **Parity:** full view and permissions for as long as the ER is warranted. Report to-dos go to both the officer and the ER.
- **When the primary leaves:** the ER continues alone, still with full parity, and becomes the office's only officer for to-dos, reports and supervision. The ER's assignment ends when a new primary is hired. The new primary can then appoint an ER, including the same person again.
- **Promoting the ER:** ERs are often promoted into the office. The hire screen offers **Promote ER to primary**, prefilled with the ER, office and branch. It uses the normal primary hire and warrant workflow, and ends the ER assignment when the promotion takes effect.
- **Audit:** appointments and releases are logged like other officer changes. Places that need "primary only" filter on the flag explicitly; they are listed and tested.

## 10. To-dos and notifications

**To-dos:** use the core ActionItems service rather than a new list.

- When an obligation opens, the generator calls `ActionItemService::materializeFor('Reports.ReportObligations', id, ...)` with a `dynamic` assignee. The assignee resolver wraps the eligibility service, following the pattern of `BestowalTodoAssigneeResolver` in Awards.
- Scheduled to-dos go **only to the officer and the ER**. Deputies and stand-ins see the obligation on a "Reports I can file" page but get no to-do. A vacant office without an ER has no one to give the to-do to, so the obligation shows in the uplines' compliance view instead.
- Triggered obligations give one **shared** to-do to everyone responsible (section 12). Anyone can complete it by filing, and each of them keeps seeing every outstanding report until all are in. Staff entries with no linked member can't get a to-do. If nobody responsible has an account, the to-do goes to the owning office's officer and ER.
- Submitting completes the action item. Excusing cancels it.

**Office notifications:** go to the office's address, which is the assignment's `email_address`, falling back to the office's `default_contact_address`. When an office has no address, the current officer's own email is used.

| Event | Sent to |
| --- | --- |
| Obligation opens | Office address |
| Each reminder day | Office address |
| Overdue | Office address, with a copy to the upline office's address |
| Submitted | Submitter, the owning office address, every upline office address up the effective `reports_to` chain to the kingdom, and the schedule's or form's extra recipients |
| Returned | Submitter and office address |

- **Extra recipients:** this replaces FormCraft's per-branch rules. Each entry is one of:
  - an office plus a branch resolution, which reproduces "Baron and Baroness of the branch or of the parent barony" and "Prince and Princess when the branch is in Vindheim":
    - `same_branch`
    - `nearest_filled_ancestor`
    - `ancestor_of_type` (nearest branch above of a chosen type, such as Principality; skipped when there is none)
    - `kingdom`
  - a fixed address, such as a waivers mailbox;
  - a conditional entry. Conditions can test an answer ("when `injuries` = yes, notify the Crown offices"), the owning office's branch type ("when the owning office is regional or kingdom level, notify the Crown"), or whether the branch is under a given branch ("when in Vindheim").
- **Show recipients before submitting:** the form lists who will receive it, resolved live from the current answers with the same logic as the designer's routing tester. Fixed addresses show their office name. This keeps FormCraft's "this will be sent to" lines without hand-maintained text.
- **Recipient record:** who was notified is saved as references (office, branch, member, or a fixed mailbox) in `report_submission_recipients`.
- **Late and missing reports:**
  - overdue emails as above;
  - late, missing and excused reports in the uplines' compliance view;
  - a "reports overdue" badge on the officer roster and the officer record;
  - when the officer's warrant comes up for renewal, a warning listing missed reports for the approver. Renewal is not blocked.
- **Mail delivery:** all mail goes through `QueuedMailerAwareTrait` with new DB email templates (`officer-report-open`, `-reminder`, `-overdue`, `-submitted`, `-returned`). Submission emails link to the report in KMP rather than carrying the full answers. Sensitive fields are never sent by email.

## 11. Visibility

A member can view a submission when any of these is true:

1. They submitted it. This covers a non-officer responsible for an activity, or a self-reported injury: the filer keeps read access to their own report, including its sensitive fields.
2. They currently hold the owning office at the owning branch (including its ER), or are a deputy of it. This includes successors, so a new officer can read their predecessors' reports.
3. They currently hold an office that the owning office reports to, directly or transitively, at the corresponding branch or one of its ancestors. This is computed at read time: the member's offices → `getReportingTreeOffices` (office tree downward) × their branch and its descendants (tree `lft`/`rght`). Because it is computed at read time, hierarchy changes take effect immediately.
4. The form allows stewards (`steward_can_view`) and they are a steward of the report's gathering. For example, activity reports might allow it and injury reports not. Sensitive fields stay hidden either way.
5. They hold the `Can View Officer Reports` permission (or a new `Can View All Submitted Reports` permission) in a branch scope that covers the submission's branch. This is for kingdom admins.

**Sensitive fields** additionally need `Can View Sensitive Report Fields` in scope. This follows `app/docs/privacy-boundaries.md`.

All of this lives in a `ReportSubmissionPolicy` with a matching `scopeIndex` query, so grid screens list only what the viewer may see.

## 12. Report catalog: triggered and ad hoc reports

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
| `responsible_staff` | Marked responsible on a gathering's staff for a matching gathering activity or scheduled activity | Window, for example from the gathering's start to 30 days after it ends |
| `any_member` | Any signed-in member. Filing always requires an account; officers file on behalf of non-members. | Require current membership |

Self-reported injuries use `any_member`. A visiting member responsible for an activity matches `responsible_staff` even if they hold no office and live in another group.

### Anchor and owning office

Catalog reports are often filed by someone without an office, so each form says what the report is about and which office owns it.

- **Anchor:**
  - `gathering`: the filer picks a gathering. The picker lists gatherings they are staff on first, then recent gatherings, with search. The gathering's name, dates, location, host branch, steward, activities and waiver status are attached, and the anchor branch is the activity's **sponsoring branch**, which defaults to the host. That is why a visiting marshal's report goes to the group that ran the activity, not their home group.
  - `branch`: the filer picks a branch, defaulting to their home branch, for example an incident outside a gathering.
  - `office`: the filer files as an office they hold. Scheduled reports always use this anchor.
- **`route_to`:** names the owning office, resolved at the anchor branch. When that office is vacant there, it falls back to the nearest ancestor branch where the office is filled, the same rule as `can_skip_report`. The owning office can also be chosen by an answer: a "Discipline" field maps Armored → Armored Marshal, Rapier → Rapier Marshal, Missile → Missile Marshal. This lets one injury form serve every discipline, instead of the current ARM, RAP, MIS-I and EQ-I copies.
- **Owning office from a picked office:** `route_to` can also follow an `office` picker answer, either to that office itself or to the office it reports to, at the picked or anchor branch. Application for Office uses this: the applicant picks the office and branch, and the application goes to the upline that appoints that office. That replaces its 60 "will send to" text blocks and 27 branch rules.
- **Result:** once the owning office and branch are set, routing, notifications, extra recipients (including the Crown copy for injuries) and visibility work exactly as they do for scheduled reports.

### Triggers

**`gathering_with_activity`** (first merge)

- **When it fires:** a gathering has any of the configured gathering activities. Configured gathering types (Fencing Practice, Local Martial Practice, Missile Practice, Equestrian Practice and so on) are excluded.
- **Granularity:** each trigger chooses one:
  - `gathering`: one report per gathering;
  - `gathering_activity`: one per matching activity, for example separate armored and rapier reports;
  - `scheduled_activity`: one per scheduled entry of a matching activity, for example each tournament on the schedule.
- **Timing and routing:** each obligation opens when its gathering (or scheduled entry) ends and is due `due_offset_days` later. It is anchored to the gathering, at the activity's sponsoring branch, and the owning office comes from `route_to`.
- **Assignees:** staff with a linked member who are marked responsible for the unit:
  - for a scheduled activity: staff responsible for that entry, falling back to staff responsible for its activity;
  - for a gathering activity: staff responsible for that activity or any of its scheduled entries;
  - for a gathering: staff responsible for any matching activity.

  All of them share the to-do. With none, it goes to the owning office's officer and ER.
- **Keeping in sync:**
  - a cancelled gathering excuses its obligations;
  - removing a triggering activity or scheduled entry before it ends removes the obligation;
  - changing who is responsible reassigns the to-do, because the assignee resolver is dynamic;
  - changing the sponsor re-routes open obligations.

### Gathering changes this needs (core)

- **Responsible for:** gathering staff gain an optional "responsible for" list, in a new table linking a staff entry to gathering activities (`gatherings_gathering_activities`) and scheduled activities (`gathering_scheduled_activities`). One staff member can be responsible for several, and several staff can share one. The free-text `role` stays as a display title.
- **Sponsoring branch:** each activity attached to a gathering can name a `sponsoring_branch_id` (null means the host). Reports for that activity route to the sponsor's office.
- **Gathering screens:** staff and activity screens get accessible pickers for both. Their policies follow the existing gathering-activity assignment rules.

**`submission_answer`** (later)

- When a submission of form A has an answer, such as "Were there injuries?" = yes, KMP creates an obligation for form B, assigned to the same filer and linked by `parent_submission_id`.
- This replaces the event forms' "injuries? show a notice", which currently does nothing more than show text.

### Linked reports on gatherings

Reports anchored to a gathering are listed in a Reports tab that the gathering page declares through `ModuleTabs::forGathering()`, using the gathering it already loaded. Only viewers who may see each report under section 11 see it listed.

### Application for Office

Application for Office becomes an ad hoc catalog form:

- `any_member` can file it, anchored to a picked branch.
- The owning office follows the picked office (see above), so it goes to the appointing office's upline.
- A fixed Office Application Coordinator recipient is added.
- Crown copies for regional and kingdom positions, and Principality royalty copies, come from conditional extra recipients.
- `core.submitter` shows warrantable status.
- An attestation replaces the signature and date fields.
- A confirmation message gives the next steps.

Turning an accepted application into an Officers hire is the first follow-up after the first merge.

### Injured person versus filer

The person filing an injury report may not be the injured person. The injured-person field is a member picker that attaches their identity, with free-text name fields for non-members. Those fields are `sensitive`.

### Mapping today's martial forms

| Today | Becomes |
| --- | --- |
| ARM, RAP monthly | A scheduled form on each marshal office |
| ARM, RAP, MIS-E, EQ-E event | A shared "Martial activity report": triggered per gathering activity (or per scheduled activity) for martial activities, also available in the catalog, anchored to the gathering at the sponsoring branch, with the owning office chosen by discipline |
| ARM, RAP, MIS-I, EQ-I injury | A shared "Injury or incident report": ad hoc, `any_member`, anchored to a gathering or branch, with the owning office chosen by discipline, and also created by `submission_answer` |
| MIS-Q quarterly | A scheduled form on the missile marshal office |

## 13. Placement and branch strategy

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

## 14. Phases

| Phase | Delivers | Exit check |
| --- | --- | --- |
| 0 | This design agreed; open questions answered | Sign-off |
| 1 | Module skeleton (folder, routes, `ModuleAvailability` entry off by default, core-stream migrations, `AGENTS.md`); forms and versions; schema validator; form renderer with logic, tables, record pickers and attestation; designer **Fields**, **Logic**, **Preview** and **Versions** tabs; `Manage Report Forms` permission with department ownership | PHPUnit for the validator and publish checks; Jest for the renderer and designer; keyboard-only designer walkthrough |
| 2 | Data blocks: `ReportDataSources` with scope, period, filters, `with` and display settings; core and Officers sources; designer **Data blocks** tab; submission references and live rendering with per-viewer field access; submit, draft and view for current officers | One real form (Local Chatelaine) end to end; source tests over branch and branch-and-children scopes; reference round trip |
| 3 | Schedules; obligation generator command and platform schedule; to-dos via ActionItems; office email notifications; designer **When it's due** tab with calendar preview | Command tests over month, quarter and anchor edge cases; mail templates |
| 4 | Officers: Emergency Replacement (`allows_emergency_replacement`, `is_emergency_replacement`, appointment by the primary with its own warrant, one per branch, full parity, continuing alone after the primary leaves and ending when a new primary is hired, Promote ER to primary, roster display, audit) | Parity tests across permissions, supervision checks and reporting tree; one-per-branch and primary-only filters; lifecycle tests (primary leaves, new primary hired, ER promoted) |
| 5 | Eligibility: officer and ER, deputies, stand-in policies, uplines; vacant-office obligations | Rapier `no_one` vs `authorized_for_activity` scenario tests |
| 6 | Visibility policy and scope (all uplines, steward setting); submissions grid; compliance view; roster overdue badge; warrant-renewal warning; CSV export; return for revision; `reports.child_submissions` and `reports.previous_submission` sources | Policy tests over a three-level tree and two tenants; regional rollup test |
| 7 | Catalog: filing rules, File a report page, gathering and branch anchors, `route_to` with fallback, answer-based and picked-office routing; conditional recipients with `ancestor_of_type` and branch-type conditions; recipient preview for filers; designer **Confirmation** and **Who files and who receives** tabs with the routing tester; sensitive fields; Activities, Waivers and Awards sources | Self-reported injury → Rapier Marshal and Crown test; visiting marshal → sponsoring branch test |
| 8 | Gathering staff "responsible for" and activity sponsoring branch (core); triggers with the three granularities, shared to-dos and sync on gathering changes; linked reports on gathering pages; `submission_answer` | Gathering lifecycle tests (cancel, activity removed, responsibility changed, sponsor changed) |
| 9 | Sharing: export and import by name with a mapping step; platform `report_form_templates` curated by platform admins, with kingdom submissions; Start from a template; "newer template version" notice | Round trip between two tenants with different office names |
| 10 | Build Ansteorra's forms in the designer (data, not code) using the net-new list, including Application for Office; publish them as the first templates; training tenant; published docs; pilot with one department | Department sign-off; then merge |

**First follow-up after merge:** an accepted Application for Office opens the Officers hire workflow, prefilled with the applicant, office and branch.

## 15. Decisions and open questions

Decided on 2026-12-05:

| # | Topic | Decision |
| --- | --- | --- |
| 1 | Stand-ins | Per-schedule `stand_in_policy`: `no_one`, `upline_only`, `other_officer`, `authorized_for_activity` or `any_member`. With `no_one`, another group sponsors the activity. |
| 2 | ER | Emergency Replacement with full parity, built in this branch (section 9). Appointed by the primary officer, one per office per branch, warranted at appointment, full access for as long as they are warranted. Continues alone after the primary leaves, and ends when a new primary is hired; can be promoted into the office. |
| 3 | To-dos | Scheduled to-dos go only to the officer and ER. Triggered to-dos are shared by everyone responsible. |
| 4 | Upline visibility | All uplines to the kingdom |
| 5 | Designer access | Department heads (kingdom-level office in the owning department) plus Global permission holders |
| 6 | Late reports | Overdue emails and the compliance view, a roster badge, and a warning on warrant renewal (not a block) |
| 7 | Landed nobility | Existing offices: `Landed Nobility` (Local Group, reports to Crown), `Crown`, `Principality Coronet` and `Principality Consort`. No fixed addresses are needed. |
| 8 | Branch strategy | Build on `claude/plugin-integration` and merge both together; Reports is off per kingdom until ready |
| 9 | Finding who's responsible | A new gathering staff "responsible for" link to activities and scheduled activities, instead of matching role names |
| 10 | Report count | Granularity set per trigger: per gathering, per gathering activity or per scheduled activity |
| 11 | No-login filing | No. Filing requires an account, and officers file for non-members. |
| 12 | Stewards | A per-form `steward_can_view` setting |
| 13 | Templates | Platform admins curate; kingdoms submit forms for consideration |
| 14 | Data blocks | Store references (foreign keys and types), not copies; values are read live |
| 15 | Application to hire | First follow-up after the first merge |
| — | Sponsor | Recorded per gathering activity (`sponsoring_branch_id`) |

No questions are open.
