# Plan: the first chunk

**What changes:** the app fetches the newest Oglasnik flat rentals for Zagreb, archives every response, stores
the listings in the model of `docs/model.md`, and shows them in a table at `/`. Done when that table shows real
listings that the app fetched itself, and `composer check` and CI pass.

The design is settled in `docs/model.md`. Its runnable prototype is `prototype/model/proto/`
(`verify.sh` green), already in the `App\` namespace, so most units port its classes and its checks into the
app instead of designing them again.

Work lands on `main` as commits, one unit at a time. A unit is done when its boxes are checked, `composer check`
passes and CI on its push is green. The next unit starts after that.

## Units in landing order

| Unit | Change | Depends on |
|---|---|---|
| U1 | SQLite connection setup and Doctrine config | |
| U2 | Locations: `location`, `source_place`, Zagreb seeded | U1 |
| U3 | Response archive: `fetch_run`, `fetch_response`, body files | U2 |
| U4 | Oglasnik adapter: fetch a page, parse it (no database) | U2 |
| U5 | Listings: `listing`, `price_point`, the write path | U2, U3, U4 |
| U6 | `app:fetch`: one newest run against the real site | U5 |
| U7 | The table at `/` | U6 |

```text
U1 ──> U2 ──┬──> U3 ──┬──> U5 ──> U6 ──> U7
            └──> U4 ──┘
```

`fetch_run` and the adapter both take a `SourcePlace`, and the adapter returns the archive's `RawResponse`, so U2
lands first and also adds `RawResponse`. U3 and U4 are then independent of each other and touch disjoint files. They can run in
parallel, each in its own worktree (`git worktree add`; the post-checkout hook sets it up). Everything else is
serial.

Review gate: U7 changes what Alen sees, so it waits for his look before the chunk counts as done.

---

## U1: SQLite connection setup and Doctrine config

- [ ] **Depends on:** nothing.
- [ ] **Files:** `src/Doctrine/ConfigureSqlite.php`, `src/Source/Source.php`, `config/packages/doctrine.yaml`, `config/services.yaml` (only
  if autoconfiguration does not register the middleware), `tests/Doctrine/ConfigureSqliteTest.php`,
  `tests/Doctrine/SchemaTest.php`.
- [ ] **Change:** port `ConfigureSqlite` (foreign keys on, WAL, `synchronous = NORMAL`, `busy_timeout = 5000`,
  `IMMEDIATE` transactions) as a DBAL middleware; set `use_schema_editor_api: true`; drop the PostgreSQL-only
  `identity_generation_preferences` line from the recipe. Add the `Source` enum, which U2, U3 and U4 all use.
- [ ] **Result:** every connection of the app, in the container and in tests, runs with those settings.
- [ ] **Unit:** `ConfigureSqliteTest` reads the four pragmas back through the app's connection.
  `SchemaTest` creates the schema from the mapping and asserts that the schema diff right after is empty (stays
  trivially green until U2, then guards every later entity).
- [ ] **Live:** `docker compose exec app bin/console dbal:run-sql --force-fetch 'PRAGMA journal_mode'` prints `wal`.
- [ ] **Perf:** n/a, no measured path yet.

## U2: Locations

- [ ] **Depends on:** U1.
- [ ] **Files:** `src/Entity/Location.php`, `LocationKind.php`, `LocationPrecision.php`, `SourcePlace.php`,
  `src/Source/RawResponse.php` (shared by U3 and U4), `src/Command/SeedLocationsCommand.php`, `src/Migrations/Version*.php`,
  `data/locations/` (the committed extract the seed reads), `tests/Location/`.
- [ ] **Change:** port the location entities with named foreign keys. A console command
  `app:locations:seed` creates Zagreb (county, city and its 17 districts) from the committed OpenStreetMap extract, and the
  watched Oglasnik place for Zagreb (`7442`, depth 0). Running it again changes nothing.
- [ ] **Result:** `location` and `source_place` hold Zagreb, and the Oglasnik place is watched.
- [ ] **Unit:** seeding twice gives the same rows; `Location` refuses a `ref` without `osm:`/`dgu:`/`manual:`;
  `SchemaTest` diff stays empty.
- [ ] **Live:** `bin/console doctrine:migrations:migrate` and `app:locations:seed` in the container, then
  `dbal:run-sql` shows one watched Oglasnik place under the city Zagreb.
- [ ] **Perf:** n/a.
- [ ] **Source:** OpenStreetMap only (decided). Refs are `osm:r`, `osm:w`, `osm:n` or `manual:`; the app
  credits "© OpenStreetMap contributors" (ODbL).

## U3: Response archive

- [ ] **Depends on:** U2 (`SourcePlace`, `RawResponse`).
- [ ] **Files:** `src/Entity/FetchRun.php`, `FetchResponse.php`, `src/Source/ResponseArchive.php`,
  `ArchiveUnreadable.php`, `RunOutcome.php`, `FetchMode.php`, `src/Command/PurgeArchiveCommand.php`,
  `src/Migrations/Version*.php`, `config/services.yaml` (archive directory and retention), `tests/Archive/`.
- [ ] **Change:** port the archive: the body as a gzip file named by its SHA-256 under
  `var/data/responses/`, folders `0700`, files `0600`, `Set-Cookie` removed, a path under `public/` refused, an
  existing damaged file replaced. `app:archive:purge` deletes bodies older than the retention (default 30 days)
  and keeps the rows with `purged_at`.
- [ ] **Result:** a response can be stored and read back byte for byte, and old bodies can be purged.
- [ ] **Unit:** store and read round trip; no `Set-Cookie` in stored headers; permissions; a damaged file is
  replaced; purge keeps rows; times are UTC before the path is made (the 00:25 Zagreb case of `prove.php`).
- [ ] **Live:** in the container, store one saved Oglasnik page through a test command or the test suite, then
  `zcat var/data/responses/...` gives the original HTML, and the file is in the `data` volume.
- [ ] **Perf:** n/a.

## U4: Oglasnik adapter

- [ ] **Depends on:** U2 (`SourcePlace`, `LocationPrecision`, `RawResponse`).
- [ ] **Files:** `src/Source/SourceAdapter.php`, `ListingData.php`, `ParsedPage.php`, `PlaceRef.php`, `Node.php`,
  `Labels.php`, `SourceBlocked.php`, `OglasnikAdapter.php`, `tests/Source/OglasnikAdapterTest.php`,
  `tests/fixtures/oglasnik/` (saved real pages: Zagreb, Osijek, page 2).
- [ ] **Change:** port the adapter: `fetchPage()` through Symfony HttpClient with a Firefox user agent, and a pure
  `parse()` of the Next.js flight data (references resolved, URL from the HTML, placeholder prices and areas
  null, floors on the shared scale, `premium` marked promoted, records outside the searched place refused).
- [ ] **Result:** a saved Oglasnik page turns into `ListingData` without a database.
- [ ] **Unit:** the Zagreb fixture parses to 100 listings with the field counts of `prototype/inventory.php`;
  the Osijek page parsed as Zagreb gives 0 listings; a block page throws `SourceBlocked`; PHPStan max on the
  adapter.
- [ ] **Live:** `fetchPage()` against the real site for Zagreb page 1, run once from john, parses to about 100
  listings.
- [ ] **Perf:** parsing one page stays under 100 ms (the prototype measured 32 ms).

## U5: Listings and the write path

- [ ] **Depends on:** U2, U3, U4.
- [ ] **Files:** `src/Entity/Listing.php`, `PricePoint.php`, `src/Source/ListingStore.php`, `ApplyResponse.php`,
  `FetchHistory.php`, `src/Doctrine/Managers.php`, `src/Migrations/Version*.php`, `tests/Listing/`.
- [ ] **Change:** port `Listing` with `observe()` (times from the response, ordered by `(fetched_at, id)`),
  `price_point`, `ListingStore` and `ApplyResponse`: store, then parse, then save the listings of one response in
  one transaction; a busy database is retried with a new manager.
- [ ] **Result:** an archived response becomes listing rows, and applying it again changes nothing.
- [ ] **Unit:** the replay checks of `prove.php`: new, renewal, price change, the 900/800/850 orders, a late
  response, a hidden price, two responses in one second, a parser fixed and run again; a second writer is held
  off.
- [ ] **Live:** apply the saved Zagreb fixture in the container: about 100 listings, each with its place.
- [ ] **Perf:** applying one Oglasnik page stays under 1 s.

## U6: `app:fetch`

- [ ] **Depends on:** U5.
- [ ] **Files:** `src/Source/FetchList.php`, `src/Command/FetchCommand.php`, `tests/Command/FetchCommandTest.php`.
- [ ] **Change:** port `FetchList` (newest mode, baseline on the first run, the watermark moves only after it is
  crossed or the last page is reached) and a command `app:fetch <source> <city> [--pages=N]`. A lock keeps two
  runs of the same place apart. No scheduler yet.
- [ ] **Result:** one command fetches, archives and stores the newest Oglasnik listings for Zagreb.
- [ ] **Unit:** with HttpClient's mock responses from the fixtures: a baseline run, a second run that stops at the
  watermark, a capped run that leaves the watermark, a block that ends the run as `blocked`.
- [ ] **Live:** `docker compose exec app bin/console app:fetch oglasnik zagreb --pages=1` against the real
  site: outcome `baseline`, about 100 listings, one archived response. Run it again a few minutes later: outcome
  `caught_up`, no duplicate listings.
- [ ] **Perf:** n/a; one request per page, a few seconds apart.

## U7: The table

- [ ] **Depends on:** U6.
- [ ] **Files:** `src/Controller/ListingController.php` (replaces `HomeController`), `templates/listing/index.html.twig`,
  `src/Repository/ListingRepository.php`, `tests/Controller/ListingControllerTest.php`, removal of
  `templates/home.html.twig`.
- [ ] **Change:** `/` shows the listings of Zagreb newest first, in Croatian: photo, title (a link to the original
  listing), price, area, €/m², rooms, floor, district, private or agency, source, first seen. Columns sort through
  a query parameter. No filters, no JavaScript framework.
- [ ] **Result:** Alen opens the app and sees the fetched listings.
- [ ] **Unit:** `ListingControllerTest` loads fixtures and checks rows, order and one sort.
- [ ] **Live:** after U6's live run, open `/` in a browser (agent-browser screenshot, then Helium on Alen's
  laptop): about 100 rows with photos, and sorting by price reorders them.
- [ ] **Perf:** with 12,000 listings in the database, `/` renders in under 200 ms; baseline measured first on the
  empty table.
- [ ] **Review gate:** Alen looks at the page before the chunk is done.

---

## What stays unproven after this chunk

- Index and Njuškalo adapters, the Njuškalo token, and the detail fetch.
- Automatic fetching (Scheduler), reconcile runs and backoff.
- The OpenStreetMap credit in the UI (needed once the map ships; the table already shows data seeded from it).
- Mapping places beyond the Oglasnik place of Zagreb, other cities, and the district filter.
- The price-drop marker in the UI, the map, and "what's new".
