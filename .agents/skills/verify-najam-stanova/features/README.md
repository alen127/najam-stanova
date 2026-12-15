# Najam stanova verification map

This folder is the maintained source for verifying what users of Najam stanova see and run. Read this index before
you drive the app, then use the feature's file as the recipe.

## Baseline preconditions

- `V=.agents/skills/verify-najam-stanova/scripts/verify`, run from the checkout or a worktree.
- `$V launch` started the instance and printed `RUN_ID`, `URL` and `EVIDENCE`.
- `$V doctor "$RUN_ID"` prints no `FAIL` line and exits 0.
- A fresh launch has 0 listings and the watched places that `data/locations/*.json` mark (14 at the time of
  writing; `doctor` prints the number). `$V seed "$RUN_ID"` adds about 200 Zagreb listings from Oglasnik, each with its detail.
- Drive only an instance that this run launched. The checkout's own `docker compose up` holds a copy of
  production's data.

## Driving conventions

- Browser: `$V browser "$RUN_ID" <agent-browser command>`. A recipe that names only the agent-browser command
  (`snapshot`, `wait --url ...`) means it with this prefix. Find elements by role and accessible name, always with
  `--exact`: the names are Croatian and literal, and listing titles contain words such as "kat".
- Every link on the page is a full page load. After a click, `wait --url` for the new query, then take a new
  snapshot: refs from the old page are gone.
- Console: `$V console "$RUN_ID" <command> [arguments]`. Database: `$V sql "$RUN_ID" "<SELECT>"`. Files in the
  container: `$V exec "$RUN_ID" <command>`.
- A recipe that needs listings says so in its preconditions. Seed once per run: each seeded page is a real request
  to oglasnik.hr.

## Proof and skip reporting

- Save artifacts in `$($V evidence "$RUN_ID")`, named `<feature>-<step>.<ext>`.
- Page proof: an accessibility snapshot (`snapshot > file.aria.txt`) and a full-page screenshot (`screenshot --full
  file.png`) of the state after the action. The snapshot is the proof of rows below the fold.
- Command proof: the command, its output and its exit code in one file, plus a `$V sql` query of the rows it
  wrote (`$V sql` prints the query above its result).
- A fetch that ends `blocked` or `failed` is a result. Report it with the run's `error` column; do not retry until
  it passes.
- Report an entry point you could not reach with the command you tried and the precondition that was missing.
  Verifying another entry point does not cover it.

## Feature entry contract

Each feature file starts with an H1 title and one paragraph on what the user sees. Then it has exactly four H2
sections, in this order:

1. `Sub-features`: short IDs, one line each.
2. `How to get to it (user POV)`: every entry point.
3. `Driving it with verify`: `Preconditions:`, then labelled bullets that pair a user action with an exact command
   and the result to observe.
4. `Gotchas`: traps that waste or invalidate a run.

Keep implementation details out. Name user paths, stable handles, required state, commands and observable proof.

## Features

- [Listing page](./listing-page.md): the table of a city, the city links, its columns, the count and the empty state.
- [Listing detail](./listing-detail.md): the page of one listing at `/oglas/<site>/<id>`, with and without details.
- [Sort the listings](./sort.md): the sortable column headers and their directions.
- [Pages of listings](./pagination.md): 100 listings a page and the links between pages.
- [Fetch listings](./fetch.md): `app:fetch` of a site and a city, the run, the archive, the listings and
  Oglasnik's details.
- [Fetch details](./fetch-details.md): `app:fetch:details` of Index and Njuškalo, the queue of new listings and the
  claims.
- [Parse the archive again](./reparse.md): `app:responses:parse` with `--pending`, `--failed` and `--all`.

Not mapped yet: `app:locations:seed` (each launch runs it) and `app:archive:purge`. The hourly schedule, which runs
`app:fetch` and then `app:fetch:details`, runs only in production's worker.
