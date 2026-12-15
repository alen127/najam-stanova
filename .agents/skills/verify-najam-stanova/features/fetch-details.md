# Fetch details

`bin/console app:fetch:details <site> <city> [--limit=N] [--until=<time>]` asks Index or Njuškalo for the page of
each new listing of a watched place, at most once per listing, and saves the description, photos and attributes.
The worker runs it with `--limit=30` for the Index and Njuškalo places after each hourly batch of list runs.

## Sub-features

- `details-none-due` prints `[OK] No detail request due for <site> <place>.` and writes no run when nothing is due:
  the site has no detail requests (Oglasnik), no list run of the place set a watermark yet, or a run of the site
  ended `blocked` within the last hour. A place with a watermark and an empty queue writes a run that ends
  `caught_up` with no request.
- `details-new-only` asks only for listings first seen after the place's first list run that set a watermark,
  newest first. The listings of that first run never get a detail request.
- `details-once` claims each listing before the request, so a listing is never asked twice, also after a failure.
- `details-run` writes a run in the mode `detail` and one `fetch_response` per request with the listing's id in
  `detail_of`, and creates or updates the listing's `listing_detail` row.
- `details-errors` refuses `--limit=0`, an `--until` it cannot read, and an unknown city.

## How to get to it (user POV)

- Run `bin/console app:fetch:details index zagreb --limit 2` (or `njuskalo`). `--until` takes any time that PHP
  reads, such as `+10 minutes`; the default is `+1 hour`.
- The worker sends it each hour (`$V launch --worker`).

## Driving it with verify

Preconditions:

- A fresh launch. Njuškalo needs the credentials of `.env.local` (see SKILL.md, Launch).

- **No watermark yet.** Run `$V console "$RUN_ID" app:fetch:details index zagreb --limit 2; echo "exit $?"`. Output
  `[OK] No detail request due for index Grad Zagreb.` and `exit 0`. `SELECT COUNT(*) FROM fetch_run` is 0.
- **Oglasnik.** Run `app:fetch:details oglasnik zagreb`. Output `[OK] No detail request due for oglasnik Grad Zagreb.`:
  Oglasnik's details come with its list (see [fetch](./fetch.md)).
- **Baseline holds its listings.** Run `app:fetch index zagreb --pages 2`, check that `SELECT newest_bumped_at FROM
  fetch_run ORDER BY id DESC LIMIT 1` is not empty, then run `app:fetch:details index zagreb --limit 2` again. It
  prints `No detail request due` and sends nothing.
- **New listings.** Wait at least 15 minutes, run `app:fetch index zagreb --pages 2`, then count the new listings:
  `SELECT COUNT(*) FROM listing WHERE source = 'index' AND first_response_id > (SELECT MAX(f.id) FROM fetch_response
  f WHERE f.run_id = (SELECT MIN(r.id) FROM fetch_run r JOIN source_place p ON p.id = r.place_id WHERE p.source =
  'index' AND p.name = 'Grad Zagreb' AND r.newest_bumped_at IS NOT NULL))`. When it is above 0, run `app:fetch:details index zagreb --limit 2; echo "exit
  $?"`. Output `[OK] Run <n> of index Grad Zagreb: <outcome>.` and `exit 0`.
- **Run and rows.** Run `$V sql "$RUN_ID" "SELECT id, mode, outcome, error FROM fetch_run WHERE mode = 'detail'"`,
  `SELECT id, status, detail_of, parse_error FROM fetch_response WHERE detail_of IS NOT NULL` and `SELECT source,
  external_id FROM detail_claim`. At most 2 responses, one claim per response, and each claimed listing's page
  shows `Opis` or the attributes (see [listing detail](./listing-detail.md)).
- **Once.** Run the same `app:fetch:details` again. It ends `caught_up`, and `SELECT COUNT(*) FROM fetch_response
  WHERE detail_of IS NOT NULL` does not grow for the claimed listings.
- **Errors.** Run `app:fetch:details index zagreb --limit 0`: exit 2 and `--limit must be 1 or more.` Run
  `app:fetch:details index zagreb --until nonsense`: exit 2 and `--until: Failed to parse time string (nonsense)
  ...`. Run `app:fetch:details index atlantis`: exit 1 and `No watched index place for the city "atlantis".`
- **Proof.** Save each command's output with its exit code and the SQL output, named `fetch-details-<step>`.

## Gotchas

- New listings come from the sites, not from the harness. Index Zagreb brought 1 new listing in 30 minutes at
  night. If none arrives within the run, report `details-run` as not reached with the count query's output. Do not lower the boundary or edit `first_response_id`.
- A claim is never deleted. Each listing gets one request per run of the app, so repeat a proof on a new launch.
- An Index run of `--pages 1` can set no watermark (see the Gotchas of [fetch](./fetch.md)); then nothing is ever
  due.
- Index waits 6 s and Njuškalo 30 s between requests. Keep `--limit` at 2 or less.
- `blocked` stops the site's detail runs for an hour without a run row, so `No detail request due` after a block is
  the cooldown, not an empty queue.
