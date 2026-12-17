# Officer reports: design

Status: **draft for review**. Branch: `feature/officer-reports`, based on `claude/plugin-integration` (see section 13). Target: several 1.5.x releases before the first merge, which lands Release 1 (section 14).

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

**Non-goals**

- A general public form builder (anonymous forms, payments, file-upload-heavy forms).
- Importing FormCraft submission history.
- Starting the Officers hire workflow from an accepted Application for Office. The application itself is just a catalog form (section 12); the hand-off is a later follow-up.
- Collecting government photo ID (currently asked of Exchequer applicants). KMP only tells applicants where to send it.
- New statistics beyond the compliance view and CSV export. The existing statistics pages only move to Analytics (section 13).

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
| **Data block** | A configured part of a form that KMP fills from its own records (gatherings, waivers, authorizations, officers, other reports). Read-only to the filer. On submit, the records it included are saved as references (type and id), and anything it computed is saved as it was. Also called attached data. |
| **Designer** | The kingdom's screens for building forms and setting when they are due, who files them and who receives them (section 6). |
| **Template** | A platform-level starter form that any kingdom can copy and adapt. |
| **Form kind** | `scheduled`, `triggered` or `ad_hoc`. One form can be both triggered and ad hoc; an activity report is expected after a gathering but can also be filed unprompted. |
| **Schedule** | Binds a form to an office with a cadence, a due offset and a to-do lead time. |
| **Trigger** | Binds a form to an event type (for example "gathering with these activities ended") that creates obligations. |
| **Filing rules** | Who may file a catalog form: office holders, warranted officers, authorized members, staff responsible for a gathering activity, or any member. |
| **Anchor** | What a report is about: an office the filer holds, a gathering, or a branch. It decides which branch the report belongs to. |
| **Owning office** | The office (at a branch) the report belongs to, used for routing and visibility. For scheduled reports it is the filer's office. For catalog reports it is resolved from the form's `route_to` setting at the anchor's branch. |
| **Obligation** | One expected report: owning office + branch + period or source event + due date. Created by a schedule or trigger. Not tied to one person. |
| **Submission** | The answers, references to the records its data blocks included, and the values those blocks computed, filed by a member for an obligation or ad hoc from the catalog. |
| **Emergency Replacement (ER)** | One officer per office per branch, appointed by the primary officer, with the primary's full view and permissions for as long as they are warranted (section 9). |
| **Responsible staff** | Gathering staff marked responsible for a gathering activity or a scheduled activity. They share the to-do for that activity's reports (section 12). |
| **Sponsoring branch** | The branch that runs an activity at a gathering, when it isn't the host. Reports for that activity belong to the sponsor's office. |

## 4. Data model (Reports module, core migration stream, prefix `reports_`)

```
reports_forms           id, name, slug, description, category, department_id (owner, for edit rights),
                        current_version_id, source_template_id, source_template_version, retired_at,
                        catalog_enabled (ad hoc filing allowed), filing_rules (jsonb),
                        anchor (office|gathering|branch), route_to (jsonb),
                        extra_recipients (jsonb), steward_can_view, confirmation_message,
                        retention (jsonb: whole-report period, per-section periods), active
reports_form_versions   id, form_id, version, schema (jsonb), change_summary, published_at, published_by
reports_schedules       id, form_id, office_id, cadence, period_anchor_month,
                        due_offset_days, todo_lead_days, reminder_days (jsonb),
                        allow_deputies, stand_in_policy (no_one|upline_only|other_officer|
                        authorized_for_activity|any_member), stand_in_config (jsonb),
                        vacancy_grace_months, upline_notice (immediate|digest|none),
                        extra_recipients (jsonb), starts_on, ends_on, active
reports_schedule_exemptions
                        id, schedule_id, branch_id, reason, until (null = until removed), created_by
reports_triggers        id, form_id, trigger_type (gathering_with_activity; submission_answer later),
                        granularity (gathering|gathering_activity|scheduled_activity),
                        config (jsonb: activity_ids, activity_types, exclude_gathering_type_ids,
                        office_map activity -> offices, default_office_ids),
                        due_offset_days, active
reports_obligations     id, form_id, schedule_id | trigger_id,
                        source_type, source_id (a gathering, gathering activity, scheduled activity,
                        or parent submission),
                        gathering_id, anchor_branch_id (triggered: the gathering, and the branch
                        that ran the activity),
                        office_id, branch_id (the office the report belongs to),
                        warrant_period_id (per-warrant-period cadence only),
                        period_start, period_end, opens_at, due_at,
                        status (upcoming|open|submitted|excused|cancelled|report_removed),
                        submission_id, excused_by, excused_reason
reports_submissions     id, form_id, form_version_id,
                        obligation_id (null for unprompted ad hoc),
                        parent_submission_id (e.g. injury report linked to its activity report),
                        gathering_id (when anchored to a gathering),
                        office_id, branch_id (owning office, resolved at filing time),
                        officer_id (filer's assignment, nullable),
                        submitted_by_member_id, submitted_capacity
                        (officer|emergency_replacement|deputy|past_holder|stand_in|upline|
                        responsible_staff|authorized|member),
                        status (draft|submitted|returned),
                        answers (jsonb), period_start, period_end, submitted_at,
                        reviewed_by_member_id, reviewed_at
reports_submission_references
                        id, submission_id, field_key (data block or record picker),
                        entity_type (stored identifier, e.g. Gatherings, Activities.Authorizations,
                        Officers.Officers, Members), entity_id, position
reports_submission_values
                        id, submission_id, field_key, entity_type, entity_id (null for block totals),
                        position (the row the value belongs to; one record can fill several rows),
                        name (e.g. waiver_status, count, count_by:waiver_status), value (jsonb)
reports_submission_recipients
                        id, submission_id, event (submitted|returned|shared),
                        reason (owning|upline|extra|conditional|submitter|added),
                        office_id, branch_id, member_id, fixed_address (only for fixed mailboxes),
                        emailed (false for an office that had no address)
reports_submission_shares
                        id, submission_id, member_id, added_by, created (members told about the report)
reports_submission_revisions
                        id, submission_id, revision, action (submitted|returned|reopened|resubmitted|corrected),
                        answers (jsonb), comment, actor_member_id, created
reports_view_log        id, submission_id, member_id, viewed_at, showed_sensitive
reports_submission_removals
                        id, submission_id, section_key (null = whole report), removed_at,
                        reason (retention|manual), actor_member_id (null for the retention job)
```

All tables also carry the standard created, modified, created_by and modified_by columns.

- **Names:** table classes are `Reports.Forms`, `Reports.Obligations`, `Reports.Submissions` and so on. Stored identifiers follow the same pattern (`Reports.Obligations`).
- **jsonb:** the `schema` and `answers` columns use jsonb. Answers are keyed by stable field keys, not labels.
- **References for records:** submissions store foreign keys and types for KMP records, never copies. Data block rows and record-picker answers go in `reports_submission_references`, and recipients go in `reports_submission_recipients`. That keeps reports joinable with everything else ("every report that included this gathering", "every report this member appears in").
- **Saved computed values:** anything a block *computes* (a waiver status, a vacancy, "missing", a count, a membership or warrant date) is saved in `reports_submission_values` as it was at submission. The report shows what the filer attested to, and can show the current value beside it (section 7).
- **Uniqueness:** one obligation exists per (schedule, branch, period) or per (trigger, source). Unique indexes make generation idempotent.
- **Late is derived:** an obligation is *overdue* when it is open past `due_at`, and a submission is *late* when `submitted_at` is after `due_at`. Neither is a stored status, so "missing" and "filed late" stay distinct.
- **Owning office:** scheduled obligations belong to the schedule's office at each branch. Catalog and triggered reports get theirs from `route_to` or the trigger (section 12).
- **Drafts:** saved server-side so an officer can come back to a long report.
- **Returned and history:** an upline can return a report with a comment, which reopens its obligation. The officer resubmits the same submission. Someone who files the report can also take it back to change it, by reopening its to-do (decision 31): it then reads as returned, without a comment or an email. Each submit, return, reopening and correction writes a row to `reports_submission_revisions`, because KMP has no general tenant audit log.
- **Reviewed:** an upline can mark a submission reviewed. It is a simple acknowledgement, not an approval step.
- **View log:** reads that show sensitive answers are recorded in `reports_view_log`.
- **Retention:** each form carries a retention policy for the whole report and for individual sections. What has been removed, and when, is recorded in `reports_submission_removals` (section 11).
- **Training:** form, version, schedule, exemption and trigger tables are configuration, so they are added to `TrainingConfigCatalog`. `published_by` is nullable because training copies configuration without its members.
- **Platform database:** `report_form_templates` (id, slug, name, description, category, department, document jsonb, version, change_summary, status, published_by, published_at) and `report_form_template_submissions` (the submitting kingdom and member, the form's document, a note, and the review outcome) live in the platform database through `config/PlatformMigrations`. They hold the shared library (section 6). A template's `document` is the same shared form document an export produces, so its schema and suggested settings travel together.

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

- **Input types:** text, textarea, email, number, date, select, multi-select checklist, yes/no, radio, table (repeating rows), and display text/heading. A table column can be a scalar type or a member picker, for lists such as injured participants, assisting marshals or deputies. These cover everything in the exports.
- **Record pickers:** `member`, `branch`, `office`, `gathering` and `activity` fields search KMP records and store the record's id, never its name. They replace free-text and dropdown copies of KMP lists, which is how today's forms drift: Application for Office asks for the group twice (free text and a dropdown that is missing Myrgenfeld and Marata), and takes the position as free text plus a "Reporting Chain" dropdown. A picker can be limited, for example to offices of a chosen department or to branches of a type. Picked records feed routing (section 12) and data blocks.
- **Attestation:** a required checkbox with a statement set in the designer ("I confirm this report is accurate"). It replaces typed-name signature and date fields: the submission already records who submitted and when.
- **Data block type:** `data_block` places configured system data at that position in the form (section 7).
- **Conditional logic:** `show_if` takes one condition, or an `all` or `any` group of conditions. Each condition tests another field in the same version with equals, in, includes (for checklists) or not-empty. Hidden fields are neither validated nor stored. The exports need this: 35 of their show/hide rules combine conditions with AND or OR. FormCraft's email rules move into recipients (section 10), and its "set a value" rules are replaced by record pickers.
- **Sensitive flag:** a field can be marked `sensitive`, for example injury details or medical follow-up. Sensitive answers are shown only to viewers who hold an additional permission (section 11).
- **Validation:** the PHP service validates every answer server-side against the version schema. A Stimulus controller handles show/hide and table rows client-side, with accessible add and remove row buttons, live announcements and labelled controls (WCAG 2.2 AA).
- **Versioning:** publishing freezes a version. Editing a published form creates a new draft version, and open obligations pick up the new version only if they have no draft yet.

## 6. Form designer and per-kingdom configuration

Each kingdom has its own database, so its forms, versions, schedules, triggers, filing rules and recipients are its own data. Two kingdoms can run completely different reports, due on different calendars, with different rules about who files them. The designer is where a kingdom keeps all of that up to date without code.

### Who can design

- A new `Manage Report Forms` permission controls the designer.
- Each form has an owning department. With a Global grant, a member can edit every form. Otherwise they can edit only forms owned by a department where they hold a current office at the kingdom's top branch. For example, the Kingdom Earl Marshal edits martial forms and the Kingdom Chatelaine edits chatelaine forms.
- Each published version records who published it and a change summary. Draft saves record who last changed them. Saving, publishing, discarding a draft and deleting an unpublished form require the version the designer saw or last saved. If that version is missing or another designer saves first, the action stops for review.

### Designer tabs for one form

| Tab | What the designer does there |
| --- | --- |
| **Fields** | Add, edit and reorder sections and fields. A properties panel sets the label, help text, required, options, limits, table columns and the `sensitive` flag. Field keys are generated from the label. They can be edited until the first publish and are then locked, because answers are stored by key. |
| **Logic** | Build show/hide rules by picking a field, a condition and a value, and combine several with "all of" or "any of". Each rule is listed in plain words ("Show *Readiness checklist* when *Demo coming up* is Yes"). Rules that point at removed fields, or that loop, are flagged. |
| **Data blocks** | Place and configure system data blocks (section 7), with a live sample of what each block returns. |
| **Preview** | Fill in the form as a chosen office, branch and period with real data blocks. It shows both the filing view and the submitted-report view, including a phone-width preview. Previews never save or send mail. |
| **When it's due** | Schedules (office, cadence, anchor month, due offset, to-do lead time, reminders, deputies, stand-in policy) and triggers (including granularity). A calendar preview shows the next obligations, for example "next four Local Chatelaine reports for the Barony of X". |
| **Who files and who receives** | Filing rules, anchor, `route_to`, extra recipients and conditional recipients. A routing tester takes a branch and sample answers and shows the owning office and the full recipient list as they resolve today. |
| **Confirmation** | The message shown after submitting and included in the filer's email, for example "email any supporting documents to the Office Application Coordinator". It replaces FormCraft's per-form autoresponder text. |
| **Retention** | How long submitted reports of this form are kept, with a shorter period for chosen sections, for example "keep the report 7 years, remove the Medical details section after 2". Shows how many existing reports a change would affect before it is saved. |
| **Versions** | Draft and published versions, a change summary on publish, a field-by-field comparison between versions, how many open reports will move to the new version, and retiring a form. Retiring stops new obligations but keeps its history. |

### Checks on publish

The server refuses to publish with an error summary that links to each problem. It checks for:

- unique keys and non-empty options
- logic that points at existing fields
- data block settings that are valid for the modules the kingdom has turned on
- `route_to` offices that exist
- schedules on offices whose branch types make sense for the cadence

### Sharing forms between kingdoms

- **Export:** a form version exports as JSON, with its schema, data block settings and, optionally, its catalog (filing, routing and recipient), schedule and trigger settings. Fixed email addresses are left out: each keeps its label with a null address, so the importing kingdom is told to add its own. Offices, departments, activities, activity groups, gathering types, gathering activities, award domains and other report forms are exported **by name**, because database ids only mean something inside one kingdom. The file has the shape of a starter form file plus a `format` marker.
- **Import:** importing matches those names to the kingdom's own records. A mapping step lists every name with the record found for it; the designer picks a record for anything that isn't found, or leaves it out. Imported forms land as drafts, and imported schedules and triggers arrive switched off.
- **Template library:** platform admins publish forms to `report_form_templates`, and designers see a **Start from a template** list. Starting from one goes through the same mapping step. A copied form remembers its template and version (`reports_forms.source_template_id`, `source_template_version`), so the designer can show "the template has a newer version". A kingdom's form never changes automatically. A withdrawn template disappears from the list without touching forms started from it.
- **Seeding the library:** Ansteorra's converted forms are the first templates: **Publish the starter forms** on the platform admin Report templates page publishes every starter form the library doesn't have yet, by slug. `load_starter_forms` still creates them as drafts in one kingdom ([`officer-reports-starter-forms.md`](officer-reports-starter-forms.md)).
- **Curation:** only platform admins publish templates. A kingdom's designer can submit a published form with **Share with other kingdoms**, and a platform admin reviews it and publishes it as a new template, as a new version of an existing one, or declines it.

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
| `waivers.gathering_compliance` | Gatherings in scope with each required waiver type, whether it has been uploaded, and an overall status. KMP tracks waiver types per gathering, not individual signatures. | "Waivers signed?" columns; seneschal waiver checks |
| `activities.authorizations` | Current authorizations for chosen activities, with counts by activity. Scope goes through each member's branch, because an authorization has no branch of its own. | Martial counts of authorized fighters and marshals; "Number of Authorized Marshals" |
| `activities.authorizations_approved` | Authorizations approved in the period, by the filer or within scope. Approvers come from the authorization workflow's approval responses. | MIS-Q "Marshals I authorized" |
| `officers.roster` | Officers in scope, optionally limited to offices or departments and including deputies, with warrant status and term end | SEN-M deputy block, CHA-R roster, ARM and RAP deputy marshals |
| `officers.vacancies` | Offices in scope with no current officer | Regional and seneschal reports |
| `reports.child_submissions` | Reports of chosen forms filed by branches in scope during the period. Shows a submitted, late, missing or excused grid, and optionally chosen answers as columns. | A-REG per-group health, CHA-R "Groups Reporting", regional rollups |
| `reports.previous_submission` | Chosen answers from this office's last report on this form | Showing last month's "plans for next month" beside this month's "how did it go" |
| `awards.bestowals` | Awards actually given (lifecycle status `given`) at gatherings in scope during the period, or at the report's own gathering, optionally limited to award domains | A-SPC "A&S awards given" |

### Rules for every block

- **References for records:** on submit, KMP saves which rows each block included as references (entity type and id) in `reports_submission_references`. Names and other plain details of those records are read live, so a renamed gathering shows its new name.
- **Computed values are saved:** anything the block worked out is saved in `reports_submission_values` as it was at submission. That covers statuses (waiver status, warrant status, "missing"), dates that have no history (membership expiry, term end), vacancies, and every summary count. Without this, a report an officer attested to would change later, for example when a missing waiver is uploaded.
- **What a reader sees:** the report shows the saved values, labelled "as filed". Where the current value differs, it can be shown beside it ("missing when filed, uploaded since"). A record removed later shows as "record removed"; soft deletes keep most of them.
- **Size:** references and values are small, so there is no row cap. Large blocks are paginated when viewed.
- **Privacy:** blocks follow the personal-data rules in section 11. They never show a member's legal name or contact details to a viewer who couldn't see them on the member's own record.
- **Module turned off:** a block whose module is off for the kingdom (`ModuleAvailability`) shows "not available in this kingdom". The designer warns about it on publish.
- **Wrong data:** blocks are read-only to the filer. Each row links to its source record (profile, gathering, officer record, waiver) so it can be fixed there, and every form has a free-text "corrections" note.
- **Before submitting:** blocks are recalculated each time the form opens, so fixes made at the source show up straight away.

## 8. Scheduling and obligations

A schedule binds one form to one office. It applies at the branches where that office is expected (see below).

| Cadence | Period | Notes |
| --- | --- | --- |
| Monthly | Calendar month | |
| Quarterly | 3 months from `period_anchor_month` | SMO quarters start in December (anchor 12). Chatelaine quarters start in January. |
| Half-yearly | 6 months from the anchor | SEN-E uses January–June and July–December. |
| Per warrant period | The kingdom's warrant periods | Closest existing concept to "end of reign"; KMP has no reign model. |
| Annual | 12 months from the anchor | |

**Dates and time zones**

- Periods, `opens_at`, `due_at` and "overdue" are worked out in the kingdom's time zone (`TimezoneHelper::getAppTimezone()`) and stored in UTC. A report due on the 10th is due at the end of the 10th, kingdom time.
- `due_offset_days` sets the due date relative to the period end, for example 10 days after the month ends.
- `todo_lead_days` sets `opens_at = due_at - todo_lead_days`. This is the "show in to-dos N days before due" requirement, set per schedule.
- `reminder_days` lists extra reminders, for example `[3, 0, -7]` days relative to the due date.
- **Warrant periods** are free-form date ranges that an admin enters, with no guarantee one exists for the future. A per-warrant-period obligation stores its `warrant_period_id`. When no period covers the date, none is created, and the designer's calendar preview warns about it.

**The generator**

- The `reports_generate` command runs hourly. It creates each schedule's obligations once their period opens (a run that was missed is caught up for up to 35 days; a new schedule also gets the period already open, unless it fell due more than 35 days ago), gives open obligations their to-do, sends the open, reminder and overdue notices, and builds digests. It is idempotent, so running it more often changes nothing.
- Open notices go only for reports that opened in the last 7 days. When several reminder days passed while the job was down, only the latest reminder is sent, and one more than a day old is only marked sent.
- It is added to the platform schedule allowlist and seeded as one `platform_schedules` row. That row runs for every active kingdom on a UTC clock, which is why the command runs hourly and applies each kingdom's time zone itself.
- Each worker rechecks the open obligation and sent notices under a row lock. For daily digests it claims the office, branch and local date before queuing mail. The queue jobs and their notice markers or digest claim commit together. If queuing fails, the next run can retry while the notice is still eligible.
- When the module is off the command still applies retention, then exits. The dispatcher builds commands without dependency injection, so the command constructs its own services.

**Where a scheduled report is expected**

An office's `applicable_branch_types` only say where the office *may* exist, so they can't decide where reports are due. A branch gets an obligation when any of these is true:

1. the office has a current officer or ER there;
2. the office is vacant, the schedule's stand-in policy is not `no_one`, and either the office is a required office (`required_office`) or it was held there within the schedule's `vacancy_grace_months` (default 12).

An upline or admin can also exempt a branch from a schedule, with a reason and an optional end date (`reports_schedule_exemptions`), for example a group in abeyance. With `no_one`, a branch without the office can't run the activity itself. Another group sponsors it (section 12), and the sponsor's office reports it.

**Other rules**

- **Mid-period changes:** the obligation belongs to the office, so whoever holds it when it opens gets the to-do. Someone who held the office during the period can still file that period's report (section 9).
- **Excusing:** an upline or admin can excuse a single obligation with a reason, from the compliance view. Excusing cancels the to-do; undoing it brings the report and its to-do back, unless the report filed for it was removed while returned (section 11).
- **Schedule edits:** changing a schedule affects obligations that have not opened yet. Open and submitted ones keep their dates.

## 9. Who can submit

A `ReportEligibilityService` answers two questions:

- "Who can file this obligation?" — covered below for scheduled reports, and in section 12 for triggered ones.
- "Which catalog forms can this member file, and for which anchors?" — covered by the filing rules in section 12.

The capacity a member files in is recorded on the submission.

For a scheduled obligation:

1. **Officer and ER:** the current officer of the office at that branch, and the office's current Emergency Replacement.
2. **Past holders:** anyone who was the officer or ER of that office at that branch during the report's period. They can file that period's report while it is still open, but get no to-do.
3. **Deputies:** other current deputies of this office at this branch, when the schedule allows deputies.
4. **Stand-ins:** set by the schedule's `stand_in_policy`, which the designer chooses per schedule:

| Policy | Who else can file |
| --- | --- |
| `no_one` | Nobody. Only the officer, ER, past holders and allowed deputies. |
| `upline_only` | Officers in the reporting chain above the office |
| `other_officer` | Any current warranted officer in the branch (optionally limited to departments), plus uplines |
| `authorized_for_activity` | Members of the branch with a current authorization in listed activities (for example Rapier Marshal), plus uplines |
| `any_member` | Any signed-in member of the branch, plus uplines |

Stand-in and upline submissions are flagged in the UI and in the notification email ("submitted on behalf of the Rapier Marshal of the Barony of X by ..."). Uplines can always excuse or return a report, whatever the policy.

### Emergency Replacement (Officers module, in this branch)

ER is built in the Officers module before report to-dos and eligibility depend on it (phase 2).

**Model**

- An office gets an `allows_emergency_replacement` setting, off for every office until a kingdom turns it on. Only an office with one officer per branch can allow an ER. An ER is an assignment **to the primary office itself**, flagged `is_emergency_replacement` on `officers_officers`. The flag is set only by the hire workflow, never by mass assignment.
- Most parity follows from being in the same office, because the supervision checks work per officer row: the ER gets the office's granted role, its reporting fields, and the same `officesMemberCanWork` reach. It is not automatic everywhere; the exceptions are listed below.
- At most one current ER per office per branch. Full view and permissions for as long as the ER is warranted. Report to-dos go to both the officer and the ER.
- As with any hire today, the role is granted at appointment, and permissions that require a warrant wait for the warrant.

**Appointing an ER runs the normal hire workflow**

- **One workflow:** Appoint Emergency Replacement dispatches the stored `officer-hire` workflow with `isEmergencyReplacement: true` on the trigger. The workflow's conflict check, conflict release and officer creation read the flag from the trigger, so every kingdom's stored definition, edited or not, keeps working with no definition migration.
- **Conflicts:** an ER hire conflicts only with the office's ER rows, so it replaces the current ER and never touches the primary. A primary hire conflicts with every row, so it also ends the ER. Conflicts are resolved like any hire: a current holder's term is cut to end just before the new start, and an upcoming holder the new term covers is released as Replaced.
- **Who can appoint:** `canAppointEmergencyReplacement` allows the current primary of that office at that branch, with a current warrant when the office requires one, and anyone who can already hire into the office there. The primary can also release their ER.
- **Refusals:** the office must allow an ER, and the office's current or upcoming primary can't also be its ER.

**Lifecycle**

- **Warrant:** the ER gets their own warrant at appointment, so it is already active when they need to step in. The warrant approval is the only approval needed.
- **When the primary leaves:** the ER continues alone, still with full parity, and is the office's only officer for to-dos, reports and supervision. The new primary can appoint an ER again, including the same person.
- **Promoting the ER:** an ER row's **Promote** action, for anyone who can hire into the office, runs the normal primary hire of the ER's member. That hire ends both the old primary's term and the ER assignment.

**Places that read "who holds this office"**

Each of these is reviewed, changed where needed and tested:

| Place | Behaviour with an ER |
| --- | --- |
| Required-officers display on branches | The ER is badged; an office held only by an ER says it has no primary and is covered by the ER |
| Officer grids, CSV export, warrant rosters and renewals, warrant history, the department roster, warrants by status | Show "Rapier Marshal (ER)" |
| Roster API and branch officers API | Expose `is_emergency_replacement` |
| `findEffectiveReportsTo` and "reports to" contact lists | Return both, with the ER labelled |
| `only_one_per_branch` conflict release | An ER hire counts only ER rows; a primary hire counts both |
| Hire, release and date-change emails to an ER | Name the office as "Rapier Marshal (Emergency Replacement)" |
| Awards to-do and approval resolvers; the member security graph | Include the ER. This is the intended parity. |
| The member-import grant tied to an office | Includes the ER (parity). The warrant check it lacks today is not added yet. |

Appointments and releases are recorded like other officer changes.

## 10. To-dos and notifications

**To-dos:** use the core ActionItems service rather than a new list.

- **Scheduled to-dos use the existing office lookup.** My To-Dos first filters on a stored lookup, and a plain dynamic assignee matches nobody. Each obligation is materialized with `assignee_config {kind: 'office', source_id: <office>}` and the obligation's branch. Whoever holds that office at that branch sees it, which covers the officer and the ER and stays fast with hundreds of open items.
- **Who gets one:** scheduled to-dos go only to the officer and the ER. Deputies, past holders and stand-ins see the obligation on a "Reports I can file" page but get no to-do. A vacant office without an ER has no one to give the to-do to, so the obligation shows in the uplines' compliance view instead.
- **Shared to-dos for triggered reports:** everyone responsible shares one to-do (section 12). They are matched through an action-item delegation provider whose candidate check is a cheap lookup on the responsible-staff table, because it runs for every member's badge count. Staff entries with no linked member can't get a to-do. If nobody responsible has an account, the to-do goes to the owning office.
- **Completing:** filing the report is the only way to complete the to-do. **Complete** on the To-Dos page, and **Mark complete** on the phone page, open the report form for a member who can file it; there is no "mark complete" pop-up for a report. A completion provider refuses completion without a submitted report, for admins too. Submitting completes the item on behalf of whoever filed (deputies and stand-ins aren't assignees), and excusing cancels it. A returned report reopens it.
- **Reopening:** the to-do is never open while its report counts as filed. **Reopen** on the completed to-do of a filed report takes the report back for changes, for a member who can file it; the pop-up says so before they confirm. The to-do of an excused report, or of one that can't be filed again, can't be reopened by hand (decision 31).
- **Core changes this needs:** the To-Dos page only knows how to title and link award bestowals. It gains a small per-type descriptor, so a report to-do shows "Local Chatelaine Report, March — Barony of X" with a link. Report to-dos are non-gating.

**Office notifications** go to the office's address:

- The address is the assignment's `email_address`. Failing that, it is built from the office's `default_contact_address`, which is only the part before the @, plus the branch or department domain, the way the branch officers list builds it today. Failing that, the officer's own email is used.
- **One chain resolver:** upline recipients come from a single shared "reporting chain" service. Today that logic exists as two private copies used at hire time, and it only works from an existing officer row. The shared service also works for a vacant or catalog-owned office.

| Event | Sent to |
| --- | --- |
| Obligation opens | Office address |
| Each reminder day | Office address |
| Overdue | Office address, with a copy to the direct upline office's address |
| Submitted | Submitter, the owning office address, the direct upline office, the schedule's or form's extra recipients, and the members the report's people chose to tell, straight away. Higher uplines follow the `upline_notice` setting. |
| Returned | Submitter and office address. The email says who returned it and links to the report; what the reviewer wrote is read there, not in the email. |

- **A vacant office above:** the direct upline is the nearest office above that has an address to write to. A vacant office with no address of its own is passed over for the next one up, for the submitted email and the overdue copy alike, so a report never goes unheard above its own office. Offices above that one get the digest.
- **Telling other members:** the filer can list members to tell on the filing page, and after the report is submitted the filer, anyone who can file it, the owning office and the officers above can tell one more or take one off, on the report page. Each gets the submitted email and can read the report (section 11). At most 20 members per report.
- **Upline volume:** a kingdom officer sits above every local office, so an email for each report would mean dozens a month. Uplines above the direct one get a **daily digest** by default ("7 new reports, 3 overdue", with links). A schedule can set `upline_notice` to `immediate`, `digest` or `none`. Every upline can always read the reports in KMP (section 11).
- **Extra recipients:** this replaces FormCraft's per-branch rules. Each entry is one of:
  - an office plus a branch resolution, which reproduces "Baron and Baroness of the branch or of the parent barony" and "Prince and Princess when the branch is in Vindheim":
    - `same_branch`
    - `nearest_filled_ancestor`
    - `ancestor_of_type` (nearest branch above of a chosen type, such as Principality; skipped when there is none)
    - `kingdom`
  - a fixed address, such as a waivers mailbox;
  - a conditional entry. Conditions can test an answer ("when `injuries` = yes, notify the Crown offices"), the owning office's branch type ("when the owning office is regional or kingdom level, notify the Crown"), or whether the branch is under a given branch ("when in Vindheim").
- **Show recipients before submitting:** the form lists who will receive it, resolved live from the current answers with the same logic as the designer's routing tester. Fixed addresses show their office name. This keeps FormCraft's "this will be sent to" lines without hand-maintained text.
- Saving or submitting a report and changing the office on a draft require a current filing token. Concurrent edits to the answers, filing context or shared recipients require review. The filing page keeps the typed answers and shows the latest saved recipients before the filer can try again.
- **Recipient record:** who was notified is saved as references (office, branch, member, or a fixed mailbox) in `reports_submission_recipients`, with whether an email went out. The report page lists them under **Who was told**.
- **Late and missing reports:**
  - overdue emails as above;
  - overdue, late and excused reports in the uplines' compliance view, and reports removed while returned as their own exception (section 11);
  - a "reports overdue" badge on the officer roster and the officer record;
  - when the officer's warrant comes up for renewal, a warning listing missed reports for the approver. Renewal is not blocked.
- **Mail delivery:**
  - All mail goes through `QueuedMailerAwareTrait`, one queued message per recipient, because the template mailer takes a single recipient.
  - New email templates (`report-open`, `report-reminder`, `report-overdue`, `report-submitted`, `report-returned`, `report-digest`) are seeded into each kingdom by migration. The generator logs and skips a missing or switched-off template.
  - Submission emails link to the report in KMP and never carry the answers. Sensitive answers are never sent by email. Reading a report always needs a KMP account that may read it: a fixed mailbox gets the notice, and whoever opens the link signs in.
  - Training kingdoms copy fixed mailboxes along with the rest of the configuration. Whether that mail is delivered depends on the training kingdom's own mail settings.

## 11. Visibility and privacy

A member can view a submission when any of these is true:

1. They submitted it. This covers a non-officer responsible for an activity, or a self-reported injury.
2. They can work with the owning office at the owning branch under the existing Officers rule, `officesMemberCanWork`. That rule already combines the holder of the office (including its ER), its deputies, and every office above it in the reporting tree. It also applies the reporting-tree permission, that permission's branch scope, and warrant validity. Reports reuse it and do not add a second definition of "upline". Successors are covered because the rule looks at who holds the office now.
3. The form allows stewards (`steward_can_view`) and they are a steward of the report's gathering. For example, activity reports might allow it and injury reports not.
4. They hold a new `Can View All Submitted Reports` permission in a branch scope that covers the submission's branch. This is for kingdom admins.
5. The report was sent to an office they hold now: every office recorded as a recipient of the submitted report, which adds the form's and schedule's extra recipients such as the Baron and Baroness. Being emailed about a report always comes with being able to open it.
6. Someone who may share the report chose to tell them (section 10).

Readers under 5 and 6 read the report while it is submitted. They never see a draft, a report that is back with the filer for changes (they read it again once it is sent back in, and are emailed then), or sensitive answers, and they can't share, return, review or file it.

The existing statistics-page permissions (renamed to "... Analytics" in section 13) grant nothing here.

**How this is built**

- The helpers behind `officesMemberCanWork` are private today. They are made reusable, and a `SubmissionPolicy` uses them.
- Grids need the same rule as a query. The scope is a set of OR clauses, one per office the viewer holds (`office_id` in that position's tree AND `branch_id` in its branch scope), plus the viewer's own submissions and any steward and permission clauses.
- Access follows current data, so hierarchy and assignment changes take effect immediately.

**Sensitive answers**

- Answers to fields marked `sensitive` are shown only to the filer and to viewers who hold `Can View Sensitive Report Fields` in scope.
- The filer's own access holds while they are the only member who has submitted the report. When someone else corrects and resubmits a returned report (a successor, an ER, a stand-in), the earlier filer's sensitive answers stay hidden from them on the filing page and the report page: the page says an answer is saved there, questions that depend on it are locked, and saving keeps what is stored.
- They are left out of grid search, sorting and filtering, CSV export, emails, and the answer columns of `reports.child_submissions`, so their values can't be inferred from result counts.
- An answer CSV omits a question key if any published version of the form marks it sensitive, even when that version has no submissions in the export.
- Each read that shows them is recorded in `reports_view_log`.

**Members' personal data**

A report never widens access to a member's personal data. `app/docs/privacy-boundaries.md` requires the per-member check (`MemberPolicy::canViewPii`) before legal names or contact details are shown, and reports keep to it:

- Data blocks, rosters and member pickers show the SCA name and report-safe fields to every viewer of the report.
- Legal name, contact details and membership number for a member appear only when the viewer passes `canViewPii` for *that member*. The filer always sees their own.

**People a report is about**

Being named in a report gives no access to it. An injured member, or the guardian of an injured minor, can't read the injury report about them unless they qualify under the rules above, for example because they filed it themselves. A submitted report belongs to the office it was submitted to.

**Data retention**

Reports, and sections of reports, have retention policies.

- **Where it is set:** on the form, in the designer's **Retention** tab. A form has one period for the whole report, and any section can have its own shorter period. Periods count from the submission date. A form with no period keeps its reports until one is set.
- **Section keys:** a section's policy follows its key, so it applies to every version of the form and to reports already filed.
- **When a section's period ends:** its answers are removed from the submission and from its revision history, along with any saved values and references that belong to that section's data blocks and pickers. The rest of the report stays, and the section shows "removed under the retention policy on <date>".
- **When the whole report's period ends:** all answers, revisions, saved values, references and view-log rows are removed. A bare record stays (form, office, branch, period, who filed and when), so compliance history still shows that a report was filed.
- **How it runs:** the hourly generator rechecks the submission date and current policy under lock before removing data. Each removal is recorded in `reports_submission_removals`.
- **Changing a policy:** shortening a period affects reports already filed, so the designer shows how many reports would lose data before the change is saved. A change to the proposed periods, current policy or counts requires a fresh confirmation when reports are affected. Changing a retention policy needs the Global `Manage Report Forms` grant.
- **Manual removal:** a holder of a new `Can Remove Report Data` permission can remove a section or a whole report early, with a reason. This is also recorded.
- **Removal is final:** a removed section is not asked again when the report is returned, and nothing posted for it is stored in the report, its revisions or its data block snapshot. A report removed whole can't be edited, returned or reviewed; its bare record stays.
- **Removed while returned:** a report that is removed whole while it is returned to its filer can never be sent again. Its obligation is noted as an exception, `report_removed`, shown as "Removed while returned" in the compliance view with its own tab and count. It is not overdue, late or filed: the to-do is cancelled, no reminders or overdue notices go out, and the roster badge and warrant warning leave it out. The report itself reads "Returned, then removed" and is no longer offered to its filer. The state is final. An excused or cancelled obligation keeps its state when its returned report is removed, and becomes `report_removed` if the excuse is undone or the gathering comes back.
- **Backups:** removed data can still exist in backups until those age out. Restoring a backup re-runs the retention job.
- **The periods themselves are not decided yet** (section 15). The mechanism ships with no default period, so nothing is removed until a kingdom sets one.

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
  - `gathering`: the filer picks a gathering. The picker lists gatherings they are staff on first, then recent gatherings, with search. The gathering's name, dates, location, host branch, steward, activities and waiver status are attached. When the report names one of the gathering's activities (an activity picker limited to that gathering, not built yet: decision 26), the anchor branch is that activity's **sponsoring branch**. Otherwise it is the host branch. That is why a visiting marshal's report goes to the group that ran the activity, not their home group.
  - `branch`: the filer picks a branch, defaulting to their home branch, for example an incident outside a gathering.
  - `office`: the filer files as an office they hold. Scheduled reports always use this anchor.
- **`route_to`:** names the owning office. It is resolved at the anchor branch, or at the nearest branch above it whose type the office applies to. A vacant office still owns the report: notifications and visibility go up its reporting chain (sections 10 and 11), and if nothing in the chain is filled, the report shows in the compliance view for holders of `Can View All Submitted Reports`. The owning office can also be chosen by an answer: a "Discipline" field maps Armored → Armored Marshal, Rapier → Rapier Marshal, Missile → Missile Marshal. This lets one injury form serve every discipline, instead of the current ARM, RAP, MIS-I and EQ-I copies.
- **Owning office from a picked office:** `route_to` can also follow an `office` picker answer, either to that office itself or to the office it reports to, at the picked or anchor branch. Application for Office uses this: the applicant picks the office and branch, and the application goes to the upline that appoints that office. That replaces its 60 "will send to" text blocks and 27 branch rules.
- **Result:** once the owning office and branch are set, routing, notifications, extra recipients (including the Crown copy for injuries) and visibility work exactly as they do for scheduled reports.

### Triggers

**`gathering_with_activity`** (Release 3)

- **When it fires:** a gathering has any of the configured gathering activities. Activities are chosen one by one or by the existing activity type (for example `Martial`). Gathering types have no "practice" flag, so the trigger lists the kingdom's types to exclude (Fencing Practice, Local Martial Practice, Missile Practice, Equestrian Practice and so on).
- **Granularity:** each trigger chooses one:
  - `gathering`: one report per gathering;
  - `gathering_activity`: one per matching activity, for example separate armored and rapier reports;
  - `scheduled_activity`: one per scheduled entry of a matching activity, for example each tournament on the schedule.
- **Timing:** each obligation opens when its gathering (or scheduled entry) ends and is due `due_offset_days` later. KMP has no "ended" state, so the generator works it out from the end date in the gathering's time zone, or the end of the start day when no end is set.
- **Routing:** the obligation is anchored to the gathering, at the activity's sponsoring branch. Its owning office comes from the trigger's activity-to-office map (rapier activities → Rapier Marshal), because it exists before anyone has answered a "discipline" question.
- **Who can file:** the responsible staff, the owning office (officer, ER and deputies) and its uplines.
- **Assignees:** staff with a linked member who are marked responsible for the unit:
  - for a scheduled activity: staff responsible for that entry, falling back to staff responsible for its activity;
  - for a gathering activity: staff responsible for that activity or any of its scheduled entries;
  - for a gathering: staff responsible for any matching activity.

  All of them share the to-do. With none, it goes to the owning office's officer and ER.
- **Keeping in sync:** the gathering tables reconcile a gathering's obligations after every change, and the hourly generator does the same as a backstop (decision 26):
  - a cancelled or deleted gathering cancels its unfiled obligations, which leave compliance, and un-cancelling it brings them back;
  - removing a triggering activity or scheduled entry before it ends removes the obligation; after it ended, the report is still due;
  - changing who is responsible reassigns the to-do, because responsibility is looked up each time;
  - changing the sponsor, or the trigger's offices, re-routes obligations not yet filed, with their to-do and any draft;
  - moving the gathering moves obligations that have not opened yet.

### Gathering changes this needs (core)

- **Responsible for:** gathering staff gain an optional "responsible for" list, in a new table (`gathering_responsibilities`) linking a staff entry to gathering activities (`gatherings_gathering_activities`) and scheduled activities (`gathering_scheduled_activities`). One staff member can be responsible for several, and several staff can share one. The free-text `role` stays as a display title.
- **Sponsoring branch:** each activity attached to a gathering can name a `sponsoring_branch_id` (null means the host). Reports for that activity route to the sponsor's office.
- **Who can set them:** "responsible for" is edited from the Staff tab by people who can edit the gathering or are its stewards. People who can only assign activities can't see Staff today, and that stays so. Naming a sponsoring branch also needs authority in that branch under the existing activity assignment rules, so a group can't be made a sponsor without its agreement.
- **Gathering screens:** staff and activity screens get accessible pickers for both.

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

Turning an accepted application into an Officers hire is a later follow-up (section 14).

### Injured person versus filer

The person filing an injury report may not be the injured person. The injured-person field is a member picker that attaches their identity, with free-text name fields for non-members. Those fields are `sensitive`.

### Mapping today's martial forms

| Today | Becomes |
| --- | --- |
| ARM, RAP monthly | A scheduled form on each marshal office |
| ARM, RAP, MIS-E, EQ-E event | A shared "Martial activity report": triggered per gathering activity (or per scheduled activity) for martial activities, also available in the catalog, anchored to the gathering at the sponsoring branch, with the owning office chosen by discipline |
| ARM, RAP, MIS-I, EQ-I injury | A shared "Injury or incident report": ad hoc, `any_member`, anchored to a gathering or branch, with the owning office chosen by discipline. Later it can also be created by `submission_answer`. |
| MIS-Q quarterly | A scheduled form on the missile marshal office |

## 13. Placement and branch strategy

This work builds on `claude/plugin-integration`, which ends the plugin architecture for the four domains (see `app/docs/module-integration.md`).

**Branches and merging**

- `feature/officer-reports` stays a long-lived branch. It merges to `dev` once, when Release 1 (section 14) is complete, and that merge also lands the module change. Later releases are ordinary work on `dev`.
- Until then, both branches take merges from Ansteorra's `dev` regularly, so the gap never grows large. Module-integration fixes go on `claude/plugin-integration` and are merged forward.
- After the merge, Reports stays off for every kingdom until it is switched on per kingdom, starting with training and a pilot.

**Reports takes over the "Reports" name; today's report pages become Analytics**

Core already serves `/reports` from a `ReportsController` (role assignments, permissions warrant roster), and Activities, Officers and Awards each have their own. They are read-only statistics pages and are little used. They are renamed so this module can own the name.

- **Controllers and URLs:** the four `ReportsController` classes become `AnalyticsController`, at `/analytics/...`, `/activities/analytics/...`, `/officers/analytics/...` and `/awards/analytics/...`. Old URLs redirect.
- **Navigation:** the "Reports" menu group becomes "Analytics", and the `KMP.HeaderLink.Reports.url` setting is updated the same way.
- **Policies:** the `ReportsControllerPolicy` classes become `AnalyticsControllerPolicy`. Policy class names are stored in each kingdom's `permission_policies` rows, so a migration renames them there. This is a deliberate, migrated exception to the "stored identifiers are frozen" rule.
- **Permissions:** `Can View Core Reports`, `Can View Activity Reports` and `Can View Officer Reports` are renamed to "... Analytics" by migration, with their seeds and code references. They keep granting exactly what they grant today.
- **Order:** this rename is the first step of phase 1, before any Reports identifier is stored.

**Reports is a module, not a plugin**

- **Location and naming:** `app/plugins/Reports`, namespace `Reports`, routes under `/reports`, tables prefixed `reports_`. The plugin container is only a folder and routing boundary.
- **Stored identifiers:** `entity_type` values such as `Reports.Obligations`, data source keys, email template slugs, workflow keys and public URLs are fixed from phase 1 and never renamed.
- **Dependencies:** it depends directly on Officers, Activities, Waivers, Awards and core gatherings through constructor injection, ORM associations and method calls. No registry, event or `class_exists` guard is added to avoid naming a module.
- **Off by default:** today a module with no explicit choice and no `Plugin.<Module>.Active` setting counts as **on**. `ModuleAvailability` gets a default-off list containing `Reports`, covered by `ModuleAvailabilityTest`, so adding the module turns it on nowhere. Platform admins then switch it on per kingdom from the tenant Config page.
- **Migrations:** new tables go in `app/config/Migrations`, after `TenantMigrationPlan::CORE_CUTOFF`. There is no module migration stream.
- **Host pages:** gathering, branch and member pages show their Reports tab through `ModuleTabs`, passing the record they already loaded. Office pages have no module-tab host today, so one is added only if a screen needs it.
- **Navigation:** one navigation provider for the domain, like the other modules (session-cached).
- **Cross-module queries:** associations such as `Gatherings hasMany Reports.Submissions` or `Offices hasMany Reports.Schedules` are added when a screen needs them. Examples are an "activity report missing" column on the gatherings grid, and a compliance view joining office, department, branch and warrant.
- **Kept handler maps:** to-dos register `Reports.Obligations` handlers in the ActionItems handler maps. Those maps are keyed by stored `entity_type`, so module integration keeps them.
- **Workflow engine (later):** expose "Report submitted" as a workflow trigger and "Expect a report" as a workflow action. Admins could then define new triggers without code.
- **Conventions:** grids use `DataverseGridTrait` and `BaseGridColumns`. The module gets its own `AGENTS.md`, indexed in `app/plugins/AGENTS.md`.

**Files a new module touches:** `config/plugins.php`, the autoload map in `composer.json`, `phpstan.neon`, `phpdoc.dist.xml`, `ModuleAvailability`, `ModuleTabs`, `TrainingConfigCatalog`, the platform schedule allowlist plus a platform migration, `ActionItemsController`, and both AGENTS guides. `module-integration.md` gains a short "adding a module" section, since it doesn't cover that yet.

**Moving off FormCraft**

- Each form moves on its own. When a kingdom publishes the KMP version of a form, the FormCraft form is replaced by a link to it from the start of the next period.
- History is not imported. Old FormCraft submissions stay in mailboxes.
- Officers are told through the first to-do and the "report opens" email, and the training kingdom carries the same forms for practice.
- Ansteorra's plan, with each form's schedule, sign-off and the order of the moves, is [`officer-reports-cutover.md`](officer-reports-cutover.md).

## 14. Releases and phases

The branch merges to `dev` at the end of Release 1. Releases 2 to 4 follow as normal work on `dev`.

### Release 1: scheduled reports (first merge)

| Phase | Delivers | Exit check |
| --- | --- | --- |
| 1. Foundations | Analytics rename with redirects and the policy and permission migrations; module skeleton, off by default; forms and versions; schema validator; form renderer with logic groups, tables with member pickers, record pickers and attestation; the `sensitive` flag; designer **Fields**, **Logic**, **Preview** and **Versions** tabs; `Manage Report Forms` permission with department ownership | Old report URLs redirect and existing grants still work; `ModuleAvailabilityTest` proves default-off; PHPUnit for the validator and publish checks; Jest for the renderer and designer; keyboard-only designer walkthrough |
| 2. Emergency Replacement | Officers: `allows_emergency_replacement`, `is_emergency_replacement`, the Appoint ER action and policy, the ER flag on the hire trigger (no definition migration), lifecycle, Promote ER to primary, and every "who holds this office" place in section 9 | Parity tests across permissions, supervision and reporting tree; appointing an ER doesn't release the primary; hiring a new primary releases the ER; edited hire workflows keep working |
| 3. Filing and viewing | Data blocks with core, Officers, Activities and Waivers sources; references plus saved computed values; eligibility (officer, ER, past holders, deputies, stand-in policies, uplines); visibility policy and query scope; personal-data and sensitive-answer rules; view log; submit, draft, view, return, mark reviewed, revisions; designer **Data blocks** tab | One real form (Local Chatelaine) end to end; policy tests over a three-level tree and two kingdoms; `canViewPii` respected in blocks; sensitive answers absent from search and export |
| 4. Schedules | Hourly generator with kingdom time zones; expected-branch rule and exemptions; to-dos through the office lookup with the To-Dos page descriptor; notifications with the shared chain resolver and upline digest; designer **When it's due** tab with calendar preview | Command tests over month, quarter, anchor, time-zone and warrant-period edge cases; to-do appears for officer and ER and completes on submit; mail templates |
| 5. Oversight | Submissions grid; compliance view (overdue, late, excused by branch and office); roster overdue badge; warrant-renewal warning; CSV export; `reports.child_submissions` and `reports.previous_submission` sources; retention policies per form and per section, with the designer **Retention** tab, the removal job and manual removal | Regional rollup test; compliance counts match obligations; retention tests (section removed, whole report removed, revisions and saved values cleared, bare record kept) |
| 6. Pilot and merge | Ansteorra's scheduled forms built in the designer (Chatelaine, Seneschal, A&S, SMO, Herald, martial monthly and quarterly); training kingdom; published docs; FormCraft cutover plan for those forms | Full `verify.sh`; department sign-off; merge to `dev` |

### Release 2: ad hoc catalog

| Phase | Delivers | Exit check |
| --- | --- | --- |
| 7. Catalog | Filing rules; File a report page; gathering and branch anchors; `route_to` with fallback, answer-based and picked-office routing; conditional recipients; recipient preview for filers; designer **Confirmation** and **Who files and who receives** tabs with the routing tester; Awards source; Injury or incident report and Application for Office | Self-reported injury → Rapier Marshal and Crown test; application → appointing upline test |

### Release 3: gathering reports

| Phase | Delivers | Exit check |
| --- | --- | --- |
| 8. Triggers | Gathering staff "responsible for" and activity sponsoring branch (core); `gathering_with_activity` trigger with the three granularities, shared to-dos and sync on gathering changes; Reports tab on gathering pages | Gathering lifecycle tests (ended, cancelled, un-cancelled, activity removed, responsibility changed, sponsor changed); visiting marshal → sponsoring branch test |

### Release 4: sharing

| Phase | Delivers | Exit check |
| --- | --- | --- |
| 9. Sharing | Export and import by name with a mapping step; platform `report_form_templates` curated by platform admins, with kingdom submissions; Start from a template; "newer template version" notice; Ansteorra's forms published as the first templates | Round trip between two kingdoms with different office names |

### Later

- An accepted Application for Office opens the Officers hire workflow, prefilled with the applicant, office and branch.
- The `submission_answer` trigger (an "injuries: yes" answer creates an expected injury report).
- Report triggers and actions in the workflow engine.

## 15. Decisions and open questions

Decided on 2026-12-05:

| # | Topic | Decision |
| --- | --- | --- |
| 1 | Stand-ins | Per-schedule `stand_in_policy`: `no_one`, `upline_only`, `other_officer`, `authorized_for_activity` or `any_member`. With `no_one`, another group sponsors the activity. |
| 2 | ER | Emergency Replacement with full parity, built in this branch (section 9). Appointed by the primary officer, one per office per branch, warranted at appointment, full access for as long as they are warranted. Continues alone after the primary leaves, and ends when a new primary is hired; can be promoted into the office. |
| 3 | To-dos | Scheduled to-dos go only to the officer and ER. Triggered to-dos are shared by everyone responsible. |
| 4 | Upline visibility | All uplines to the kingdom, through the existing Officers reporting-tree rule |
| 5 | Designer access | Department heads (an office in the owning department at the kingdom's top branch) plus Global permission holders |
| 6 | Late reports | Overdue emails and the compliance view, a roster badge, and a warning on warrant renewal (not a block) |
| 7 | Landed nobility | Existing offices: `Landed Nobility` (Local Group, reports to Crown), `Crown`, `Principality Coronet` and `Principality Consort`. No fixed addresses are needed. |
| 8 | Branch strategy | Build on `claude/plugin-integration`; one merge to `dev` at the end of Release 1; Reports is off per kingdom until switched on |
| 9 | Finding who's responsible | A new gathering staff "responsible for" link to activities and scheduled activities, instead of matching role names |
| 10 | Report count | Granularity set per trigger: per gathering, per gathering activity or per scheduled activity |
| 11 | No-login filing | No. Filing requires an account, and officers file for non-members. |
| 12 | Stewards | A per-form `steward_can_view` setting |
| 13 | Templates | Platform admins curate; kingdoms submit forms for consideration |
| 14 | Data blocks | Store references (foreign keys and types) for records, plus the computed values as they were at submission |
| 15 | Application to hire | A later follow-up |
| 16 | Sponsor | Recorded per gathering activity (`sponsoring_branch_id`) |
| 17 | Module name | The module is `Reports` at `/reports`. Today's report pages become Analytics. |
| 18 | First release | Scheduled reports first (Release 1), then the ad hoc catalog, gathering triggers and sharing |
| 19 | Reports about a person | No access for the person a report is about, or a minor's guardian, unless they filed it or qualify another way |
| 20 | Data retention | Retention policies per form and per section of a form (section 11). No default period, so nothing is removed until a kingdom sets one. |
| 21 | Schedules in phase 3 | Decided 2026-12-06. Phase 3 ships the schedules table and a basic editor. Until the phase 4 generator exists, an obligation for the current period is created when someone who can file it opens My Reports. Uplines therefore see a vacant office's report only after the generator creates it. |
| 22 | Phase 4 scope | Decided 2026-12-06. The command is `reports_generate`, matching the other scheduler commands. It creates obligations when their period opens rather than ahead of time, so the designer's calendar preview, not upcoming rows, shows what is coming. Extra recipients, conditional recipients, the routing tester and the recipient list before submitting are deferred: phase 4 notifies the filer, the office and the reporting chain. The excusing screen moves to phase 5. The upline digest goes out once a day after 07:00 kingdom time. Email links use the kingdom's primary host. On-demand creation from My Reports stays as a fallback. |
| 23 | Phase 5 scope | Decided 2026-12-06. Retention periods are whole months from submission, and a section's period must be shorter than the whole report's. Retention runs from the hourly generator, even while the module is off for a kingdom, and each removal happens once. The compliance view lives under Analytics for anyone who oversees an office; excusing needs the office at that branch to be in the member's reach. The warrant warning lists reports still missing from the officer's current term in the roster approval. The previous-report block shows the last report of the same form, office and branch; answer columns for the regional rollup are deferred. |
| 25 | Phase 7 scope | Decided 2026-12-06. Catalog settings live on the form (`catalog_enabled`, `filing_rules`, `anchor`, `route_to`, `extra_recipients`, `steward_can_view`, `confirmation_message`) and apply to reports filed from then on without publishing; publishing checks that the questions they name exist. Filing rules are `holds_office`, `warranted_officer`, `authorized_for_activity` and `any_member`; `responsible_staff` waits for the gathering "responsible for" link in Release 3. Office lists are tried in order at the report's branch and each branch above it, so one list finds the local, regional or kingdom office, and every route can name fallback offices; a report that still matches no office can't be submitted. A catalog report records its branch (`anchor_branch_id`) and, for a gathering anchor, the gathering, whose dates become its period; without a gathering the period is the filing date. Its owning office is set on submit. The holder of the owning office (officer or ER, not deputies) reads, returns and reviews catalog reports. Form extra recipients and conditions also apply to scheduled reports. Gathering sources gain a "report's gathering" scope. Starter catalog settings name offices and activity groups by name; names a kingdom lacks, and mailbox addresses, are reported for the kingdom to finish. The Reports tab on gathering pages stays in Release 3. |
| 24 | Phase 6 scope | Decided 2026-12-06. Starter data blocks follow the report's own office (`own_deputies`, `reports_to_own_office`) and never name ids, so the same files load into any kingdom; activity-specific blocks are added per kingdom in the designer. Starter forms carry no schedules: office names and due days are each kingdom's, so Ansteorra's are in the cutover plan and entered in the designer. A new schedule no longer backfills a period that fell due more than 35 days ago. The Herald Department and Special or Cultural A&S reports stay in FormCraft until their departments decide how they are filed. |
| 26 | Phase 8 scope | Decided 2026-12-06. Responsibilities are core rows in `gathering_responsibilities` (a staff entry to an activity at the gathering or to a scheduled entry, removed with either), and sponsors are `gatherings_gathering_activities.sponsoring_branch_id`. Naming a sponsor needs activity rights at that branch (`GatheringActivityPolicy::canSponsor`): the activity's own assignment rules there, or edit rights for a gathering there. Cloning a gathering copies neither. A trigger picks gathering activities by name or by type, excludes gathering types, and lists offices per activity plus default offices, tried in order at the sponsor (or the host) and each branch above; one report per gathering uses the host and the default offices. Obligations record the gathering and the branch that ran the activity (`gathering_id`, `anchor_branch_id`); a per-activity obligation keeps the catalog activity id, so its name survives the activity's removal. The gathering tables reconcile obligations in a savepoint after every change, and the hourly generator does the same; nothing is replayed. A cancelled or deleted gathering cancels unfiled obligations (cancelled reports leave compliance) and un-cancelling restores them; an activity removed before the gathering ends removes its report, and after it ends the report is still due; a new sponsor or office re-routes reports not yet filed; dates move only before a report opens. Triggered reports get the open email (also to responsible staff) and the overdue email, no reminders. Responsible staff share the to-do, falling back to the officer and ER, and who is responsible is looked up each time. Uplines can file these reports but My Reports doesn't list them for uplines. Starter forms carry no triggers, because gathering activities are named differently in each kingdom. A catalog report's activity picker, which would anchor it at the sponsor, waits. |
| 27 | Phase 9 scope | Decided 2026-12-06. A shared form document is a starter form file plus a `format` marker, with names in place of ids under the same keys; one class (`FormReferences`) knows every place a document holds a reference, and export, import, starter forms and the library all use it. A template stores that whole document rather than separate `schema` and `defaults` columns, and is republished in place with its version raised instead of keeping old versions. Imported schedules and triggers arrive switched off, retention is not shared (it is each kingdom's policy), and schedule dates stay behind. The library lives in the platform database; tenant pages read it directly and treat it as empty when it can't be reached. The template list shows only templates platform admins published, and kingdom submissions wait for a platform admin. |
| 28 | Returned report removed whole | Decided 2026-12-07. When retention or an early removal takes a whole report while it is returned to its filer, the obligation is noted as an exception state (`report_removed`, "Removed while returned") instead of staying overdue or counting as filed (section 11). |
| 29 | Telling people about a report | Decided 2026-12-07. Everyone a submitted report is sent to can read it in KMP: holders of each office recorded as a recipient, and members the report's people chose to tell (`reports_submission_shares`, up to 20, added on the filing page or afterwards on the report page by the filer, anyone who can file it, the owning office or the officers above). They read it without sensitive answers and can't pass it on. Emails say only that a report was filed and link to it; nothing a report says is ever emailed, and reading needs a KMP account. A vacant office above is passed over for the next office up that has an address. |
| 30 | Reviewer's comment stays out of email | Decided 2026-12-07. The `report-returned` email says a report was returned and links to it. What the reviewer wrote is free text about the report, so it is read on the report in KMP, signed in, like the answers. The notifier no longer has the comment, and migration `20261211010000` takes it out of the template and its variables. |
| 31 | Filer takes a report back | Decided 2026-12-07. Reopening the to-do of a filed report takes the report back for changes (`SubmissionService::takeBack`, through the to-do's lifecycle provider), for a member who can file it. The report reads as returned with a `reopened` history row: the obligation is open again, any review is cleared, readers it was sent to lose access until it is resubmitted, and nobody is emailed. Resubmitting sets a new submitted time, so a report reopened after its due date is filed late. An officer above who can't file it returns it from the report page instead. |

Open:

1. **Retention periods.** How long each kind of report, and its sensitive sections such as medical details, should be kept. The mechanism doesn't depend on the answer.
