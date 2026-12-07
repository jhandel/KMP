# Officer reports: moving Ansteorra's scheduled forms off FormCraft

This plan moves Ansteorra's scheduled officer reports from FormCraft to the KMP Reports module, one form at a time. It follows "Moving off FormCraft" in [`officer-reports-design.md`](officer-reports-design.md) (section 13); the forms themselves are in [`officer-reports-starter-forms.md`](officer-reports-starter-forms.md).

Event, injury and application forms are not part of this plan. Injury and application forms move with the File a report catalog (Release 2), and event forms with gathering triggers (Release 3, see "Event forms" below), each on its own sign-off; their FormCraft versions stay in use until then.

## Event forms

The starter event forms (armored, rapier, missile and equestrian) carry no triggers, because gathering activities are named per kingdom. Before an event form replaces its FormCraft version, its department adds a trigger on the designer's **After gatherings** tab: the kingdom's matching gathering activities (or the Martial type), its practice gathering types left out, one report per activity, and the Local, Regional and Kingdom marshal of the discipline as offices. Gathering stewards then mark who is responsible for each activity on the Staff tab, and name the sponsoring branch when a visiting group runs it.

## The forms and their schedules

Each row is one schedule in the designer's **When it's due** tab. The office names are Ansteorra's.

| Form | Office that files it | How often | First period starts in | Due (days after the period ends) | FormCraft form it replaces | Department signs off |
| --- | --- | --- | --- | --- | --- | --- |
| Local Chatelaine Report | Local Chatelaine | Monthly | January | 10 | Local Chatelaine Report | Kingdom Chatelaine |
| Regional Chatelaine Report | Regional Chatelaine | Quarterly | January | 10 | Regional Chatelaine Report | Kingdom Chatelaine |
| Seneschal Monthly Report | Local Seneschal | Monthly | January | 10 | Seneschal Monthly Report | Kingdom Seneschal |
| Seneschal End of Reign Report | Local Seneschal | Half-yearly | January | 10 | Seneschal End of Reign Report | Kingdom Seneschal |
| Social Media Quarterly Report | Local Social Media Officer | Quarterly | December | 10 | SMO Quarterly Report | Kingdom Social Media Officer |
| Local A&S Report | Local MoAS | Monthly | January | 10 | Local A&S Report Form | Kingdom MoAS |
| Regional A&S Report | Regional MoAS | Monthly | January | 10 | Regional A&S Report Form | Kingdom MoAS |
| Local Herald Report | Local Herald | Monthly | January | 1 | N_Local Report | Star Principal Herald |
| Armored Combat Monthly Report | Local Armored Marshal | Monthly | January | 10 | Monthly part of Armored Combat Reports | Kingdom Armored Marshal |
| Rapier Combat Monthly Report | Local Rapier Marshal | Monthly | January | 10 | Monthly part of Rapier Combat Forms | Kingdom Rapier Marshal |
| Missile Weapons Quarterly Report | Local Target Archery Marshal and Local Thrown Weapons Marshal (one schedule each) | Quarterly | January | 10 | Missile Weapons Quarterly Report | Kingdom Missile Marshal |

Keep the other settings at their defaults unless the department asks otherwise: the report opens 14 days before it is due, no extra reminders, officers above the office may file when it is empty, higher offices hear about filed reports in a daily summary, and deputies may not file.

Open questions for the departments at sign-off:

- **Due dates.** Only the Local Herald form stated a due date in FormCraft (the 1st of the month). The others use KMP's default of the 10th. Each department confirms or changes its due day.
- **Missile quarters.** The FormCraft form asked for the start of the quarter without fixing it. The Kingdom Missile Marshal confirms the quarter start and which offices file. Ansteorra has no single local missile marshal office.
- **SMO quarters** start in December (Q1 is December to February), as the FormCraft form had them.
- **Not scheduled yet.** The Herald Department Report has no fixed cadence in FormCraft, and the Special or Cultural A&S Report has no office per area. Both stay in FormCraft until their departments decide how they are filed.

## Before the first form moves

1. Merge the Reports module to `dev` and release it. Reports stays off for every kingdom until a platform admin turns it on.
2. Load the starter forms into Ansteorra as drafts: `bin/cake load_starter_forms --tenant ansteorra`.
3. Turn Reports on for the training kingdom, rebuild it from production after the forms are published (see "Training kingdom" below), and let each department try its forms there.
4. Check the kingdom's email templates under **Config → Email Templates**: the six `report-*` templates are installed switched on.

## Moving one form

Do these steps once per form, in a quiet week before the first KMP period opens. "The first KMP period" is the first period after the department signs off, for example January for a monthly form signed off in December.

1. **Review the draft.** The department head opens the form from **Config → Report Forms**, reads the **Preview** tab, and changes wording or questions. Data blocks show sample rows in the preview.
2. **Publish it.** Use **Publish…** with a short summary. Publishing freezes the question keys.
3. **Add the schedule.** On **When it's due**, choose **Add a schedule** and enter the row from the table above. Set **First period on or after** to the first day of the first KMP period. Without it, KMP creates the report for the period already open and its officers get a to-do straight away for a report they may have filed in FormCraft.
4. **Check the preview.** The tab lists the next six periods with their open, due and reminder dates, and **Expected from N branches now** lists the branches that will owe it. Excuse branches that should not report (a group in abeyance) with a reason.
5. **Tell the officers.** Announce the date on the department's usual channels. KMP itself tells each officer when the report opens, through a to-do and the "report opens" email.
6. **Switch FormCraft over on the day the first KMP period opens.** Replace the FormCraft form with a short page linking to **Action Items → My Reports** in KMP. Keep the FormCraft form's past submissions; history is not imported.
7. **Watch the first period.** The department head uses **Analytics → Report Compliance** to see what is overdue, late or excused, and the officer roster shows overdue badges per seat.

## Suggested order

Move the forms in waves, so each department's first month is watched before the next one starts:

1. Chatelaine (Local and Regional). The Local Chatelaine form has run in the local preview the longest.
2. Seneschal (Monthly and End of Reign) and Social Media.
3. Arts & Sciences (Local and Regional) and the Local Herald.
4. Martial monthly and quarterly.

## If something goes wrong

- **A schedule is wrong:** edit it. Reports that are already open keep their dates, so excuse any that should not be due, with a reason.
- **A form needs a change:** edit it and publish a new version. Drafts move to the new version; filed reports keep the version they were filed on.
- **The form has to go back to FormCraft:** untick **Active** on its schedules so no new periods open, and put the FormCraft form back. Open reports can still be filed or excused; nothing is deleted.

## Training kingdom

The training kingdom copies forms, versions, schedules and exemptions from production on every rebuild (`TrainingConfigCatalog`), but no reports, submissions or to-dos. Reports has its own switch there: turn it on for the training tenant in the platform portal. After a rebuild the hourly generator creates the training personas' reports, so trainees can file them. The training personas hold, among others, Local Chatelaine, Local and Regional Seneschal, Local and Regional MoAS, and Regional Armored Marshal. Training mail goes wherever that tenant's own mail settings point (Mailpit for Ansteorra's training kingdom).

## Sign-off

A form moves once its department head has:

- read the published form in the training kingdom and filed it once as a trainee;
- agreed the schedule row above, including the due day and the first KMP period;
- agreed the date the FormCraft form is replaced.
