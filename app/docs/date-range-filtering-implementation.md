# Dataverse grid date-range filters

Date-range filtering is built into `DataverseGridTrait` and `grid-view-controller`. A grid
normally enables it through column metadata only; do not add a parallel controller parser or
a `getDateRangeFilterColumns()` method.

## Column metadata

```php
'start_on' => [
    'key' => 'start_on',
    'label' => 'Starts',
    'type' => 'date',
    'calendarDate' => true,
    'sortable' => true,
    'filterable' => true,
    'filterType' => 'date-range',
    'defaultVisible' => true,
],
```

`DataverseGridTrait::processDataverseGrid()` discovers columns where `filterable` is true and
`filterType` is `date-range`. The optional metadata used by the shared implementation includes:

- `queryField`: the qualified database field when it differs from the column key.
- `nullMeansActive`: include `NULL` values in a lower-bound query, for fields where `NULL`
  means “does not expire.”
- `skipAutoFilter` or `customFilterHandler`: opt out of the standard SQL predicate.
- `showInFilterMenu`: hide the control while preserving view/filter state support.

## URL and saved-view contract

A field named `start_on` uses direct query parameters:

```text
?start_on_start=2026-08-01&start_on_end=2026-08-31
```

The Stimulus controller groups the two generated filter descriptors, displays labeled
`From` and `To` date inputs, preserves the values in navigation URLs, and presents active
filter pills. Saved and system views encode the same rule as:

```json
{
  "field": "start_on",
  "operator": "dateRange",
  "value": ["2026-08-01", "2026-08-31"]
}
```

System-view and locked-filter bounds are reapplied by the server. Locked bounds cannot be
overridden with crafted query parameters. A caller that disables user filtering may still
receive the system-view constraints.

## Boundary semantics

A calendar date identifies one day for every reader. An instant identifies a time that can
fall on different days in different time zones. A grid's `type => date` controls presentation.
It cannot tell these two cases apart.

- For PostgreSQL `date` fields, the ORM type map supplies the calendar rule. For timestamps
  representing a recorded day, set `'calendarDate' => true` on the grid column. Use
  `$this->Timezone->calendarDate($value, $format)` for the matching template. The shared view
  helper already preserves `Cake\I18n\Date` objects and plain `YYYY-MM-DD` strings.
- A calendar range compares the recorded days without a time zone offset. Inclusive bounds
  use midnight and 23:59:59. A strict `gt` or `lt` skips the whole boundary day.
- For instants, the server converts the application's kingdom-local range to UTC. The viewer's
  display zone can differ from the kingdom zone. A full datetime bound passes through unchanged.
  Either endpoint can be omitted.
- In JavaScript, use `localCalendarDay()` for the device's current day and `KMP_Timezone.formatDate()`
  for ISO date labels. Parsing a bare date as a JavaScript `Date` and then formatting in the local
  zone can move it back one day. Converting local midnight to ISO can move it back a day east of UTC.

## Date-only audit for v1.6

The review covered the migrated PostgreSQL schema, core and module grids, forms, view helpers,
exports and browser date parsing. The schema has 16 native date columns across 10 tables.
The table distinguishes the protections shared by all native dates from changes to individual screens.

| Records and fields | Handling |
| --- | --- |
| `members.membership_expires_on` and `background_check_expires_on` | Keep the recorded day in profiles, branch details and grids. Both card layouts show the date through the device's local expiration day. |
| `warrant_periods.start_date` and `end_date` | Compare calendar days in the period picker and grid. Intersect the selected period with the officer term for a departmental roster. |
| `gatherings.preregister_closes_on` and `waivers_gathering_waivers.retention_date` | Keep the cutoff or retention day fixed. Gathering start, end and schedule times still use the event zone. |
| `service_principal_roles.start_on` and `expires_on` | Native dates use the shared calendar rule. Access enforcement remains separate. |
| `reports_obligations` and `reports_submissions` period start and end, `reports_schedules.starts_on` and `ends_on`, `reports_schedule_exemptions.until` and `reports_digests.sent_on` | Preserve the period, exemption and digest days. Delivery timestamps and deadlines with a time remain instants. |
| Officer and warrant `start_on` and `expires_on` | These timestamp columns display the term as entered. The branch, profile, history, roster and register must agree with the recorded day. The actual access window is checked independently. |
| Award recommendation `given` and bestowal Close date (`bestowed_at`) | Use the recorded day for display and filtering, including backdates. The recommendation's state change and approval responses still record instants. |
| My RSVPs | Compute today's cutoff from local date components. Keep the event's supplied calendar day. |

### Mixed values and historical data

Member role windows and activity authorizations can start at the actual time of a grant.
Keep their timestamp behavior. The same applies to court sessions, log entries, approval
responses, and a real midnight UTC timestamp. Never infer calendar semantics from a zero time.

A bestowal can receive a backdate, a gathering timestamp or the completion time. The recorded
date now agrees with the edit form, recommendation projection and CSV. For a historical instant
near midnight, the stored day can still differ from the day an event took place locally.
The stored value alone cannot recover the user's original intent. This change does not rewrite
stored dates, infer a different event day or change effective access windows.

## Verification

For a new field, cover metadata plus an actual boundary query, especially records near local
midnight and daylight-saving transitions. Existing examples live in:

- `src/KMP/GridColumns/WarrantsGridColumns.php`
- `tests/TestCase/KMP/DataverseGridTraitTest.php`
- `tests/TestCase/Controller/DateBoundaryConversionTest.php`
- `tests/TestCase/Controller/WarrantsGridSameDayTest.php`
- `tests/js/controllers/grid-view-controller.test.js`
