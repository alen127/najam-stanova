# Pages of listings

The listing page shows 100 listings a page. Below the table, `Stranica N od M` names the page, with the links
`Prethodna stranica` and `Sljedeća stranica` where they lead somewhere. The links keep the sort.

## Sub-features

- `page-nav-hidden` shows no navigation when all listings fit on one page.
- `page-next` goes to the next page and keeps `sort` and `dir`.
- `page-prev` goes back to the previous page.
- `page-bad-number` answers 404 to `page=0` or a page that is not a number.
- `page-past-end` handles a page number past the last page.

## How to get to it (user POV)

- Choose `Sljedeća stranica` or `Prethodna stranica` below the table.
- Open a URL with `?page=<n>`, with or without `sort` and `dir`.

## Driving it with verify

Preconditions:

- The run is seeded with 2 pages (`$V seed "$RUN_ID"`), so it has more than 100 Zagreb listings. For
  `page-nav-hidden`, a separate run seeded with `$V seed "$RUN_ID" 1` may have exactly 100 listings and no
  navigation; check the count first.

- **First page.** Open the page sorted by price. Run `$V browser "$RUN_ID" open "$($V url "$RUN_ID")/?sort=price&dir=asc"`
  and `snapshot`. The navigation reads `Stranica 1 od 2` and has the link `Sljedeća stranica` only.
- **Next.** Choose `Sljedeća stranica`. Run `$V browser "$RUN_ID" find role link click --name "Sljedeća stranica" --exact`
  and `wait --url "**page=2*"`. The URL keeps `sort=price&dir=asc`, the navigation reads `Stranica 2 od 2`, and the
  table has `COUNT(*) - 100` rows. Its first price is not below the last price of page 1.
- **Previous.** Choose `Prethodna stranica`. Run `find role link click --name "Prethodna stranica" --exact` and `wait --url
  "**page=1*"`. The first row is the one page 1 showed before.
- **Bad number.** Run `curl -s -o /dev/null -w '%{http_code}' "$($V url "$RUN_ID")/?page=0"`. It prints `404`.
- **Past the end.** Open `/?page=3` with 2 pages. The expected page tells the user that the page does not exist
  (a 404, or a link back to the last page). Record what the page shows.
- **Proof.** Save `snapshot` and `screenshot` of pages 1 and 2 and of `page=3`, named `pagination-<page>`.

## Gotchas

- `page-past-end` fails at the time of writing: `/?page=3` with 2 pages answers 200 and shows `200 oglasa`, the
  empty-state message `Još nema oglasa. Pokrenite bin/console app:fetch oglasnik zagreb.`, `Prethodna stranica` and
  `Stranica 3 od 2`. Report it as a failure until the app changes; the empty-state message is wrong there.
- The links are relative, `/?...&page=2`, and agent-browser resolves them against the run's port. A URL copied
  from a snapshot of another run points to another instance.
- Page 2 has fewer than 100 rows. Count rows from the snapshot, not from a fixed number.
