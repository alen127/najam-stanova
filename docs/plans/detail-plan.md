# Plan: the detail of a listing

What changes: a click on a row of `/` opens our own page of the listing, with what its detail says. Index and
Njuškalo get one detail request for each new listing. Oglasnik's details come from the list pages that are
archived already, with no request. The design is `docs/plans/detail-design.md` (design v2). Both files are
deleted when D is done and the docs of section 9 of the design are updated.

Every unit lands on `main` on its own, with `composer check` green. A unit is done when its Unit, Live and Perf
boxes are checked. The parallel units are built by one worker each, in its own worktree, following the pstack
Feature playbook.

## Order and dependencies

```text
U1 contract ──┬──> U2 Oglasnik details ─────────────────────┐
              ├──> U3 page (review gate) ───────────────────┤
              ├──> U4 detail fetcher ──> U7 schedule ───────┼──> I interrogate ──> D deploy (Alen's go)
              ├──> U5 Index detail ─────────────────────────┤
              └──> U6 Njuškalo detail ──────────────────────┘
```

- U1 lands alone: every other unit builds on its types, entities and migration.
- U2 to U6 branch from `main` after U1 and run in parallel. Their files are disjoint (below).
- U7 waits for U4. I covers the diff of U4 to U7, the code that sends requests.
- U3 waits for Alen's review before it lands, because it changes what a click on a row does.

## Baselines, measured on `main` at 2b7ca9a before the build

- `/` on the running app (dev mode): median 28 ms over 12 requests (min 25, max 38).
- An hourly batch of list runs, from the first start to the last finish, over the 23 batches in `fetch_run`:
  median 2.6 min, p90 5.1 min, max 6.9 min.

## Units

### U1 Contract

- [x] **Depends on:** nothing.
- [x] **Files:** `src/Source/DetailData.php`, `src/Source/DetailAdapterInterface.php`, `src/Source/ListingData.php`
  (`checkFlat()`), `src/Source/ParsedPage.php`, `src/Entity/ListingDetail.php`, `src/Entity/DetailClaim.php`,
  `src/Entity/FetchResponse.php` (`detailOf`), `src/Entity/Listing.php` (`firstResponse`),
  `src/Fetch/FetchMode.php` (`Detail`), `src/Fetch/ListingStore.php`, `src/Repository/ListingDetailRepository.php`,
  `src/Repository/DetailClaimRepository.php`, one migration, their tests.
- [x] **Change:** design sections 1, 2.1 (the interface only), 4 (the store path) and 7.
- [x] **Result:** the schema has `listing_detail` and `detail_claim`; a response that carries a detail writes one
  `listing_detail` row; nothing visible changes.
- [x] **Unit:** design section 8, unit 1.
- [x] **Live:** on a copy of the live database, `doctrine:migrations:migrate` then `doctrine:schema:validate` and
  `doctrine:migrations:diff`. Pass: validate is OK, the diff is empty, the row counts of every old table are
  equal before and after, `PRAGMA foreign_key_check` is empty, and the SQL has no `__temp__` table. Measured: all
  of these hold, on 2,596 listings, 444 responses and 2,682 price points.
- [x] **Perf:** `app:responses:parse --all` on that copy. Pass: within 20% of its time on `main` (measured first
  on the same copy). Measured, median of 5: 9.55 s on `main`, 9.57 s with U1. The `listing` and `price_point`
  rows are the same as after the run on `main`.

### U2 Oglasnik details

- [x] **Depends on:** U1. **Files:** `src/Source/Oglasnik/`, its tests and fixtures.
- [x] **Change:** design sections 1.4 (the Oglasnik column) and 2.2 (Oglasnik).
- [x] **Result:** every Oglasnik listing in a kept list page gets a detail with its description, photos and
  attributes, with no request.
- [x] **Unit:** design section 8, unit 2.
- [x] **Live:** on a copy of the live database and archive, `app:responses:parse --all`. Pass: the number of
  `listing_detail` rows of Oglasnik listings equals the Oglasnik listings that a kept page names, 0 rows are
  added to `listing`, and 0 requests leave the machine. Measured: 765 detail rows for the 765 Oglasnik listings
  of the 139 kept pages, each from the listing's last response, 765 with a description, 753 with photos.
  `listing`, `price_point` and `source_place` are the same as after the run on `main`. The command ran in a
  network namespace with no interface (`unshare -rn`), and parsed 444 responses with 0 failures.
- [x] **Perf:** the same run. Pass: within 30% of its time on `main` (Oglasnik pages are the slowest to parse).
  Measured, median of 5: 10.07 s on `main`, 10.98 s with U2 (+9%). The adapter alone takes 2.9 s on `main` and
  3.8 s with U2 for the 139 pages, so the difference is in the adapter: 1.4 ms a page finds the text rows of the
  descriptions, and the rest reads and maps the parameters.

### U3 The page (review gate)

- [x] **Depends on:** U1. **Files:** `src/Listing/EffectiveListingDql.php`, `src/Listing/ListingView.php`,
  `src/Repository/ListingRepository.php` (`findView()`), `src/Repository/PricePointRepository.php`
  (`findForListing()`), `src/Controller/ListingController.php`, `src/Twig/LabelExtension.php` (`source_label`),
  `templates/listing/show.html.twig`, `templates/components/ListingRow.html.twig`, their tests.
- [x] **Change:** design sections 5 and 6. A plain template: its look comes later.
- [x] **Result:** a click on a row opens `/oglas/<site>/<id>` with the title, price and its history, rooms,
  floor, place, photos, attributes, description, the times and a link to the site. A listing with no detail
  shows the list's data and "Detalji ovog oglasa nisu dohvaćeni.".
- [x] **Unit:** design section 8, unit 3.
- [x] **Live:** the app of the worktree on its own port, on a copy of the live database after U2's re-parse:
  agent-browser opens `/`, clicks an Oglasnik row, a Njuškalo row and an Index row. Pass: each page answers 200
  and shows its title and the link to the site; the Oglasnik page shows a description and photos. Screenshots
  go to Alen. Measured: U2 was not on `main` yet, so the copy got 7 `listing_detail` rows built from the samples
  in `prototype/out/details/` (1 Oglasnik, 3 Njuškalo, 3 Index). The three pages answer 200 with the title and
  the link; the Oglasnik page shows its description and 16 photos. The browser aborted every request outside
  the app, so the screenshots show placeholders for the photos.
- [x] **Perf:** `/oglas/<site>/<id>` and `/`, median of 12 requests each, on that app. Pass: the page under
  50 ms, and `/` within 10 ms of its baseline on the same copy.
  Measured, after 3 warm-up requests: the three pages 16.4 to 16.7 ms, `/` 28.7 ms against 27.8 ms on `main`.
  A second round on a busier machine: the pages 16.7 to 27.3 ms, `/` 27.2 ms against 26.9 ms.
- [ ] **Review:** Alen opens the page from the screenshots or on his laptop. U3 lands after his yes.
  Alen waived the wait: U3 landed before his review.

### U4 Detail fetcher

- [x] **Depends on:** U1. **Files:** `src/Fetch/DetailFetcher.php`,
  `src/Fetch/ResponseParser.php` (the detail branch), `src/Repository/FetchRunRepository.php`
  (`countCappedInARow()` by mode, the boundary, the cooldown), the queue query, `src/Command/FetchDetailsCommand.php`,
  their tests with a fake `DetailAdapterInterface`.
- [x] **Change:** design sections 1.5, 3 and 4 (the detail branch).
- [x] **Result:** `app:fetch:details <site> <city> --limit=N --until=<time>` claims and fetches the details of
  new listings, at most once each, and stops before the deadline.
- [x] **Unit:** design section 8, unit 4. Every request counted with `MockHttpClient`. The cases that need a
  site's own answers (Njuškalo's cold token and JSON 404, Index's 202 and turbo-stream 403, 429 and 500, the
  limiter stub on a `MockClock`) are U5's and U6's: U4 tests them with `JsonAdapter`'s 202, 403, 404 and 500.
- [x] **Live:** on a copy of the live database, with the fake adapter wired through the test container: a list
  response that brings 3 new listings, then `app:fetch:details` with `--limit=2`, then again. Pass: 2 requests,
  then 1, then 0; 3 claims; the run outcomes `capped`, `caught_up`, `caught_up`. No request to a site: the
  real adapters come with U5 and U6, and their first real requests are in D. Measured on the copy (2,596
  listings, 444 responses) with `JsonAdapter` as Index Zagreb: 2, 1 and 0 requests, 3 claims, 3 detail responses
  with `detail_of` and 3 `listing_detail` rows, outcomes `capped`, `caught_up`, `caught_up`. No listing of the
  copy was queued: all have `first_response_id` null after the migration.
- [x] **Perf:** n/a in the build. The request rate is the limiters', measured in D. For scale: the three runs of
  the live box took 39, 11 and 5 ms in all, with the fake's instant answers.

### U5 Index detail and U6 Njuškalo detail

- [ ] **Depend on:** U1. **Files:** `src/Source/Index/` or `src/Source/Njuskalo/`, their tests, and fixtures
  from `prototype/out/details/`.
- [ ] **Change:** design sections 1.4 and 2.2 for the site.
- [ ] **Result:** the adapter fetches and parses a detail; a gone ad and a block are told apart.
- [ ] **Unit:** design section 8, units 5 and 6, on saved responses.
- [ ] **Live:** `prototype/detail-index.php` or `detail-njuskalo.php` style run over every saved detail sample
  through the new `parseDetail()`. Pass: every sample parses or is classed gone, unknown or blocked as its
  status says; 0 throw unexpectedly; the counts per column match the fill rates in `docs/sources/`. No request.
- [ ] **Perf:** n/a: parsing one detail is a few milliseconds and runs once per listing.
- [x] **U5 Result:** `IndexAdapter` implements `DetailAdapterInterface`. `fetchDetail()` asks for `<url>.data`, follows a
  stale slug once, and bounds each request by the deadline. `parseDetail()` gives a detail, gone for a 404
  `adNotFound`, null for a 202, `SourceBlockedException` for HTML, a 403 or a 429, and throws on any other answer.
- [x] **U5 Unit:** 10 tests in `IndexAdapterTest`, on the fixtures `tests/fixtures/index/detail-*.data`.
- [x] **U5 Live:** `php prototype/detail-index-parse.php` over the 55 saved responses: 53 HTTP 200 give a detail,
  the 202 gives null, the 404 is gone, 0 throw. On the 38 listings of `inventory.out`: description 38, photos 38,
  floor 32, `published_at` 38, rooms and point 0, and each attribute is on as many listings as its field is filled,
  except "Video poziv" (1, because `viewViaVideoCall` is `false` on 2). All 820 Index URLs in a copy of the live
  database start with `IndexAdapter::BASE` and end with the listing's id.
- [x] **U5 Perf:** one `parseDetail()` takes 0.7 ms (median) and 2.4 ms (max) over the 55 responses.
- [x] **U6 Result:** `NjuskaloAdapter` implements `DetailAdapterInterface`. `fetchDetail()` asks for the classified-page
  with the list's token, headers and cookies, and each request, a cold token's included, waits through
  `Deadline::waitForLimiter()`. `parseDetail()` gives a detail with rooms, point, photos, description and attributes; gone
  with the same columns for `inactive`, `sold` and `deleted`; `SourceBlockedException` for a captcha, a body that is not
  JSON, a 401, a 403 or a 429; and throws on any other status, an unknown state or another listing's id.
- [x] **U6 Unit:** 14 new tests (22 cases) in `NjuskaloAdapterTest`, on the fixtures `tests/fixtures/njuskalo/detail/`, with the
  three deadline cases of design section 8, unit 4: 1 s gives 0 requests, 80 s the token only, 120 s both, each
  with `max_duration` the time left (91 s, 61 s).
- [x] **U6 Live:** `php prototype/detail-njuskalo.php parse` over the 18 saved responses: 17 give a detail, the
  `inactive` one is gone, 0 throw. 46 of 48 counts equal `docs/sources/njuskalo.md`; floor and `published_at` are
  0. The other 2 are wrong in the docs: the raw responses have "Funkcionalnosti i karakteristike stana:" in 11
  and "Ostali objekti i površine:" in 9, the docs say 6 and 7. On a copy of the live database, the 3 fixtures
  stored as detail responses and parsed by `app:responses:parse --pending` wrote 3 `listing_detail` rows.
- [x] **U6 Perf:** one `parseDetail()` takes 0.7 ms (median) and 1.2 ms (max), 20 runs of each of the 18 responses.

### U7 Schedule

- [x] **Depends on:** U4. **Files:** `src/Fetch/FetchSchedule.php`, its test, and the docs of design section 9
  (`docs/architecture.md`, `docs/pravno.md`, `docs/prije-objave.md`, the three `docs/sources/` files).
- [x] **Change:** design section 3.3.
- [x] **Result:** each hourly batch runs every list first, then the detail runs of Index and Njuškalo, each with
  `--limit=30` and a deadline one minute before the next batch.
- [x] **Unit:** design section 8, unit 7 (`FetchScheduleTest`: every list message before every detail message, details only for Index and Njuškalo with `--limit=30` and `--until` one minute before `nextTriggerAt`, the log line of each batch).
- [ ] **Live (moved to D):** `debug:scheduler` in the worktree's app lists the batch; one batch run by the worker of the
  worktree against a copy of the live database, with the detail adapters faked. Pass: the log line has
  `triggeredAt` and `nextTriggerAt`; every list run starts before the first detail run.
- [ ] **Perf (moved to D):** the time from the batch's first list start to its last list finish, in that run. Pass: within
  the baseline's p90 (5.1 min) plus the fake details' time, and no list run starts after a detail run.
  A worker run on a copy with faked detail sites waited on the real hourly trigger and the real 30 s pacing, so it
  was stopped. D measures the same on the live worker.

### I Interrogate

- [x] `/interrogate` on the diff of U4 to U7, skeptical, no nitpicks. Each proven finding is fixed by a fresh
  worker, test first, before D.
- [x] Three findings, each fixed with its test: an Index detail with an unknown `ad.status` was stored as a live ad
  (5360156); the cooldown compared UTC columns with dates in the clock's timezone (2fbe901); a listing first seen
  in the boundary response of another place was asked for (d70bb19). 0d04731 has the cleanups of the comment
  review.

### D Deploy and live checks (Alen's go)

- [x] **Live:** deploy, migrate, `app:responses:parse --all` in the container. Pass: as U2's live box, on the
  real database.
- [x] **Live:** `app:fetch:details index zagreb --limit=2` and `app:fetch:details njuskalo zagreb --limit=2`
  after a list run that brought new listings. Pass: at most 2 requests each (plus one token or redirect), 6 s
  and 30 s apart in `fetched_at`, both pages show the detail, and the next hourly Njuškalo list run is not
  `blocked`.
- [ ] **Perf:** after 24 hours, the batches' list time against the baseline (p90 5.1 min), how late each batch
  started (the schedule's log), and the four audit queries of design section 8. Pass: the list time within the
  baseline, no list run after a detail run of its batch, every audit query as the design says.
  Measured at deploy (1c59c30): the migration ran, `app:responses:parse --all` parsed 493 of 493 responses in
  13.6 s and wrote 765 details for the 765 Oglasnik listings (765 with a description), with no request.
  `first_response_id` is set for 1 listing (Index 7525109, the known one). Index Zagreb: a list run brought one
  new listing, its detail answered 200 (14 photos, 10 attributes, a description), run `caught_up`. Njuškalo
  Zagreb: two details answered 200, 30 s apart in `fetched_at` (rooms, point, 13 and 16 photos), run `capped`.
  Both pages answer 200. No warning in the worker's log.
