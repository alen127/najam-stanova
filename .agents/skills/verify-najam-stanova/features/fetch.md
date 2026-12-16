# Fetch listings

`bin/console app:fetch <site> <city> [--pages=N]` asks a site for its newest rental listings in a city, archives
every response, and saves or updates the listings. It prints one line about the run. The worker runs it every hour
for every watched place.

## Sub-features

- `fetch-baseline` is the first run of a place: it reads up to `--pages` pages and ends `baseline` (or `exhausted`
  when the site has no more pages).
- `fetch-caught-up` is a run after one that set the watermark (the newest renewal it saw): it stops at the first
  page with a listing older than the watermark and ends `caught_up`, `exhausted` when the site has no more pages,
  or `capped` when it reached its page limit first. After capped runs the limit grows, up to twice `--pages`. A run
  that this limit ends before the watermark ends `gave_up` and moves the watermark to its newest listing.
- `fetch-archive` stores each response body as a gzip file and a `fetch_response` row before parsing it.
- `fetch-listings` inserts new listings, updates seen ones and records a `price_point` per price.
- `fetch-oglasnik-details` writes a `listing_detail` row (description, photos, attributes) for every Oglasnik ad
  from the list page itself, with no request of its own. Index and Njuškalo details come from
  [app:fetch:details](./fetch-details.md).
- `fetch-errors` refuses an unknown city, `--pages=0`, a run of the same place that is already running (a list run
  or a detail run), and ends
  `blocked` or `failed` with the reason when the site does.

## How to get to it (user POV)

- Run `bin/console app:fetch oglasnik zagreb`, `app:fetch index zagreb` or `app:fetch njuskalo zagreb`, with
  `--pages=N`. The cities are the ones in `data/locations/`.
- The worker sends the same command for every watched place each hour in production.

## Driving it with verify

Preconditions:

- A fresh launch. Njuškalo also needs `NJUSKALO_CLIENT_ID` and `NJUSKALO_CLIENT_SECRET` in `.env.local` of the
  checkout, which compose passes to the container.

- **Baseline.** Run `$V console "$RUN_ID" app:fetch oglasnik zagreb --pages 2; echo "exit $?"`. Output: `[OK] Run 1
  of oglasnik Grad Zagreb: baseline, pages 1 to 2.` and `exit 0`.
- **Run row.** Run `$V sql "$RUN_ID" "SELECT id, mode, outcome, from_page, to_page, error FROM fetch_run"`. One row:
  `newest`, `baseline`, `1`, `2`, no error.
- **Archive.** Run `$V sql "$RUN_ID" "SELECT id, run_id, status, parse_error, body_sha256 FROM fetch_response"` and
  `$V exec "$RUN_ID" find var/data/responses -name '*.gz'`. Two rows with status 200, and one `.gz` file per
  `body_sha256` under `var/data/responses/oglasnik/<day>/`. `parse_error` is usually empty; when it is not, it
  names the ads that the parser skipped, and the run still ends `baseline`.
- **Listings.** Run `$V sql "$RUN_ID" "SELECT COUNT(*), COUNT(price_eur) FROM listing"` and `SELECT COUNT(*) FROM
  price_point`. About 200 listings, and one price point per listing with a price. The listing page shows the same
  count (see [listing page](./listing-page.md)).
- **Oglasnik details.** Run `$V sql "$RUN_ID" "SELECT (SELECT COUNT(*) FROM listing) AS listings, (SELECT COUNT(*)
  FROM listing_detail) AS details, (SELECT COUNT(description) FROM listing_detail) AS descriptions"`. The three
  numbers are equal. The page of any of these listings shows `Opis` (see [listing detail](./listing-detail.md)).
- **Second run.** Run the same command again after a minute. It ends `caught_up` (or `capped`), and the number of
  listings grows only by the ads that were new on the site.
- **Other sites.** Run `app:fetch index zagreb --pages 2`. It ends `baseline` with no error and adds listings whose
  `Izvor` cell on the page reads `Index oglasi`. Its `fetch_response` rows can start with a `202`: Index answers
  the county's URL with a redirect, and the app archives both answers. Run `app:fetch njuskalo zagreb --pages 1` only with the
  credentials above.
- **Errors.** Run `app:fetch oglasnik atlantis`: exit 1 and `No watched oglasnik place for the city "atlantis".
  app:locations:seed creates them.` Run `app:fetch oglasnik zagreb --pages 0`: exit 2 and `--pages must be 1 or
  more.`
- **Proof.** Save each command's output with its exit code, and the SQL output, named `fetch-<step>`.

## Gotchas

- Every page is a real request. Oglasnik waits 5 s between pages, Index 6 s and Njuškalo 30 s; Njuškalo blocks at 2
  to 3 requests a minute. Keep `--pages` low, and never loop a fetch.
- `blocked` or `failed` exits 1 and keeps the reason in `fetch_run.error`. It is a site's answer, not a broken
  harness. Report it.
- An Index run of `--pages 1` can see only promoted ads, which carry no renewal time. It then sets no watermark:
  `newest_bumped_at` stays empty, the next run is `baseline` again, and `app:fetch:details index` finds nothing due.
  Give Index `--pages 2` or more, as the worker gives every place 5.
- The city argument is the location's name in any case (`zagreb`, `Zagreb`), not the site's place id.
- Each run's `.gz` files sit under the UTC day of the fetch, which can differ from the local date.
