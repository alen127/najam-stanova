# Sort the listings

The user sorts the table by price, area, price per m², rooms, floor or first-seen time by choosing the column
header. Choosing the active column again reverses the direction. Listings without a value come last in both
directions.

## Sub-features

- `sort-default` sorts by `Prvi put viđen`, newest first (`▼`), when the URL has no `sort`.
- `sort-column` sorts by the chosen column. Numbers start ascending (`▲`), and `Prvi put viđen` starts descending.
- `sort-reverse` reverses the direction when the active column is chosen again.
- `sort-missing-last` puts listings without the value after the others, in both directions.
- `sort-bad-query` answers 404 to an unknown `sort` or `dir` value.

## How to get to it (user POV)

- Choose a column header link on the listing page: `Cijena`, `Površina`, `€/m²`, `Sobe`, `Kat`, `Prvi put viđen`.
- Open a URL with `?sort=<price|area|price_per_m2|rooms|floor|first_seen>&dir=<asc|desc>`.

## Driving it with verify

Preconditions:

- The run is seeded (`$V seed "$RUN_ID"`), so the page has 2 pages and some listings without a price or a floor.

- **Default.** Open the page. Run `$V browser "$RUN_ID" open "$($V url "$RUN_ID")/"` and `snapshot`. The
  column header `Prvi put viđen ▼` is active, and no other header has an arrow.
- **Sort by price.** Choose `Cijena`. Run `$V browser "$RUN_ID" find role link click --name "Cijena" --exact` and
  `$V browser "$RUN_ID" wait --url "**sort=price&dir=asc*"`, then `snapshot`. The header reads `Cijena ▲`. The
  price cells of the page go up from the top row, and the first equals
  `$V sql "$RUN_ID" "SELECT MIN(price_eur) FROM listing"`.
- **Reverse.** Choose `Cijena` again. Run the same `find ... click --name "Cijena" --exact` and `wait --url
  "**sort=price&dir=desc*"`. The header reads `Cijena ▼`, and the first price equals `MAX(price_eur)`.
- **Missing last.** For `Cijena` and `Kat`, in both directions: sort, then open the last page with `find role link
  click --name "Sljedeća stranica" --exact` and `wait --url "**page=2*"`. The last rows have an empty cell, as many
  as `SELECT COUNT(*) FROM listing WHERE price_eur IS NULL` (or `floor IS NULL`). A header link drops `page`, so each
  new sort starts on page 1.
- **Other columns.** Repeat the first click for `Površina`, `€/m²`, `Sobe` and `Kat`. Each header gets `▲` and its
  cells go up from the top row. The first row matches `SELECT MIN(area_m2)`, `SELECT MIN(price_eur * 1.0 / area_m2)`
  (the page rounds to one decimal), `SELECT MIN(rooms)` and `SELECT MIN(floor)` of the listings that have the
  values.
- **Bad query.** Run `curl -s -o /dev/null -w '%{http_code}' "$($V url "$RUN_ID")/?sort=bogus"` and the same with
  `?dir=up`, and save both to `sort-bad-query.txt`. Both print `404`.
- **Proof.** Save `snapshot` and `screenshot` after each sort, named `sort-<column>-<dir>`, and the SQL output that
  the first rows are compared with.

## Gotchas

- The arrow is part of the header's accessible name (`Cijena ▲`), and the link's name is the label alone
  (`Cijena`). Click the link, assert on the header.
- A header link always carries the next direction, so the link of the active column points to the reverse of the
  current sort. Read the URL after the click instead of predicting it.
- Equal values fall back to newest first. Compare the sorted column only.
- Prices print with a dot as the thousands separator (`1.450 €`), and areas and €/m² with a decimal comma. Parse
  them before comparing.
- `Sobe` and `Kat` print words for some values. `garsonijera` is 0 rooms, half rooms print as `1,5`, and 5 rooms
  or more all print `5+`, so compare `Sobe` with SQL rather than with the cells. `suteren` (-1), `prizemlje` (0) and
  `visoko prizemlje` (0.5) come before `1. kat`; `potkrovlje` (100), `visoko potkrovlje` (100.5) and `penthouse`
  (101) come after every numbered floor. A range such as `6. - 10. kat` sorts by its first floor.
- The table sorts by the values of the list. The page of a listing shows rooms and floor from its detail when the
  detail has them, so a listing's `Sobe` or `Kat` there can differ from its row.
- The SQL checks above read the whole `listing` table, and the page shows Zagreb only. They agree while the run
  fetched Zagreb only: compare the header's `N oglasa` with `SELECT COUNT(*) FROM listing` first.
- Listing titles contain header words ("na 3. katu", "Kate Šoljić"). A `find` without `--exact` clicks the listing
  and leaves the table for the listing's page.
