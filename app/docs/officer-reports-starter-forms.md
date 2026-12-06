# Officer reports: starter forms

The Reports module ships starter versions of the officer report forms that kingdoms used in FormCraft. They live in `app/plugins/Reports/config/StarterForms`, one JSON file per form, and follow the design in [`officer-reports-design.md`](officer-reports-design.md).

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
| Regional Chatelaine Report | Regional Chatelaine Report | Groups reporting and deputy roster left for data blocks |
| Seneschal Monthly Report | Seneschal Monthly Report | Seneschal, deputy, events and demos blocks left for data blocks; officer changes kept only for changes not yet in KMP |
| Seneschal End of Reign Report | Seneschal End of Reign Report | Events and demos left for data blocks |
| Social Media Quarterly Report | SMO Quarterly Report | Position and warrant dropped; only successes, plans and the two platform counts are required |
| Local Herald Report | N_Local Report | Contact changes and recipients dropped; follow-up questions shown by rules |
| Herald Department Report | Department Form | Department list dropped, since the office is known |
| Armored Combat Monthly Report, Rapier Combat Monthly Report | Monthly part of Armored Combat Reports and Rapier Combat Forms | Deputies and authorized-marshal counts left for data blocks |
| Armored Combat Event Report, Rapier Combat Event Report | Event part of the same forms | Event name, place and date replaced by a gathering picker; assisting marshals are member pickers |
| Missile Weapons Event Report | Missile Weapons Event Report | Gathering picker; per-discipline counts shown for the activities ticked |
| Equestrian Event Report | Equestrian Event Report | Gathering picker; incidents asked as yes/no with details |
| Missile Weapons Quarterly Report | Missile Weapons Quarterly Report | Seven pages became sections shown for what the marshal reports on; "marshals I authorized" left for data blocks |
| Martial Injury Report | Injury parts of Armored and Rapier, Missile Weapons Injury Report, Equestrian Injury Report | One form for every martial activity, with an activity picker, the combined cause list, and injury and medical answers marked sensitive |
| Application for Office | Application for Office | Office and branch pickers replace the free-text position, reporting chain, region and group; an attestation replaces the typed signature |

## Data blocks to add when they exist

Data blocks arrive in a later phase (design section 7). These forms should gain them before they replace FormCraft:

| Form | Data block |
| --- | --- |
| Seneschal Monthly, Seneschal End of Reign | Gatherings hosted by the branch in the period, with waiver status; current officers and deputies |
| Local Herald | Gatherings hosted by the branch in the period |
| Regional Chatelaine | Reports filed by groups below the office; deputies of the office |
| Regional A&S | Reports filed by groups below the office (it could then replace the ratings table's group column) |
| Armored, Rapier and Missile monthly and quarterly | Deputies of the office; authorized participant and marshal counts; authorizations the filer approved in the period |
| Application for Office | Offices the applicant holds now |

The **Special or Cultural A&S Report** asks which area the representative covers. Once each area has its own office in KMP, that question can go.
