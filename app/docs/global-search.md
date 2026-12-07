# Global search

One search box in the page header finds members, officers, gatherings, branches, award recommendations and bestowals,
the recommendations a member sent, submitted reports, warrants, and the setup records that administrators
manage. It runs inside the kingdom's own PostgreSQL database on the request's tenant connection, so there is no search
service, no index to keep in sync, and no copy of member data outside the database.

## How a search runs

1. `templates/element/search/global_search_box.php` renders the header form. It is an ARIA combobox driven by
   `global-search-controller.js`, and without JavaScript it submits to the results page. A type list beside the
   field ("Any", then each kind the member may search, from `GlobalSearchService::kinds()`) narrows both the
   suggestions and the results page with `type=<provider key>`; choosing one kind runs only that provider, so it
   is also cheaper. The results page renders the list; other pages load it from `Search/kinds` (JSON) the first time
   the member focuses or points at the search box, so ordinary pages pay nothing for it. A kind left to the results
   page (Past gatherings) still runs in the box when picked.
2. `SearchController::suggest` returns listbox options for the box; `SearchController::index` renders the full
   results page ("Search Results") at `/search?q=...`, optionally narrowed with `type=<provider key>`. The page has
   no search form of its own: it sets `globalSearchTerm`, so the header box keeps the text for searching again.
3. `App\Services\Search\GlobalSearchService` asks each provider, in the order of `providers()`, for its best matches
   and returns a `SearchOutcome`: the groups, whether the suggestions budget cut the search short, the kinds the
   search box left to the results page, and each provider's time. The suggestions show 5 per group and the page
   shows 25. A provider whose `inSuggestions()` is false (Past gatherings) runs only on the results page; the search
   box's "See all results" option says "Also searches" it.
4. Each group's "More" link opens the results page narrowed to that kind and scrolls to its section
   (`#search-results-<key>`); "Search everything" returns to the same section on the full page.
   `search-results-controller.js` keeps that section in place while notices added after load (such as the
   trusted-device card) finish moving the page, until the member scrolls or presses a key.

Search text shorter than 2 characters searches nothing. Each member may run 120 searches a minute
(`RequestRateLimiter::BUCKET_GLOBAL_SEARCH`).

## What is searched

| Kind | Provider | Who finds it | Matches | Links to |
| --- | --- | --- | --- | --- |
| Members | `MemberSearchProvider` | Members list `index` and scope | SCA name; legal name, email and membership number only within `viewPii` | Member page |
| Officers | `Officers\Services\OfficerSearchProvider` | Every signed-in member, as the branch Officers tab | Office, branch, holder's SCA name, deputy description; current officers only | Branch page, Officers tab |
| Upcoming gatherings | `GatheringSearchProvider` | Gatherings list (every signed-in member); not yet over | Name, location, host branch | Gathering page, else its public page |
| Past gatherings | `GatheringSearchProvider(past: true)` | The same, once over; full results page only | Name, location, host branch | Gathering page, else its public page |
| Branches | `BranchSearchProvider` | Every signed-in member | Name, location | Branch page |
| Award recommendations | `Awards\Services\RecommendationSearchProvider` | Recommendations list `index` and scope | Recipient's SCA name | Recommendation |
| Recommendations I submitted | `Awards\Services\SubmittedRecommendationSearchProvider` | Every signed-in member, only their own submissions, as their Submitted Award Recs tab | Recipient's SCA name, award name; shows recipient, award and date sent only, never state or reason | The viewer's Submitted Award Recs tab |
| Bestowals | `Awards\Services\BestowalSearchProvider` | Bestowals list `index` and scope | Recipient's SCA name | Bestowal |
| Submitted reports | `Reports\Services\SubmissionSearchProvider` | Every signed-in member, within `SubmissionsTablePolicy::scopeIndex`; never drafts | Form, office, branch, filer's SCA name | Report |
| Warrants | `WarrantSearchProvider` | Warrants list (`index` on the table and on a warrant) | Warrant name, holder's SCA name; pending, current and upcoming only | Its roster, else the member |
| Setup records | `NamedListSearchProvider` subclasses | Holders of that list's `index` grant | Name (and short identifiers) | Record page |

Setup records are warrant rosters, awards, offices, activities, roles, permissions, gathering types, gathering
activities, report forms, waiver types, departments, activity groups, award domains, award levels, award approval
processes, bestowal to-do templates, and email templates.

### Never searched or shown

Officer and warrant revocation reasons, compliance excuse reasons, report answers (including
`SubmissionAnswers::searchText()`), recommendation reasons and notes, the office contact address, app setting values,
email template subjects and bodies, report form recipients, rules and routing, and waiver documents and reasons.

### Left out on purpose

| Kind | Why |
| --- | --- |
| Uploaded waivers | Rows are scanned documents with participant details. The only matchable text is the gathering name, which Gatherings already finds. |
| Authorizations | No general list: they show per member behind that member's `view` check. Find the member. |
| Notes, RSVPs, gathering staff, approvals, to-dos | Per-row or owner-only visibility; no list page to mirror. |
| App settings | The list's own search matches masked secret values. |
| Compliance, warrant periods | No record page to link to. |
| Menu pages | Members find pages through the menu; search is for records. |
| Service principals, backups, workflows, platform admin | Integration credentials, super-user tools, or outside the kingdom's database. |

## Security rules

Every provider must follow these. They are the reason search needs no access rules of its own.

- **Rows:** return a record only if the viewer could already find it on that kind's list page. Use the list page's
  real check and scope (see "Adding a kind of record").
- **Fields:** match a private field only inside the scope that lets the viewer read it. `MemberSearchProvider`
  matches legal name, email, and membership number only within the `viewPii` scope, the same rule the member API
  uses. See `privacy-boundaries.md`.
- **Results:** a title or subtitle shows only fields the viewer may read on that row, never the private value that
  matched. A member found only through a private field sorts after SCA-name matches and is labelled "Matches
  private details".
- **Links:** set a URL only when the viewer may open it; otherwise return the hit with no URL. The destination
  page still authorizes itself.
- **Counts:** count after scoping. Never report hidden or filtered results.
- **Logs:** never log the search text. A failing provider logs its key and the exception class only, and its
  group is shown as "could not be searched" instead of silently empty. A slow search logs provider keys and times.
- **Caching:** responses are `no-store, private`. The search box keeps answers in page memory for a minute so
  retyping does not ask again; nothing is cached on the server or shared across members.

## Adding a kind of record

1. **Read the list page's real access rule.** Open the controller action that loads the list's rows (often
   `gridData`, not `index`) and note:
   - the check: `authorizeModel('index', ...)` checks the table, so the default `checkCan('index', $table)` matches;
     `authorize($table->newEmptyEntity(), ...)` checks the entity policy; `authorizeCurrentUrl()` uses a
     `*ControllerPolicy`, often open to every signed-in member;
   - the rows: whether it calls `applyScope()` on the query, or filters some other way, or not at all;
   - default filters such as current-only, not deleted, or not draft.
2. **Choose the shape.**
   - A setup list with a name, no row scope, and a `view` page: extend `NamedListSearchProvider` and declare
     `fields()`, `route()`, and optionally `related()` and `subtitle()`. Most new kinds are this.
   - A list that calls `applyScope()`: extend `TableSearchProvider`, keep the default `scope()`, and override
     `canSearch()` only if the list's check differs from `index` on the table.
   - A list with no row scope that is not a simple named list: extend `TableSearchProvider` and override `scope()`
     to return the query unchanged. The default scope filters by `Branches.id` and fails on a table that is not
     joined to branches.
   - Records that are not rows of one table: implement `SearchProviderInterface` directly.

   Say in the class docblock which rule it mirrors and why, whenever it is not the default.
3. **Pick fields.** Match names and short identifiers, never long free text, reasons, notes, answers, or secrets.
   Match with `everyWord($term, $fields, $scaNameFields)` so each typed word may hit any field; use
   `scaNameContains()` and `contains()` only for single-field checks such as ranking. Show only what the list page
   shows.
4. **Keep it to one query.** Load everything a result shows in `matchQuery()` with `contain()` and selected
   fields. `canSearch()` must not query; `toHit()` may call `checkCan('view', $row)` and nothing else that queries.
5. **Register it.** For a module, return the module name from `module()`; `GlobalSearchService` decides whether the
   module is on. Add the class to `GlobalSearchService::providers()`: everyday records first, setup
   records after. Order is also the suggestions priority. There is no registry.
6. **Test it.** `SearchProviderContractTest` covers every listed provider automatically: icon and module, which
   kinds a member with no roles may use (adding a key to `OPEN_TO_EVERY_MEMBER` is a security decision), branch-scoped
   grants not breaking the query, no query for a viewer who cannot use it, and one query of its own. Add a test next
   to the module that a grant holder finds a record, a member without the grant does not, and any private field
   cannot be matched. `OfficersGlobalSearchTest` and `SubmissionSearchProviderTest` are examples.
7. Add the kind to the table above, and its never-search fields to the module's `AGENTS.md`.

## Performance

Measured on the development stack (about 1,500 members; Xdebug on, OPcache off), one provider's query takes
0.05–3 ms and adds about 4–5 ms to a request, and the request itself costs about 25–35 ms before any provider runs.
A provider the viewer cannot use costs nothing: its check is answered from the permissions already loaded, before
any query. A member with no roles runs 6 providers on the results page and 5 in the search box; an administrator runs up
to 27. On the same stack the
suggestions request averaged 56 ms with 6 providers and 89 ms with 26 (December 2026, a mix of administrator and
member searches, measured server-side by the request metrics).

Limits that keep many providers cheap:

- **Suggestions budget** (`SearchBudget::suggestions()`): the search box starts no further group once 20 results
  are shown or providers have run for 150 ms, whichever comes first, and says more may match. The group running
  when a limit is reached still finishes, so a few more than 20 can show. Skipped providers are only those the viewer could
  have used. The full results page has no budget.
- **Statement timeout:** each search's queries run under a 1.5 s `statement_timeout`
  (`GlobalSearchService::STATEMENT_TIMEOUT_MS`), restored afterwards. A cancelled query fails only its own group.
  The timeout is skipped inside a transaction, where a cancelled query would abort everything.
- **One query per provider,** enforced by `SearchProviderContractTest` as a super user, whose policy checks cost no
  queries.
- **Availability is asked once per viewer** per request (`TableSearchProvider::isAvailableTo`), because some
  policies query.
- **Slow searches are logged** above 500 ms with each provider's time, so a slow provider can be found.

Policies that still query for ordinary members, and are worth fixing when they show up in the slow-search log:

- `GatheringPolicy::canView` loads the gathering activity catalogue and assignment permissions for each result
  (about two queries per gathering in production, four in tests where the steward cache is off).
- `SubmissionsTablePolicy::scopeIndex` builds its oversight and sharing conditions with two to four queries per
  search.
- `RecommendationPolicy::canIndex` looks for pending approvals for a member without the Recommendations grant,
  once per request.

When to do more, in order:

1. A searched table passes roughly 50,000 rows: add a `pg_trgm` GIN index on the searched expression in
   `config/Migrations`. Allowlist `pg_trgm` in `deploy/azure/bootstrap.sh` first, and wrap `unaccent()` in an
   immutable SQL function, because `unaccent()` itself is only `STABLE` and cannot be indexed directly.
2. The slow-search log shows many small providers dominating for administrators: run the setup providers as one
   `UNION ALL` query.
3. Both fall short: keep a per-kingdom search table maintained by triggers.

## Matching

Providers match with `CaseInsensitiveQuery`, so text is case-insensitive and SCA names also ignore accents and
thorn/"th" spelling. Wildcard characters in the search text match literally. Matches that start with the search text
sort first.

Each word of the search text must appear somewhere in the record, in any order and in any of the provider's searched
fields (`TableSearchProvider::everyWord()`). `SearchWords` makes the words: it splits on spaces, commas, semicolons,
slashes and bars, drops punctuation at the ends of a word (keeping it inside, so "Queen's" and email addresses stay
whole), drops common English stop words such as "the", "of" and "and" (but not name particles like "de" or "von"),
and keeps at most six. Search operators (`+`, `-`, quotes) have no special meaning. So "Stargate practice" finds practices hosted by the
Barony of Stargate, "Stargate seneschal" finds that branch's seneschal, and "Demoer Agatha" finds "Agatha Local MoAS
Demoer". A member's private fields are matched as their own set: every word must appear in the legal name, email, or
membership number, never some words there and the rest in the SCA name, so a public word cannot help confirm a
private value. Gatherings also match their host branch's name.

Gatherings sort by time instead, because a member searching for one usually wants the next one. Upcoming gatherings
(not yet over, so one under way counts) come soonest first. Only the next occurrence of a repeating gathering (same
name and branch, such as a weekly practice) sits among them; its later occurrences follow the other upcoming
gatherings, so one series cannot fill the suggestions. Cancelled gatherings sort after live ones. Gatherings that are
over are a separate kind, Past gatherings, most recent first, under their own heading on the full results page only;
the search box names it on its "See all results" option.
