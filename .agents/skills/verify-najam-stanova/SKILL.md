---
name: verify-najam-stanova
description: Start an isolated copy of Najam stanova (the Symfony listing app) in Docker and prove a change through its real surfaces, the listing and detail pages in a browser and the bin/console commands, with saved evidence. Use to verify a feature or a bug fix end to end, to reproduce a bug in the running app, or to take screenshots of the app.
---

# Verify Najam stanova

Najam stanova collects rental listings from Oglasnik, Index oglasi and Njuškalo. Users touch two surfaces:

- web pages: the listing page of one city at `/<city>` (`/` is Zagreb), a server-rendered table with sortable
  columns and pages of 100, and the page of one listing at `/oglas/<site>/<id>`;
- `bin/console app:*` commands: fetch the lists, fetch the details, parse the archive again, seed locations, purge
  the archive.

Every step below goes through `scripts/verify` in this folder. Run it from anywhere in the checkout or a worktree.
`scripts/verify` with no arguments prints its commands.

```bash
V=.agents/skills/verify-najam-stanova/scripts/verify
```

## Isolation

`docker compose up` of the checkout serves `var/data/` of the checkout, which holds a copy of production's data
(README.md, "Development"). Leave it alone: drive only an instance that `$V launch` started. Each run is a Compose project of its own,
`najam-verify-<run id>`, with its own image, data volume and a free port on 127.0.0.1. Runs from several worktrees
or agents can live side by side. The browser session is also per run: `$V browser` passes `--session
najam-verify-<run id>` to agent-browser.

## Launch

```bash
$V launch            # prints RUN_ID=..., URL=http://127.0.0.1:<port> and EVIDENCE=...
$V seed "$RUN_ID"    # optional: real listings, see below
```

`launch` builds the image from the working tree (uncommitted changes included), starts the `app` service, waits
for its health check, runs the migrations and `app:locations:seed`, then checks that `/` renders the heading
`Najam stanova u Zagrebu`. It takes about 10 s with a warm Docker cache. The run is ready when the three lines
`RUN_ID`, `URL` and `EVIDENCE` are printed. A launch that fails prints no `RUN_ID`: find the id with `$V list` and
run `$V cleanup <id>` before you try again.

A fresh run has 0 listings and shows the empty state. `$V seed <id> [pages]` runs `app:fetch oglasnik zagreb
--pages 2` in the container. It sends 2 real requests to oglasnik.hr, 5 s apart, and gives about 200 Zagreb
listings with their details, which is enough for 2 pages. Seed only when the feature needs listings, and keep the page count low: each
page is a real request to a site that can block the app.

No instance runs the scheduler worker: in dev the schedule is no service, and production's worker is the only one
that fetches on its own. `tests/Scheduler/FetchScheduleTest.php` covers the schedule.

Njuškalo needs `NJUSKALO_CLIENT_ID` and `NJUSKALO_CLIENT_SECRET` in `.env.local` of the checkout, which git ignores.
A new worktree has no `.env.local`: copy it from the main checkout, or leave Njuškalo out.

The image holds a copy of the code. After you change code, run `$V cleanup` and `$V launch` again: `doctor`
fails on stale code.

## Doctor

```bash
$V doctor "$RUN_ID"
```

Read-only. Each line is `ok` or `FAIL`, and the exit code is 0 only when all pass:

- the run's containers are running and healthy;
- the URL of the run is still the port of the run's project;
- the code in the container matches `src/`, `templates/` and `config/` of the checkout;
- every migration ran;
- `/` answers 200 with the listing page.

The last line gives the number of listings and watched places. Run `doctor` first whenever a result looks wrong.

## Drive

Browser, through agent-browser (read its guide once with `agent-browser skills get core`):

```bash
$V browser "$RUN_ID" open "$($V url "$RUN_ID")/"
$V browser "$RUN_ID" snapshot              # accessibility tree, with refs
$V browser "$RUN_ID" find role link click --name "Cijena" --exact
$V browser "$RUN_ID" wait --url "**sort=price*"
```

Stable handles are accessible names, in Croatian. On the listing page: the heading `Najam stanova u Zagrebu`,
the city links in the navigation `Grad` (the current city has `aria-current="page"`), the column headers
(`Cijena`, `Površina`, `€/m²`, `Sobe`, `Kat`, `Prvi put viđen`) and their links, the links `Sljedeća stranica` and
`Prethodna stranica`, and the text `Stranica N od M`. The active sort column's header
name ends in `▲` or `▼`. Each row's title links to the listing's page, which has the link `Svi oglasi`, the
listing's title as its heading, and the link `Otvori izvorni oglas (<site>)`.

Pass `--exact` to every `find ... --name`: without it the name matches any substring in any case, and `Kat` clicks
a listing titled "... na 3. katu" instead of the header. The pages have no JavaScript behaviour of their own: every
click is a full page load. Wait for the new URL with a glob (`wait --url "**sort=price*"`) or for a text of the new
page (`wait --text "Najam stanova u Zagrebu"`), then take a new snapshot.

Console and database:

```bash
$V console "$RUN_ID" app:fetch oglasnik zagreb --pages 1
$V sql "$RUN_ID" "SELECT id, outcome, from_page, to_page, error FROM fetch_run"
```

The container has no `sqlite3`; `$V sql` prints the query, then runs it with `bin/console dbal:run-sql`. To read
one value in a script, take line 5 of the output: `$V sql "$RUN_ID" "SELECT ..." | sed -n 5p | tr -d ' '`.
`PRAGMA` statements print nothing that way, so use `SELECT name FROM pragma_table_info('listing')`. Commands that ask a question wait forever: pass
`--no-interaction`.

Each user-facing feature has a recipe in [`features/README.md`](features/README.md). Read the index before you
drive, and cover every entry point that the feature's file lists.

## Evidence

Save every artifact in the folder that `$V evidence "$RUN_ID"` prints, `var/verify/<run id>/evidence/` in the
checkout. git and Docker ignore `var/`, and cleanup keeps this folder. `git worktree remove` deletes it with the
worktree: copy the evidence out first when you ran in a worktree.

```bash
E=$($V evidence "$RUN_ID")
$V browser "$RUN_ID" snapshot > "$E/<feature>-<step>.aria.txt"
$V browser "$RUN_ID" screenshot --full "$E/<feature>-<step>.png"
$V console "$RUN_ID" app:fetch oglasnik zagreb > "$E/fetch.out" 2>&1; echo "exit $?" >> "$E/fetch.out"
```

A proof meets these standards:

- It goes through the real user path: the page, its links, or a `bin/console` command a user runs. A test, a
  factory or a direct `INSERT` is not a proof.
- It shows the action and the resulting state: a snapshot before and after, or the command with its output
  and exit code.
- It checks the side effect next to what is visible: the rows in `fetch_run`, `fetch_response`, `listing` and
  `price_point`, and the archived bodies (`$V exec "$RUN_ID" find var/data/responses`).
- It names the feature and the entry point of each artifact in the file name.
- External sites are real. Nothing mocks them in the app's dev environment. A blocked or failed fetch is a
  result to report, not something to work around.

## Cleanup

```bash
$V cleanup "$RUN_ID"
```

`cleanup` first saves `docker compose logs` to `evidence/compose.log` and the app's `var/data/log/` to
`evidence/app-log/`. Then it closes the run's browser session and removes the run's containers, volume, network
and image. It touches nothing outside the run's own project, and the evidence folder stays. Run it after every
run, failed runs too. `$V list` shows the runs that still have an instance.
