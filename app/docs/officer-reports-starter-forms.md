# Officer reports: starter forms

The Reports module ships starter versions of the officer report forms that kingdoms used in FormCraft. They live in `app/plugins/Reports/config/StarterForms`, one JSON file per form, and follow the design in [`officer-reports-design.md`](officer-reports-design.md). Ansteorra's move off FormCraft is planned in [`officer-reports-cutover.md`](officer-reports-cutover.md).

## Loading them

```bash
bin/cake load_starter_forms --list
bin/cake load_starter_forms --tenant <slug>
bin/cake load_starter_forms --tenant <slug> --only local-chatelaine,martial-injury
```

- Each form is created as an **unpublished draft**, owned by the department named in its file. The department reviews and publishes it in the designer. Keys stay editable until that first publish.
- A form whose name already exists is skipped, so loading again is safe and never changes a kingdom's own forms.
- A form whose department the kingdom doesn't have is skipped and reported.
- Loading doesn't turn the Reports module on.
- Loading goes through the same import as a form file another kingdom exported (`FormImport`), with every name matched automatically.

The same files are the first templates in the platform template library: **Publish the starter forms** on the platform admin **Report templates** page publishes each one the library doesn't have yet, by slug. Designers then use **Start from a template** instead of the command, and choose a record for any name their kingdom doesn't have.

## What changed from FormCraft

Every form leaves out what KMP already knows:

- **About the filer:** name, legal name, email, phone, address, membership number and expiry, pronouns and titles.
- **About the report:** office, term and warrant dates, branch and region, reporting month, quarter or half, and today's date.
- **Delivery:** cc email boxes, "will send to" lists, typed signatures and dates. Recipients come from the office hierarchy (design section 10), and the submission records who filed it and when.

Free-text copies of KMP lists became record pickers: events are gathering pickers, marshals and injured participants are member pickers, and the Application for Office position is an office and branch picker. Yes/no checkboxes became yes/no questions and counts became numbers.

| Starter form | Replaces | Main changes |
| --- | --- | --- |
| Local A&S Report | Local A&S Report Form | The two comment boxes are merged into one |
| Regional A&S Report | Regional A&S Report Form | 29 hard-coded group ratings, shown by region, became one table of groups and ratings |
| Special or Cultural A&S Report | Special or Cultural Report Form | "Have you submitted the recommendation?" appears only when someone is named for an award; the health score is a 1–5 choice |
| Local Chatelaine Report | Local Chatelaine Report | Group seneschal email and end of term dropped |
| Regional Chatelaine Report | Regional Chatelaine Report | Groups reporting and the deputy roster became data blocks |
| Seneschal Monthly Report | Seneschal Monthly Report | Seneschal, deputy, events and demos lists became data blocks; officer changes kept only for changes not yet in KMP |
| Seneschal End of Reign Report | Seneschal End of Reign Report | Events and demos became a data block |
| Social Media Quarterly Report | SMO Quarterly Report | Position and warrant dropped; only successes, plans and the two platform counts are required |
| Local Herald Report | N_Local Report | Contact changes and recipients dropped; follow-up questions shown by rules |
| Herald Department Report | Department Form | Department list dropped, since the office is known |
| Armored Combat Monthly Report, Rapier Combat Monthly Report | Monthly part of Armored Combat Reports and Rapier Combat Forms | Deputies and authorized marshals became data blocks |
| Armored Combat Event Report, Rapier Combat Event Report | Event part of the same forms | Event name, place and date replaced by a gathering picker; assisting marshals are member pickers |
| Missile Weapons Event Report | Missile Weapons Event Report | Gathering picker; per-discipline counts shown for the activities ticked |
| Equestrian Event Report | Equestrian Event Report | Gathering picker; incidents asked as yes/no with details |
| Missile Weapons Quarterly Report | Missile Weapons Quarterly Report | Seven pages became sections shown for what the marshal reports on; "marshals I authorized" became a data block |
| Martial Injury Report | Injury parts of Armored and Rapier, Missile Weapons Injury Report, Equestrian Injury Report | One form for every martial activity, with an activity picker, the combined cause list, and injury and medical answers marked sensitive |
| Application for Office | Application for Office | Office and branch pickers replace the free-text position, reporting chain, region and group; an attestation replaces the typed signature |

## Data blocks

The scheduled forms carry data blocks for what FormCraft asked officers to type out. Every block works in any kingdom: none names an office, activity or form by id. The report's own office and branch decide what it shows.

| Form | Data blocks |
| --- | --- |
| Seneschal Monthly, Seneschal End of Reign | The group's current officers; gatherings the group hosted in the period, with waiver status |
| Local Herald | Gatherings the group hosted in the period |
| Regional Chatelaine | Reports due from the offices that report to this one in the region, with whether each was filed on time; the office's deputies |
| Regional A&S | Reports due from the offices that report to this one in the region |
| Armored and Rapier monthly, Missile quarterly | The office's deputies; authorizations the filer approved in the period |

A kingdom can add an authorizations block limited to its own activities in the designer, for example armored authorizations at the branch.

## Catalog settings

The two ad hoc forms carry a `catalog` section that `StarterForms` resolves by name when it loads them. Names the kingdom doesn't have are left out and listed by `load_starter_forms`, and settings that then fail the designer's checks are left unset, so the department sets them on **Who files and who receives**.

| Form | Who files | What it is about | Owning office | Also receives |
| --- | --- | --- | --- | --- |
| Martial Injury Report | Any member | The event, or for a practice not on the calendar the group that held it | Chosen by the activity's group: the Local, Regional or Kingdom marshal of that discipline; Kingdom Earl Marshal otherwise | The Crown |
| Application for Office | Any member | The branch of the office applied for | The office above the one applied for, which appoints it; Kingdom Seneschal otherwise | The Office Application Coordinator (the kingdom adds the address), the Crown for kingdom, principality and regional offices, and the Principality Coronet for offices in a principality |

Both have a confirmation message with next steps. Stewards of the gathering can't read injury reports.

The two seneschal forms are scheduled, not ad hoc, and carry only a copy recipient: the Landed Nobility of the group, or of the nearest group above that has one, so a baron and baroness hear when their seneschal's report is filed and can read it.

## Triggers

No starter form carries a gathering trigger: each kingdom names its gathering activities and gathering types differently, and a trigger that matched the wrong ones would expect reports after every practice. A department adds the trigger on **After gatherings** once its activities are set (see the cutover plan).

The **Special or Cultural A&S Report** asks which area the representative covers. Once each area has its own office in KMP, that question can go.
