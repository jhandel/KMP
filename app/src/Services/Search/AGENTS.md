# Global search guide

## Purpose

Own global search: the providers that find each kind of record, the service that runs them, and the rules that keep
search from showing anything a member could not already find on a list page.

## Ownership

- `GlobalSearchService` runs providers in the fixed order of `providers()`, applies module availability, the
  suggestions budget (`SearchBudget`), and the statement timeout, and returns a `SearchOutcome`.
- `TableSearchProvider` searches one table with the list page's `index` check and scope; `NamedListSearchProvider`
  covers setup lists that have no row scope. Core providers live here; module providers live in the module's
  `src/Services`.
- `SearchController`, `templates/Search`, `templates/element/search`, `global-search-controller.js` (with its type list, fed by `Search/kinds`), and `search-results-controller.js` render
  results. Full contract and procedure: `app/docs/global-search.md`.

## Local Contracts

- A provider returns only records the viewer could find on that kind's list page: the list's real check and row
  filter, including its default filters (current only, not deleted, not draft). Read the controller action that
  loads the rows before writing one.
- The default `scope()` filters by `Branches.id`. A list with no row scope must use `NamedListSearchProvider` or
  override `scope()` to return the query unchanged, saying why in the docblock.
- Match with `everyWord()`: every typed word (from `SearchWords`, without stop words or edge punctuation) must hit
  one of the searched fields, in any order. Keep a member's
  private fields a separate set, never mixed with public ones.
- Match names and short identifiers only. Never search or show reasons, notes, answers, secrets, contact addresses,
  or other free text, and never the private value that matched.
- One query per provider. `canSearch()` must not query; load what a result shows in `matchQuery()`; `toHit()` may
  call `checkCan('view', $row)` and nothing else that queries.
- Set a URL only when the viewer may open it.
- A kind that is rarely what a member is looking for (Past gatherings) returns false from `inSuggestions()`: it is
  searched on the full results page only, and the search box names it on "See all results".
- Never log the search text. Never cache results on the server or across members.
- Add a provider by adding its class to `GlobalSearchService::providers()`; a module provider returns its module
  from `module()` and never checks availability itself. No registry.
- Adding a key to `SearchProviderContractTest::OPEN_TO_EVERY_MEMBER` widens what members with no roles can search;
  treat it as a security change.

## Verification

- `vendor/bin/phpunit tests/TestCase/Services/Search tests/TestCase/Controller/SearchControllerTest.php`
- The module's own search test, for example `plugins/Officers/tests/TestCase/Controller/OfficersGlobalSearchTest.php`
- `npm run test:js -- tests/js/controllers/global-search-controller.test.js` when the search box changes

## Child AGENTS index

No child `AGENTS.md` files are currently present.
