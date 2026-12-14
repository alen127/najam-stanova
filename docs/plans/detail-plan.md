# Plan: the detail of a listing

The design is `docs/plans/detail-design.md` (design v2). This plan says in which units it is built, in which
order, and how each unit is verified. Every unit lands on `main` on its own, with `composer check` green.
Both files are deleted when the last unit has landed and the docs of section 9 of the design are updated.

## Order and dependencies

```text
R (refactor, running) ──> U1 contract ──┬──> U2 Oglasnik details ─────────┐
                                        ├──> U3 page ─────────────────────┤
                                        ├──> U4 detail fetcher ──> U7 schedule ──> I interrogate ──> D deploy
                                        ├──> U5 Index detail ─────────────┤
                                        └──> U6 Njuškalo detail ──────────┘
```

- U1 lands alone, because every other unit builds on its types, entities and migration.
- U2 to U6 run in parallel, one worker each in its own worktree (a swarm). Their files are disjoint (below).
- U7 needs U4. The interrogate pass covers U4 to U7, the code that sends requests.
- D is the deploy and the live checks. It waits for Alen's go.

## Units

### U1 Contract

- [ ] Depends on: the refactor on `main` (the names `ResponseParser`, `ListFetcher`, no `Managers`).
- [ ] Files: `src/Source/DetailData.php`, `src/Source/DetailAdapter.php`, `src/Source/ListingData.php`
  (`checkFlat()`), `src/Source/ParsedPage.php`, `src/Entity/ListingDetail.php`, `src/Entity/DetailClaim.php`,
  `src/Entity/FetchResponse.php` (`detailOf`), `src/Entity/Listing.php` (`firstResponse`),
  `src/Fetch/FetchMode.php` (`Detail`), `src/Fetch/ListingStore.php`, `src/Repository/ListingDetailRepository.php`,
  `src/Repository/DetailClaimRepository.php`, one migration, their tests.
- [ ] Change: design sections 1, 2.1 (the interface only), 4 (the store path), 7.
- [ ] Verified by: design section 8, unit 1, and the migration check on a copy of the live database.

### U2 Oglasnik details

- [ ] Depends on: U1. Files: `src/Source/Oglasnik/`, its tests and fixtures.
- [ ] Verified by: design section 8, unit 2 (re-parse on a database copy, no request).

### U3 The page

- [ ] Depends on: U1. Files: `src/Listing/Effective.php`, `src/Listing/ListingView.php`,
  `src/Repository/ListingRepository.php` (`findView()`), `src/Repository/PricePointRepository.php`
  (`findForListing()`), `src/Controller/ListingController.php`, `src/Twig/ListingFormat.php` (`source_label`),
  `templates/listing/show.html.twig`, `templates/components/ListingRow.html.twig`, their tests.
- [ ] Verified by: design section 8, unit 3, and an agent-browser screenshot of an Oglasnik listing's page.

### U4 Detail fetcher

- [ ] Depends on: U1. Files: `src/Fetch/DetailFetcher.php`, `src/Fetch/Deadline.php`,
  `src/Fetch/ResponseParser.php` (the detail branch), `src/Repository/FetchRunRepository.php`
  (`cappedInARow()` by mode, the boundary, the cooldown), the queue query, `src/Command/FetchDetailsCommand.php`,
  their tests (with a fake `DetailAdapter`).
- [ ] Verified by: design section 8, unit 4. Every request counted with `MockHttpClient`.

### U5 Index detail, U6 Njuškalo detail

- [ ] Depend on: U1. Files: `src/Source/Index/` or `src/Source/Njuskalo/`, their tests and fixtures from
  `prototype/out/details/`.
- [ ] Verified by: design section 8, units 5 and 6, on saved responses. No request in the build.

### U7 Schedule

- [ ] Depends on: U4. Files: `src/Fetch/FetchSchedule.php`, its test, the docs of design section 9.
- [ ] Verified by: design section 8, unit 7.

### I Interrogate

- [ ] `/interrogate` on the diff of U4 to U7, skeptical, no nitpicks. Fixes land before D.

### D Deploy and live checks (Alen's go)

- [ ] Migrate and re-parse in the container; the Oglasnik listings get their details with no request.
- [ ] `app:fetch:details index zagreb --limit=2` and `app:fetch:details njuskalo zagreb --limit=2`, as design
  section 8, units 5 and 6 say.
- [ ] After a day: the four audit queries of design section 8 and the lateness of the list batches.
